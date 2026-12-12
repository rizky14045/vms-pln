<?php

namespace App\Services;

/**
 * Akses langsung ke perangkat FR (Uface) lewat LAN API port 8090,
 * lihat "LAN DEVICE_INTERFACE DOCUMENT V5.1.14":
 * - GET  /person/find   (pass, id)  -> cek orang
 * - POST /person/delete (pass, id)  -> hapus orang + semua foto registrasinya
 *
 * Dipakai untuk membersihkan person lama (ID dari sistem lama) sebelum kartu
 * dikirim ulang lewat VaultSite, supaya tidak bentrok di perangkat.
 */
class FrDeviceService
{
    /**
     * @return string[] daftar IP perangkat FR dari config services.fr_device.ips
     */
    public function devices(): array
    {
        $ips = config('services.fr_device.ips', '');
        $ips = is_array($ips) ? $ips : explode(',', (string) $ips);

        return array_values(array_unique(array_filter(array_map('trim', $ips))));
    }

    public function isConfigured(): bool
    {
        return $this->devices() !== [] && (string) config('services.fr_device.password') !== '';
    }

    /**
     * Hapus person $personId di semua perangkat FR, HANYA kalau person tersebut di
     * perangkat memegang kartu $expectedCard (qrCode / idcardNum). Person dengan ID sama
     * tapi kartu berbeda tidak disentuh.
     *
     * @return array<string, array{status: string, message: string}>
     *   status: deleted | would_delete | not_found | card_mismatch | error
     */
    public function deletePersonIfCardMatches(string $personId, string $expectedCard, bool $dryRun = false): array
    {
        $pass = (string) config('services.fr_device.password');
        $results = [];

        // 1. Cek person di semua perangkat (paralel)
        $found = $this->requestAll(array_map(fn ($ip) => [
            'ip'     => $ip,
            'method' => 'GET',
            'url'    => $this->baseUrl($ip) . '/person/find?' . http_build_query(['pass' => $pass, 'id' => $personId]),
        ], $this->devices()));

        $toDelete = [];
        foreach ($found as $ip => $res) {
            if ($res['error']) {
                $results[$ip] = ['status' => 'error', 'message' => 'Tidak bisa cek: ' . $res['error']];
                continue;
            }
            $json = $res['json'];
            // LAN_EXP-3009 = "The personnel ID does not exist"
            if (is_array($json) && ($json['code'] ?? '') === 'LAN_EXP-3009') {
                $results[$ip] = ['status' => 'not_found', 'message' => 'Person ' . $personId . ' tidak ada di perangkat'];
                continue;
            }
            if (!is_array($json) || empty($json['success'])) {
                $results[$ip] = ['status' => 'error', 'message' => 'Cek gagal: ' . $this->describe($json, $res['body'])];
                continue;
            }

            $person = null;
            foreach ((array) ($json['data'] ?? []) as $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $personId) {
                    $person = $row;
                    break;
                }
            }
            if (!$person) {
                $results[$ip] = ['status' => 'not_found', 'message' => 'Person ' . $personId . ' tidak ada di perangkat'];
                continue;
            }

            $cards = array_filter([(string) ($person['qrCode'] ?? ''), (string) ($person['idcardNum'] ?? '')]);
            $match = false;
            foreach ($cards as $card) {
                if ($this->sameCard($card, $expectedCard)) {
                    $match = true;
                }
            }
            if (!$match) {
                $results[$ip] = [
                    'status'  => 'card_mismatch',
                    'message' => 'Person ' . $personId . ' di perangkat milik kartu lain (' . (implode('/', $cards) ?: 'tanpa kartu') . ', ' . ($person['name'] ?? '-') . '), tidak dihapus',
                ];
                continue;
            }

            if ($dryRun) {
                $results[$ip] = ['status' => 'would_delete', 'message' => 'Akan dihapus: person ' . $personId . ' (' . ($person['name'] ?? '-') . ')'];
                continue;
            }
            $toDelete[] = $ip;
        }

        // 2. Hapus person + fotonya di perangkat yang cocok (paralel)
        if ($toDelete) {
            $deleted = $this->requestAll(array_map(fn ($ip) => [
                'ip'     => $ip,
                'method' => 'POST',
                'url'    => $this->baseUrl($ip) . '/person/delete',
                'body'   => ['pass' => $pass, 'id' => $personId],
            ], $toDelete));

            foreach ($deleted as $ip => $res) {
                $json = $res['json'];
                $effective = is_array($json) ? (string) ($json['data']['effective'] ?? '') : '';
                if (!$res['error'] && is_array($json) && !empty($json['success'])
                    && in_array($personId, array_map('trim', explode(',', $effective)), true)) {
                    $results[$ip] = ['status' => 'deleted', 'message' => 'Person ' . $personId . ' + foto dihapus'];
                } else {
                    $results[$ip] = ['status' => 'error', 'message' => 'Hapus gagal: ' . ($res['error'] ?: $this->describe($json, $res['body']))];
                }
            }
        }

        ksort($results, SORT_NATURAL);

        return $results;
    }

    /**
     * Ringkasan hasil per status, mis. ['deleted' => 25, 'not_found' => 2, 'error' => 1].
     */
    public static function summarize(array $results): array
    {
        $count = [];
        foreach ($results as $r) {
            $count[$r['status']] = ($count[$r['status']] ?? 0) + 1;
        }

        return $count;
    }

    protected function sameCard(string $a, string $b): bool
    {
        $a = ltrim(trim($a), '0');
        $b = ltrim(trim($b), '0');

        return $a !== '' && $a === $b;
    }

    protected function baseUrl(string $ip): string
    {
        return 'http://' . $ip . ':' . (int) config('services.fr_device.port', 8090);
    }

    protected function describe($json, string $body): string
    {
        if (is_array($json)) {
            return trim(($json['code'] ?? '') . ' ' . ($json['msg'] ?? ''));
        }

        return mb_substr($body !== '' ? $body : '(respons kosong)', 0, 200);
    }

    /**
     * Kirim beberapa request HTTP sekaligus (curl_multi).
     *
     * @param array<int, array{ip: string, method: string, url: string, body?: array}> $requests
     * @return array<string, array{error: ?string, body: string, json: mixed}>
     */
    protected function requestAll(array $requests): array
    {
        $timeout = (int) config('services.fr_device.timeout', 5);
        $multi = curl_multi_init();
        $handles = [];

        foreach ($requests as $req) {
            $ch = curl_init($req['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $timeout,
                CURLOPT_TIMEOUT        => $timeout * 2,
            ]);
            if ($req['method'] === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($req['body'] ?? []));
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
            }
            curl_multi_add_handle($multi, $ch);
            $handles[$req['ip']] = $ch;
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $ip => $ch) {
            $body = (string) curl_multi_getcontent($ch);
            $error = curl_error($ch) ?: null;
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (!$error && $code === 0) {
                $error = 'tidak terhubung (perangkat offline / timeout / IP salah)';
            } elseif (!$error && $code !== 200) {
                $error = 'HTTP ' . $code;
            }
            $results[$ip] = ['error' => $error, 'body' => $body, 'json' => json_decode($body, true)];
            curl_multi_remove_handle($multi, $ch);
        }
        curl_multi_close($multi);

        return $results;
    }
}
