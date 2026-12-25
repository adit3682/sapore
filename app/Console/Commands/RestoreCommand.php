<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class RestoreCommand extends Command
{
    protected $signature = 'sapore:restore {file : Nama file di storage/app/backups atau path lengkap} {--yes : Lewati pertanyaan konfirmasi}';

    protected $description = 'Pulihkan database dan file dari backup (membuat backup pengaman dulu)';

    public function handle(BackupService $backups): int
    {
        $path = is_file($this->argument('file')) ? $this->argument('file') : BackupService::dir().'/'.basename($this->argument('file'));
        if (! is_file($path)) {
            $this->error('File backup tidak ditemukan: '.$path);

            return self::FAILURE;
        }

        $this->warn('SEMUA data saat ini akan DIGANTI dengan isi backup ini.');
        if (! $this->option('yes') && $this->ask('Ketik PULIHKAN untuk melanjutkan') !== 'PULIHKAN') {
            $this->line('Dibatalkan.');

            return self::FAILURE;
        }

        $this->line('Membuat backup pengaman dulu...');
        $safety = $backups->run('pre-restore');
        if ($safety->status === 'failed') {
            $this->error('Backup pengaman gagal, pemulihan dibatalkan: '.$safety->error);

            return self::FAILURE;
        }

        try {
            $backups->restore($path);
        } catch (\Throwable $e) {
            $this->error('Pemulihan gagal: '.$e->getMessage().". Backup pengaman: {$safety->filename}");

            return self::FAILURE;
        }
        Artisan::call('optimize:clear');
        $this->info("Pemulihan selesai. Backup pengaman sebelum pemulihan: {$safety->filename}");

        return self::SUCCESS;
    }
}
