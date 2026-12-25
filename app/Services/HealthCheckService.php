<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\BackupRun;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\Stock;

/** Pemeriksaan kesehatan sistem untuk Super Admin. Tiap temuan bisa punya perbaikan yang sudah ditentukan. */
class HealthCheckService
{
    public function __construct(private readonly DailyStockService $daily, private readonly BackupService $backups)
    {
    }

    /** @return array<int, array{key: string, label: string, status: string, detail: string, repair: ?string}> */
    public function checks(): array
    {
        $out = [];
        $add = function (string $key, string $label, string $status, string $detail, ?string $repair = null) use (&$out) {
            $out[] = compact('key', 'label', 'status', 'detail', 'repair');
        };

        $negative = Stock::where('quantity', '<', 0)->count();
        $add('negative_stock', 'Stok minus', $negative ? 'warn' : 'ok',
            $negative ? "{$negative} bahan bernilai minus. Periksa penerimaan barang atau lakukan opname." : 'Tidak ada stok minus.');

        $missing = max(0, Branch::count() * Ingredient::count() - Stock::count());
        $add('missing_stock_rows', 'Baris stok belum lengkap', $missing ? 'warn' : 'ok',
            $missing ? "{$missing} baris stok (bahan x cabang) belum ada." : 'Semua bahan punya baris stok di tiap cabang.', $missing ? 'sync_stock' : null);

        $mismatch = count($this->daily->recount(today()->toDateString(), true));
        $add('portion_mismatch', 'Porsi harian tidak cocok dengan order', $mismatch ? 'warn' : 'ok',
            $mismatch ? "{$mismatch} baris Stok Menu Harian berbeda dari jumlah order." : 'Porsi harian cocok dengan order.', $mismatch ? 'recount_portions' : null);

        $stale = Order::where('status', OrderStatus::Open->value)->where('created_at', '<', now()->subHours(12))->count();
        $add('stale_orders', 'Order Tersimpan lama', $stale ? 'warn' : 'ok',
            $stale ? "{$stale} order masih Tersimpan lebih dari 12 jam (menahan stok dan meja)." : 'Tidak ada order Tersimpan yang menggantung.');

        $failed = PrintJob::where('status', 'failed')->where('created_at', '>=', now()->subDay())->count();
        $add('failed_prints', 'Cetakan gagal (24 jam)', $failed ? 'warn' : 'ok',
            $failed ? "{$failed} cetakan gagal. Periksa printer di Antrean Cetak." : 'Tidak ada cetakan gagal.');

        if (! $this->backups->configured()) {
            $add('backup', 'Backup', 'fail', 'BACKUP_PASSPHRASE belum diatur di .env, backup belum bisa berjalan.');
        } else {
            $last = BackupRun::whereIn('status', ['ok', 'partial'])->latest()->first();
            $age = $last ? (int) $last->created_at->diffInHours(now()) : null;
            $add('backup', 'Backup', $last === null ? 'fail' : ($age > 26 || $last->status === 'partial' ? 'warn' : 'ok'),
                $last === null ? 'Belum pernah ada backup berhasil.'
                    : "Terakhir {$last->created_at->format('d M H:i')} ({$age} jam lalu)".($last->status === 'partial' ? '. Belum terkirim ke Google Drive.' : '.'));
        }

        $free = @disk_free_space(storage_path());
        if ($free !== false) {
            $gb = round($free / 1073741824, 1);
            $add('disk', 'Ruang disk', $gb < 1 ? 'fail' : ($gb < 3 ? 'warn' : 'ok'), "Sisa {$gb} GB.");
        }

        return $out;
    }
}
