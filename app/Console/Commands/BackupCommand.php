<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;

class BackupCommand extends Command
{
    protected $signature = 'sapore:backup {--trigger=schedule : schedule | manual}';

    protected $description = 'Buat backup terenkripsi (database + file) dan kirim ke Google Drive bila dikonfigurasi';

    public function handle(BackupService $backups): int
    {
        $run = $backups->run($this->option('trigger'));
        if ($run->status === 'failed') {
            $this->error('Backup gagal: '.$run->error);

            return self::FAILURE;
        }
        $this->info("Backup {$run->filename} ({$run->status}, ".number_format(($run->size_bytes ?? 0) / 1024, 0, ',', '.').' KB)');
        if ($run->status === 'partial') {
            $this->warn('Tersimpan di server tetapi gagal dikirim ke Google Drive: '.$run->error);
        }

        return self::SUCCESS;
    }
}
