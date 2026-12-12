<?php

namespace App\Services;

use App\FormatRequest\FormatRequestVaultsite;
use App\Helper\FileHelper;
use App\Models\Area;
use App\Models\DeviceResyncLog;
use App\Models\RegisteredPerson;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * Kirim data + foto user aktif ke VaultSite untuk pertama kali, satu per satu
 * dari daftar karyawan / visitor, meniru alur "registrasi lalu di-approve".
 * Foto otomatis diambil dari export perangkat FR (folder IMPORT_FOTO_PATH);
 * kalau tidak ada, super-admin bisa upload foto manual.
 * Akses level = access_no dari area registrasi (sama seperti saat approve).
 */
class DeviceResyncService
{
    /**
     * Pengecualian: nomor kartu di sistem => nomor kartu yang dipakai di perangkat.
     * RULY FIRMANSYAH (user #396) terdaftar di perangkat dengan kartu manual 0012345678.
     */
    public const CARD_ALIASES = [
        '2511250394' => '0012345678',
    ];

    protected ?array $photoMap = null;

    public function __construct(
        protected VaultSiteService $vaultSiteService,
        protected UserService $userService,
        protected FrDeviceService $frDeviceService,
    ) {
    }

    // =====================================================================
    // Siapa yang dikirim
    // =====================================================================

    /**
     * User aktif yang punya registrasi Approved yang masih berlaku.
     * - users.status = active
     * - registrasi terakhir berstatus Approved, atau Rejected (pengajuan dobel yang
     *   ditolak setelah approval lama yang masih berlaku)
     * - registrasi Approved terakhir belum lewat expired_at (karyawan: expired_at NULL)
     *
     * @return Collection<int, array{user: User, registration: RegisteredPerson}>
     */
    public function eligible(): Collection
    {
        $now = now();

        return User::query()
            ->where('status', 'active')
            ->whereHas('registeredPersons', fn ($q) => $q->where('status', 'Approved'))
            ->with(['registeredPersons' => fn ($q) => $q->orderByDesc('created_at')->orderByDesc('id')])
            ->orderBy('id')
            ->get()
            ->map(function (User $user) use ($now) {
                $latest = $user->registeredPersons->first();
                if (!in_array($latest->status, ['Approved', 'Rejected'], true)) {
                    return null;
                }

                $approved = $user->registeredPersons->firstWhere('status', 'Approved');
                if ($approved->expired_at && Carbon::parse($approved->expired_at)->lt($now)) {
                    return null;
                }

                return ['user' => $user, 'registration' => $approved];
            })
            ->filter()
            ->values();
    }

    /**
     * Status tombol "Kirim ke Server" per user untuk halaman daftar.
     * Hanya berisi user yang eligible; user lain tidak mendapat tombol.
     *
     * @return array<int, array{status: string, message: ?string, has_photo: bool}> status: pending | success | failed
     */
    public function rowStatuses(): array
    {
        $ids = $this->eligible()->map(fn ($r) => $r['user']->id)->all();
        if (!$ids) {
            return [];
        }

        $latestLogs = DeviceResyncLog::query()
            ->whereIn('id', DeviceResyncLog::selectRaw('MAX(id)')->whereIn('user_id', $ids)->groupBy('user_id'))
            ->get()
            ->keyBy('user_id');
        $successIds = DeviceResyncLog::where('status', 'success')->whereIn('user_id', $ids)
            ->pluck('user_id')->flip();

        $cards = User::whereIn('id', $ids)->pluck('id_card_number', 'id');

        $statuses = [];
        foreach ($ids as $id) {
            if (isset($successIds[$id])) {
                $statuses[$id] = ['status' => 'success', 'message' => null];
            } elseif ($log = $latestLogs->get($id)) {
                $statuses[$id] = ['status' => 'failed', 'message' => $log->message];
            } else {
                $statuses[$id] = ['status' => 'pending', 'message' => null];
            }
        }

        foreach ($statuses as $id => &$row) {
            $row['has_photo'] = $this->photoFolderError() === null && $this->findPhoto($cards[$id] ?? null) !== null;
        }

        return $statuses;
    }

    // =====================================================================
    // Foto dari export perangkat (folder IMPORT_FOTO_PATH)
    // =====================================================================

    /**
     * Pesan error kalau folder foto belum siap, null kalau aman.
     */
    public function photoFolderError(): ?string
    {
        try {
            $this->photoMap();
            return null;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    public function basePath(): string
    {
        $path = rtrim((string) config('services.import_foto.path'), '\\/');
        if ($path === '' || !is_dir($path)) {
            throw new RuntimeException('IMPORT_FOTO_PATH belum diatur atau folder tidak ditemukan: ' . ($path ?: '(kosong)'));
        }

        return $path;
    }

    /**
     * Peta nomor kartu perangkat (qrCode / idcardNum) => info foto.
     *
     * @return array<string, array{device_person_id: int, path: string, file: string}>
     */
    public function photoMap(): array
    {
        if ($this->photoMap !== null) {
            return $this->photoMap;
        }

        $base = $this->basePath();
        $csvPath = null;
        foreach (['personNew', 'person'] as $dir) {
            $candidate = $base . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . 'personData_1.csv';
            if (is_file($candidate)) {
                $csvPath = $candidate;
                break;
            }
        }
        if (!$csvPath) {
            throw new RuntimeException('File personNew/personData_1.csv tidak ditemukan di ' . $base);
        }

        $picDir = $base . DIRECTORY_SEPARATOR . 'userpic';
        if (!is_dir($picDir)) {
            throw new RuntimeException('Folder userpic tidak ditemukan di ' . $base);
        }

        // personId => file foto (ambil index terkecil kalau ada lebih dari satu)
        $photos = [];
        foreach (scandir($picDir) as $file) {
            if (!preg_match('/^(\d+)_\d+_\d+_\d+_\d+_(\d+)\.jpe?g$/i', $file, $m)) {
                continue;
            }
            $personId = (int) $m[1];
            $index = (int) $m[2];
            if (!isset($photos[$personId]) || $index < $photos[$personId]['index']) {
                $photos[$personId] = ['file' => $file, 'index' => $index];
            }
        }

        // CSV: beberapa baris "tip" di atas, lalu header yang diawali "personId"
        $content = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($csvPath));
        $lines = preg_split('/\r\n|\n|\r/', $content);
        $header = null;
        $map = [];
        foreach ($lines as $line) {
            if ($header === null) {
                if (str_starts_with($line, 'personId')) {
                    $header = array_map('trim', str_getcsv($line, ',', '"', ''));
                }
                continue;
            }
            if (trim($line) === '') {
                continue;
            }
            $values = array_map('trim', str_getcsv($line, ',', '"', ''));
            if (count($values) !== count($header)) {
                continue;
            }
            $row = array_combine($header, $values);
            $personId = (int) $row['personId'];
            if (!isset($photos[$personId])) {
                continue;
            }
            $info = [
                'device_person_id' => $personId,
                'file'             => $photos[$personId]['file'],
                'path'             => $picDir . DIRECTORY_SEPARATOR . $photos[$personId]['file'],
            ];
            foreach (['qrCode', 'idcardNum'] as $col) {
                if (($row[$col] ?? '') !== '') {
                    $map[$row[$col]] ??= $info;
                }
            }
        }

        return $this->photoMap = $map;
    }

    public function findPhoto(?string $cardNo): ?array
    {
        if (!$cardNo) {
            return null;
        }
        $deviceCard = self::CARD_ALIASES[$cardNo] ?? $cardNo;

        try {
            return $this->photoMap()[$deviceCard] ?? null;
        } catch (RuntimeException) {
            return null;
        }
    }

    // =====================================================================
    // Proses satu user
    // =====================================================================

    public function process(int $userId, ?UploadedFile $photo = null, ?int $processedBy = null): DeviceResyncLog
    {
        @set_time_limit(180);

        // Sudah pernah berhasil: jangan kirim lagi dan jangan buat log baru.
        $success = DeviceResyncLog::where('user_id', $userId)->where('status', 'success')->latest('id')->first();
        if ($success) {
            return $success;
        }

        $log = new DeviceResyncLog([
            'user_id'      => $userId,
            'processed_by' => $processedBy,
            'status'       => 'failed',
        ]);
        $responses = [];
        $step = 'validasi';

        try {
            $row = $this->eligible()->first(fn ($r) => $r['user']->id === $userId);
            if (!$row) {
                throw new RuntimeException('User tidak aktif / tidak punya registrasi Approved yang berlaku.');
            }
            /** @var User $user */
            $user = $row['user'];
            /** @var RegisteredPerson $registration */
            $registration = $row['registration'];
            $cardNo = (string) $user->id_card_number;

            $log->registered_person_id = $registration->id;
            $log->card_no = $cardNo;
            $log->old_person_image = $registration->person_image;

            // 1. Foto: upload manual, atau otomatis dari folder export perangkat
            $step = 'cari_foto';
            if ($photo) {
                $log->photo_source = mb_substr('upload: ' . $photo->getClientOriginalName(), 0, 255);
            } else {
                $found = $this->findPhoto($cardNo);
                if (!$found) {
                    $reason = $this->photoFolderError() ?? 'Foto untuk kartu ' . $cardNo . ' tidak ada di folder IMPORT FOTO.';
                    throw new RuntimeException($reason . ' Silakan upload foto manual.');
                }
                $photo = new UploadedFile($found['path'], $found['file'], 'image/jpeg', null, true);
                $log->photo_source = $found['file'];
            }

            // 2. Proses foto sama seperti saat registrasi (resize + kompres JPEG)
            $step = 'proses_foto';
            $base64 = FileHelper::toResizedBase64($photo, false);
            if (!$base64) {
                throw new RuntimeException('Foto tidak bisa dibaca / format tidak didukung.');
            }

            // 3. Cek wajah ke VaultSite (sama seperti saat registrasi)
            $step = 'cek_wajah';
            $check = $this->vaultSiteService->checkFacePhoto($base64);
            $responses['FRCheckFacePhoto'] = $check;
            if (!empty($check['error'])) {
                throw new RuntimeException('Cek wajah gagal: ' . ($check['message'] ?? '-'));
            }

            // 4. Simpan foto ke sistem dengan format nama sistem: Person-{timestamp}.jpg
            $step = 'simpan_foto';
            $filename = $this->reusableFilename($userId) ?? $this->uniqueFilename();
            $dir = public_path('uploads/person_images');
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('Tidak bisa membuat folder ' . $dir);
            }
            if (file_put_contents($dir . DIRECTORY_SEPARATOR . $filename, base64_decode($base64)) === false) {
                throw new RuntimeException('Gagal menyimpan foto ke ' . $dir);
            }
            $log->new_person_image = $filename;

            $registration->person_image = $filename;
            $registration->save();

            // 5. Area -> access level
            $step = 'area';
            $area = $registration->area_id ? Area::find($registration->area_id) : null;
            if (!$area) {
                throw new RuntimeException('Area registrasi tidak ditemukan (area_id: ' . ($registration->area_id ?? 'NULL') . ').');
            }

            // 6. Hapus data lama di VaultSite & perangkat dulu (wajah lalu kartu), supaya
            //    tidak bentrok dengan data lama di perangkat FR. Gagal hapus (mis. kartu
            //    belum ada) tidak menghentikan proses; responsnya tetap dicatat di log.
            //    Untuk kartu dengan alias (RULY), kartu manual lama di perangkat ikut dihapus.
            $step = 'hapus_lama';

            // 6a. Langsung ke perangkat FR (LAN API): hapus person lama (personId dari export
            //     perangkat) + fotonya, hanya kalau person itu memang memegang kartu ini.
            $frNote = '';
            $devicePerson = $this->findPhoto($cardNo);
            if ($devicePerson && $this->frDeviceService->isConfigured()) {
                $fr = $this->frDeviceService->deletePersonIfCardMatches(
                    (string) $devicePerson['device_person_id'],
                    self::CARD_ALIASES[$cardNo] ?? $cardNo
                );
                $responses['FR_LAN_person_delete:' . $devicePerson['device_person_id']] = $fr;
                $sum = FrDeviceService::summarize($fr);
                $frNote = ' | FR langsung (person ' . $devicePerson['device_person_id'] . '): '
                    . implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys($sum), $sum));
            } elseif ($devicePerson) {
                $frNote = ' | FR langsung dilewati (FR_DEVICE_IPS / FR_DEVICE_PASSWORD belum diatur)';
            }

            // 6b. Lewat VaultSite
            $cardsToDelete = array_values(array_unique(array_filter([$cardNo, self::CARD_ALIASES[$cardNo] ?? null])));
            foreach ($cardsToDelete as $oldCard) {
                $responses['FRDeleteCardUserFace:' . $oldCard] = $this->toArray($this->vaultSiteService->deleteFaceCard($oldCard));
                $responses['DeleteCard:' . $oldCard] = $this->toArray($this->vaultSiteService->deleteCard($oldCard));
            }
            $this->pause();

            // 7. Kirim kartu + data + foto (AddCard, kalau masih ada -> UpdateCard)
            $step = 'kirim_kartu';
            $registration->load('user');
            $payload = FormatRequestVaultsite::formatAddCard($registration, $area->access_no);

            $add = $this->vaultSiteService->addCard($payload);
            $responses['AddCard'] = $this->toArray($add);
            [$ok, $msg] = $this->interpret($add, 'AddCard');
            if (!$ok) {
                $update = $this->vaultSiteService->updateCard($cardNo, $payload);
                $responses['UpdateCard'] = $this->toArray($update);
                [$ok, $msg2] = $this->interpret($update, 'UpdateCard');
                if (!$ok) {
                    throw new RuntimeException("AddCard gagal ({$msg}); UpdateCard gagal ({$msg2})");
                }
            }

            // 8. Beri jeda supaya data orang selesai terdaftar di perangkat, baru download wajah
            //    (mencegah "Staff ID does not exist" di Card Utility)
            $this->pause();
            $step = 'kirim_wajah';
            $face = $this->vaultSiteService->addToFR(FormatRequestVaultsite::formatAddFace($cardNo));
            $responses['FRDownloadCardUserFace'] = $this->toArray($face);
            [$ok, $msg] = $this->interpret($face, 'FRDownloadCardUserFace');
            if (!$ok) {
                throw new RuntimeException('FRDownloadCardUserFace gagal: ' . $msg);
            }

            // 9. Tamu: kirim tanggal kedaluwarsa
            if (!$registration->is_employee && $registration->expired_at) {
                $step = 'kirim_expired';
                $exp = $this->vaultSiteService->updateCardExpiryDate(
                    $cardNo,
                    Carbon::parse($registration->expired_at)->format('Y-m-d\TH:i:s')
                );
                $responses['UpdateCardExpiryDate'] = $this->toArray($exp);
                [$ok, $msg] = $this->interpret($exp, 'UpdateCardExpiryDate');
                if (!$ok) {
                    throw new RuntimeException('UpdateCardExpiryDate gagal: ' . $msg);
                }
            }

            // 10. Tandai sudah terdaftar di VaultSite (sama seperti approve)
            if (!$user->is_registered) {
                $this->userService->updateStatusRegistered($user);
            }

            $log->status = 'success';
            $log->step = 'selesai';
            $log->message = 'Berhasil dikirim' . $frNote;
        } catch (Throwable $e) {
            $log->status = 'failed';
            $log->step = $step;
            $log->message = str_contains($e->getMessage(), '__soapCall() on null')
                ? 'Tidak bisa terhubung ke VaultSite (cek VAULTSITE_API_URL / jaringan ke server VaultSite).'
                : $e->getMessage();
        }

        $log->responses = $responses;
        $log->save();

        return $log;
    }

    /**
     * Jeda antar perintah VaultSite (detik), lihat config services.vaultsite.resync_delay.
     */
    protected function pause(): void
    {
        $seconds = (int) config('services.vaultsite.resync_delay', 3);
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    /**
     * Kalau percobaan sebelumnya gagal setelah foto tersimpan, pakai lagi nama file
     * yang sama supaya tidak menumpuk file yatim.
     */
    protected function reusableFilename(int $userId): ?string
    {
        $previous = DeviceResyncLog::where('user_id', $userId)
            ->whereNotNull('new_person_image')
            ->latest('id')
            ->value('new_person_image');

        return $previous && is_file(public_path('uploads/person_images/' . $previous)) ? $previous : null;
    }

    /**
     * Format nama sistem: Person-{timestamp}.jpg (lihat FileHelper::generatedFileName).
     * Timestamp dinaikkan 1 detik bila nama sudah dipakai, supaya tidak menimpa file lain.
     */
    protected function uniqueFilename(): string
    {
        $ts = time();
        while (true) {
            $name = 'Person-' . $ts . '.jpg';
            $taken = is_file(public_path('uploads/person_images/' . $name))
                || RegisteredPerson::where('person_image', $name)->exists();
            if (!$taken) {
                return $name;
            }
            $ts++;
        }
    }

    /**
     * Baca hasil SOAP. VaultSiteService mengembalikan ['error' => pesan] saat exception;
     * selain itu objek {Operasi}Result. ErrCode "-1" dianggap gagal (sama seperti checkFacePhoto).
     *
     * @return array{0: bool, 1: string}
     */
    protected function interpret($response, string $operation): array
    {
        if (is_array($response) && array_key_exists('error', $response)) {
            return [false, (string) $response['error']];
        }

        $result = is_object($response) ? ($response->{$operation . 'Result'} ?? null) : null;
        if (is_object($result) && isset($result->ErrCode) && (string) $result->ErrCode === '-1') {
            return [false, (string) ($result->ErrMessage ?? 'ErrCode -1')];
        }
        if ($result === false || (is_string($result) && strtolower($result) === 'false')) {
            return [false, $operation . 'Result = false'];
        }

        return [true, 'OK'];
    }

    protected function toArray($value)
    {
        return json_decode(json_encode($value), true);
    }
}
