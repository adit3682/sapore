<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Drive lewat OAuth milik akun Google Anda sendiri (refresh token). Memakai cakupan `drive.file`: aplikasi
 * hanya bisa melihat file dan folder yang ia buat sendiri. Folder "SAPORE Backup" dibuat otomatis.
 * Dapatkan refresh token dengan `php artisan sapore:google-auth`.
 */
class GoogleDriveClient
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const API = 'https://www.googleapis.com/drive/v3';

    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function configured(): bool
    {
        return filled(config('sapore.backup.google_client_id')) && filled(config('sapore.backup.google_client_secret'))
            && filled(config('sapore.backup.google_refresh_token'));
    }

    private function token(): string
    {
        return Cache::remember('sapore.drive.token', now()->addMinutes(45), function () {
            $r = Http::asForm()->post(self::TOKEN_URL, [
                'client_id' => config('sapore.backup.google_client_id'),
                'client_secret' => config('sapore.backup.google_client_secret'),
                'refresh_token' => config('sapore.backup.google_refresh_token'),
                'grant_type' => 'refresh_token',
            ]);
            if (! $r->successful() || ! $r->json('access_token')) {
                throw new RuntimeException('Gagal masuk ke Google Drive: '.($r->json('error_description') ?? $r->json('error') ?? $r->status()));
            }

            return (string) $r->json('access_token');
        });
    }

    private function folderId(): string
    {
        if ($id = $this->settings->get('backup_drive_folder_id')) {
            return $id;
        }
        $r = Http::withToken($this->token())->post(self::API.'/files', [
            'name' => 'SAPORE Backup', 'mimeType' => 'application/vnd.google-apps.folder',
        ]);
        if (! $r->successful()) {
            throw new RuntimeException('Gagal membuat folder di Google Drive: '.$r->status());
        }
        $this->settings->set('backup_drive_folder_id', (string) $r->json('id'));
        Cache::forget(SettingsService::CACHE_KEY);

        return (string) $r->json('id');
    }

    public function upload(string $path, string $name): string
    {
        $boundary = 'sapore'.bin2hex(random_bytes(8));
        $meta = json_encode(['name' => $name, 'parents' => [$this->folderId()]]);
        $body = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n{$meta}\r\n"
            ."--{$boundary}\r\nContent-Type: application/octet-stream\r\n\r\n".file_get_contents($path)."\r\n--{$boundary}--";

        $r = Http::withToken($this->token())->withBody($body, "multipart/related; boundary={$boundary}")
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart');
        if (! $r->successful() || ! $r->json('id')) {
            throw new RuntimeException('Gagal mengunggah ke Google Drive: '.($r->json('error.message') ?? $r->status()));
        }

        return (string) $r->json('id');
    }

    /** @return array<int, array{id: string, name: string}> */
    public function list(): array
    {
        $r = Http::withToken($this->token())->get(self::API.'/files', [
            'q' => "'".$this->folderId()."' in parents and trashed = false",
            'fields' => 'files(id,name)', 'pageSize' => 1000,
        ]);
        if (! $r->successful()) {
            throw new RuntimeException('Gagal membaca Google Drive: '.$r->status());
        }

        return $r->json('files') ?? [];
    }

    public function delete(string $id): void
    {
        Http::withToken($this->token())->delete(self::API.'/files/'.$id);
    }
}
