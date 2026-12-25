<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/** Mendapatkan refresh token Google Drive lewat "device flow" (tanpa halaman callback). */
class GoogleAuthCommand extends Command
{
    protected $signature = 'sapore:google-auth {--no-wait : Jangan menunggu antar pengecekan (untuk uji)}';

    protected $description = 'Hubungkan Google Drive untuk backup dan tampilkan GOOGLE_REFRESH_TOKEN';

    public function handle(): int
    {
        $id = config('sapore.backup.google_client_id') ?: $this->ask('GOOGLE_CLIENT_ID');
        $secret = config('sapore.backup.google_client_secret') ?: $this->secret('GOOGLE_CLIENT_SECRET');

        $code = Http::asForm()->post('https://oauth2.googleapis.com/device/code', [
            'client_id' => $id, 'scope' => 'https://www.googleapis.com/auth/drive.file',
        ]);
        if (! $code->successful()) {
            $this->error('Gagal memulai: '.($code->json('error_description') ?? $code->status()).'. Pastikan jenis OAuth client adalah "TVs and Limited Input devices".');

            return self::FAILURE;
        }

        $this->info('Buka '.$code->json('verification_url').' lalu masukkan kode: '.$code->json('user_code'));
        $this->line('Menunggu Anda menyetujui akses...');

        $interval = max(1, (int) $code->json('interval', 5));
        $deadline = time() + (int) $code->json('expires_in', 600);
        while (time() < $deadline) {
            if (! $this->option('no-wait')) {
                sleep($interval);
            }
            $r = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'client_id' => $id, 'client_secret' => $secret, 'device_code' => $code->json('device_code'),
                'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            ]);
            if ($r->successful() && $r->json('refresh_token')) {
                $this->newLine();
                $this->info('Berhasil. Tambahkan baris berikut ke .env lalu jalankan php artisan config:cache:');
                $this->line("GOOGLE_CLIENT_ID={$id}");
                $this->line("GOOGLE_CLIENT_SECRET={$secret}");
                $this->line('GOOGLE_REFRESH_TOKEN='.$r->json('refresh_token'));

                return self::SUCCESS;
            }
            if (! in_array($r->json('error'), ['authorization_pending', 'slow_down'], true)) {
                $this->error('Gagal: '.($r->json('error_description') ?? $r->json('error') ?? $r->status()));

                return self::FAILURE;
            }
            if ($this->option('no-wait')) {
                break;
            }
        }
        $this->error('Waktu habis sebelum disetujui.');

        return self::FAILURE;
    }
}
