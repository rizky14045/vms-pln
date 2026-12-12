<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DeviceResyncService;
use App\Services\FrDeviceService;
use Illuminate\Console\Command;

/**
 * Hapus person lama (personId dari export perangkat) + fotonya langsung di semua
 * perangkat FR, untuk satu user. Pakai --dry-run untuk cek dulu tanpa menghapus.
 *
 *   php artisan fr:hapus-lama 821 --dry-run
 */
class FrHapusLamaCommand extends Command
{
    protected $signature = 'fr:hapus-lama
                            {user : ID user di aplikasi}
                            {--dry-run : Hanya cek, tidak menghapus}';

    protected $description = 'Hapus person lama + foto satu user langsung di semua perangkat FR (LAN API)';

    public function handle(DeviceResyncService $resync, FrDeviceService $fr): int
    {
        $user = User::find($this->argument('user'));
        if (!$user || !$user->id_card_number) {
            $this->error('User tidak ditemukan / tidak punya nomor kartu.');
            return self::FAILURE;
        }
        if (!$fr->isConfigured()) {
            $this->error('FR_DEVICE_IPS / FR_DEVICE_PASSWORD belum diatur di .env');
            return self::FAILURE;
        }

        $person = $resync->findPhoto($user->id_card_number);
        if (!$person) {
            $this->warn('Kartu ' . $user->id_card_number . ' tidak ada di export perangkat (IMPORT FOTO), tidak ada personId lama.');
            return self::SUCCESS;
        }

        $deviceCard = DeviceResyncService::CARD_ALIASES[$user->id_card_number] ?? $user->id_card_number;
        $dry = (bool) $this->option('dry-run');
        $this->info(($dry ? '[SIMULASI] ' : '') . "{$user->name} | kartu {$deviceCard} | personId lama {$person['device_person_id']} | " . count($fr->devices()) . ' perangkat');

        $results = $fr->deletePersonIfCardMatches((string) $person['device_person_id'], $deviceCard, $dry);
        $this->table(['Perangkat', 'Status', 'Keterangan'], array_map(
            fn ($ip, $r) => [$ip, $r['status'], $r['message']],
            array_keys($results),
            $results
        ));
        $this->line(json_encode(FrDeviceService::summarize($results)));

        return self::SUCCESS;
    }
}
