<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\DiningTable;
use App\Models\Order;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Manajemen meja. Hanya aktif bila diaktifkan di Pengaturan Usaha (bawaan: mati, perilaku lama tidak berubah).
 *
 * - Satu meja hanya boleh punya satu order Open. Meja kosong lagi saat order dibayar atau di-void.
 * - Pesanan Take Away tidak memakai meja. "Wajib pilih meja" (opsional) berlaku untuk Dine In.
 * - Nama meja disalin ke orders.table_label sehingga struk dan laporan lama tetap bekerja.
 * - resolve() dipanggil di dalam transaksi order; baris meja dikunci agar dua kasir tidak mengambil meja yang sama.
 */
class TableService
{
    /**
     * @param  array<string, mixed>  $header
     * @return array<string, mixed> header dengan dining_table_id dan table_label yang sudah divalidasi
     */
    public function resolve(array $header, int $branchId, ?int $exceptOrderId = null): array
    {
        $settings = app(SettingsService::class);
        if (! $settings->tablesEnabled()) {
            unset($header['dining_table_id']); // fitur mati: abaikan, table_label bebas seperti dulu

            return $header;
        }

        if (($header['order_type'] ?? 'dine_in') === 'take_away') {
            $header['dining_table_id'] = null;

            return $header;
        }

        $tableId = (int) ($header['dining_table_id'] ?? 0) ?: null;
        if (! $tableId) {
            if ($settings->tableRequired()) {
                throw new InvalidArgumentException('Pilih meja untuk pesanan Dine In.');
            }
            $header['dining_table_id'] = null;

            return $header;
        }

        $table = DiningTable::where('branch_id', $branchId)->where('is_active', true)->lockForUpdate()->find($tableId);
        if (! $table) {
            throw new InvalidArgumentException('Meja tidak ditemukan atau tidak aktif di cabang ini.');
        }
        $busy = Order::where('dining_table_id', $table->id)->where('status', OrderStatus::Open->value)
            ->when($exceptOrderId, fn ($q) => $q->where('id', '!=', $exceptOrderId))->first();
        if ($busy) {
            throw new RuntimeException("{$table->name} sedang dipakai order {$busy->number}.");
        }

        $header['dining_table_id'] = $table->id;
        $header['table_label'] = $table->name;

        return $header;
    }

    /** Meja aktif satu cabang beserta order yang memakainya, terurut area lalu nama (angka diurut alami: Meja 2 sebelum Meja 10). */
    public function board(int $branchId, bool $onlyActive = true): Collection
    {
        return DiningTable::with('heldOrder')->where('branch_id', $branchId)
            ->when($onlyActive, fn ($q) => $q->where('is_active', true))->get()
            ->sort(fn ($a, $b) => strnatcasecmp(($a->area ?? '').'|'.$a->name, ($b->area ?? '').'|'.$b->name))->values();
    }

    /**
     * Kosongkan meja (pelanggan sudah pergi): melepas order yang sudah dibayar dari meja ini.
     * Ditolak bila masih ada order yang belum dibayar. Mengembalikan jumlah order yang dilepas (0 = sudah kosong).
     */
    public function release(DiningTable $table, ?\App\Models\User $by = null): int
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($table) {
            $open = Order::where('dining_table_id', $table->id)->where('status', OrderStatus::Open->value)->lockForUpdate()->first();
            if ($open) {
                throw new RuntimeException("{$table->name} masih punya order yang belum dibayar ({$open->number}). Bayar atau void dulu.");
            }

            return Order::where('dining_table_id', $table->id)
                ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Returned->value])
                ->whereNull('table_released_at')
                ->update(['table_released_at' => now()]);
        });
    }
}
