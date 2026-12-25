<?php

namespace App\Services;

use App\Models\BackupRun;
use App\Models\User;
use Carbon\Carbon;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Backup terenkripsi: database + file unggahan -> zip -> dienkripsi (libsodium) dengan BACKUP_PASSPHRASE
 * -> disimpan di storage/app/backups dan dikirim ke Google Drive bila sudah dikonfigurasi.
 * Simpan BACKUP_PASSPHRASE di tempat aman lain: tanpa itu backup tidak bisa dibuka.
 */
class BackupService
{
    private const MAGIC = 'SBK1';

    private const CHUNK = 65536;

    public function __construct(private readonly DatabaseDumper $dumper, private readonly GoogleDriveClient $drive)
    {
    }

    public static function dir(): string
    {
        return storage_path('app/backups');
    }

    public function configured(): bool
    {
        return filled(config('sapore.backup.passphrase'));
    }

    public function run(string $trigger = 'schedule', ?User $by = null): BackupRun
    {
        $run = BackupRun::create(['trigger' => $trigger, 'status' => 'running', 'created_by' => $by?->id]);
        $tmp = self::dir().'/tmp-'.bin2hex(random_bytes(4));

        try {
            if (! $this->configured()) {
                throw new RuntimeException('BACKUP_PASSPHRASE belum diatur di .env.');
            }
            @mkdir($tmp, 0775, true);
            $this->dumper->dumpTo("{$tmp}/database.sql");
            $this->zip($tmp);

            $name = 'sapore-'.now()->format('Ymd-His').'-'.$trigger.'.sbk';
            $dest = self::dir().'/'.$name;
            $this->encryptFile("{$tmp}/backup.zip", $dest);
            $run->update(['filename' => $name, 'size_bytes' => filesize($dest)]);

            if ($this->drive->configured()) {
                try {
                    $run->drive_file_id = $this->drive->upload($dest, $name);
                } catch (Throwable $e) {
                    $run->forceFill(['status' => 'partial', 'error' => mb_substr($e->getMessage(), 0, 500)])->save();
                }
            }
            if ($run->status === 'running') {
                $run->status = 'ok';
            }
            $run->save();
            $this->prune();
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
        } finally {
            $this->rrmdir($tmp);
        }

        return $run->fresh();
    }

    private function zip(string $tmp): void
    {
        $zip = new ZipArchive;
        if ($zip->open("{$tmp}/backup.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Tidak bisa membuat arsip backup.');
        }
        $zip->addFile("{$tmp}/database.sql", 'database.sql');
        $public = storage_path('app/public');
        if (is_dir($public)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && $file->getFilename() !== '.gitignore') {
                    $zip->addFile($file->getPathname(), 'public/'.ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($public))), '/'));
                }
            }
        }
        $zip->close();
    }

    private function key(): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('BACKUP_PASSPHRASE belum diatur di .env.');
        }

        return hash_pbkdf2('sha256', (string) config('sapore.backup.passphrase'), 'sapore-backup-v1', 100000, 32, true);
    }

    public function encryptFile(string $in, string $out): void
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key());
        $r = fopen($in, 'rb');
        $w = fopen($out, 'wb');
        fwrite($w, self::MAGIC.$header);

        $chunk = (string) fread($r, self::CHUNK);
        while (true) {
            $next = (string) fread($r, self::CHUNK);
            $last = $next === '';
            $tag = $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);
            fwrite($w, pack('N', strlen($cipher)).$cipher);
            if ($last) {
                break;
            }
            $chunk = $next;
        }
        fclose($r);
        fclose($w);
    }

    public function decryptFile(string $in, string $out): void
    {
        $r = fopen($in, 'rb');
        $head = (string) fread($r, strlen(self::MAGIC) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (! str_starts_with($head, self::MAGIC)) {
            throw new RuntimeException('File bukan backup SAPORE.');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($head, strlen(self::MAGIC)), $this->key());
        $w = fopen($out, 'wb');
        $finished = false;
        while (! feof($r) && ($len = fread($r, 4)) !== '' && strlen($len) === 4) {
            $cipher = (string) fread($r, unpack('N', $len)[1]);
            $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher);
            if ($res === false) {
                throw new RuntimeException('Passphrase salah atau file backup rusak.');
            }
            fwrite($w, $res[0]);
            $finished = $res[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }
        fclose($r);
        fclose($w);
        if (! $finished) {
            throw new RuntimeException('File backup terpotong atau rusak.');
        }
    }

    /** Pulihkan database dan file dari file .sbk. Pemanggil bertanggung jawab membuat backup sebelumnya. */
    public function restore(string $file): void
    {
        $tmp = self::dir().'/restore-'.bin2hex(random_bytes(4));
        @mkdir($tmp, 0775, true);

        try {
            $this->decryptFile($file, "{$tmp}/backup.zip");
            $zip = new ZipArchive;
            if ($zip->open("{$tmp}/backup.zip") !== true) {
                throw new RuntimeException('Arsip backup tidak bisa dibuka.');
            }
            $zip->extractTo($tmp);
            $zip->close();

            $this->dumper->restoreFrom("{$tmp}/database.sql");
            if (is_dir("{$tmp}/public")) {
                $this->rcopy("{$tmp}/public", storage_path('app/public'));
            }
        } finally {
            $this->rrmdir($tmp);
        }
    }

    /** @return array<int, array{name: string, size: int, modified: int}> terbaru dulu */
    public function localFiles(): array
    {
        $out = [];
        foreach (glob(self::dir().'/sapore-*.sbk') ?: [] as $f) {
            $out[] = ['name' => basename($f), 'size' => (int) filesize($f), 'modified' => (int) filemtime($f)];
        }
        usort($out, fn ($a, $b) => $b['modified'] <=> $a['modified']);

        return $out;
    }

    /**
     * Berkas yang boleh dibuang: semua yang lebih baru dari `keep_daily` hari dipertahankan; di luar itu hanya yang
     * terbaru per minggu selama `keep_weekly` minggu. Nama yang tidak dikenali tidak pernah dibuang.
     *
     * @param  string[]  $names
     * @return string[]
     */
    public function toDelete(array $names, ?Carbon $now = null): array
    {
        $now ??= now();
        $dailyCutoff = $now->copy()->subDays((int) config('sapore.backup.keep_daily'));
        $weeklyCutoff = $dailyCutoff->copy()->subWeeks((int) config('sapore.backup.keep_weekly'));

        $parsed = [];
        foreach ($names as $name) {
            if (preg_match('/^sapore-(\d{8})-(\d{6})-/', $name, $m)) {
                $parsed[$name] = Carbon::createFromFormat('YmdHis', $m[1].$m[2]);
            }
        }
        arsort($parsed); // terbaru dulu

        $delete = [];
        $weekKept = [];
        foreach ($parsed as $name => $at) {
            if ($at->greaterThanOrEqualTo($dailyCutoff)) {
                continue;
            }
            $week = $at->format('o-W');
            if ($at->greaterThanOrEqualTo($weeklyCutoff) && ! isset($weekKept[$week])) {
                $weekKept[$week] = true;

                continue;
            }
            $delete[] = $name;
        }

        return $delete;
    }

    private function prune(): void
    {
        $local = array_column($this->localFiles(), 'name');
        foreach ($this->toDelete($local) as $name) {
            @unlink(self::dir().'/'.$name);
        }

        if ($this->drive->configured()) {
            try {
                $remote = collect($this->drive->list());
                foreach ($this->toDelete($remote->pluck('name')->all()) as $name) {
                    $this->drive->delete($remote->firstWhere('name', $name)['id']);
                }
            } catch (Throwable) {
                // pembersihan Drive gagal tidak boleh menggagalkan backup
            }
        }
    }

    private function rcopy(string $from, string $to): void
    {
        @mkdir($to, 0775, true);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $item) {
            $target = $to.'/'.substr($item->getPathname(), strlen($from) + 1);
            $item->isDir() ? @mkdir($target, 0775, true) : copy($item->getPathname(), $target);
        }
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
