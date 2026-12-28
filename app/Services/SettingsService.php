<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Pengaturan usaha. Urutan prioritas:
 *   1. tarif khusus cabang (khusus pajak dan service, kolom branches.tax_rate / service_rate bila tidak NULL)
 *   2. pengaturan umum yang disimpan di database (diubah dari menu Pengaturan > Pengaturan Usaha)
 *   3. nilai bawaan di config/sapore.php (dari .env)
 *
 * Nilai 0 sah (mis. tanpa service charge) dan tidak dianggap "kosong".
 * Perubahan hanya berlaku untuk order BARU: tarif yang dipakai disalin ke tiap order saat dibuat.
 */
class SettingsService
{
    public const CACHE_KEY = 'sapore.settings';

    /** @return array<string, ?string> */
    public function all(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => Setting::pluck('value', 'key')->all());
    }

    public function get(string $key): ?string
    {
        $value = $this->all()[$key] ?? null;

        return $value === '' ? null : $value;
    }

    public function set(string $key, string|int|float|null $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value]);
    }

    /** @param array<string, string|int|float|null> $values */
    public function setMany(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value);
        }
    }

    /** Pilihan cepat catatan item. Bisa diganti lewat pengaturan `item_note_presets` (dipisah koma). @return array<int, string> */
    public function notePresets(): array
    {
        $raw = $this->get('item_note_presets');
        $list = $raw ? array_filter(array_map('trim', explode(',', $raw))) : ['Panas', 'Dingin', 'Tanpa gula', 'Kurang manis', 'Pedas', 'Tidak pedas'];

        return array_values($list);
    }

    /** Pajak dalam persen (string, mis. "10" atau "11.5"). */
    public function taxRate(?int $branchId = null): string
    {
        return $this->rate('tax_rate', 10, $branchId);
    }

    /** Service charge dalam persen. */
    public function serviceRate(?int $branchId = null): string
    {
        return $this->rate('service_rate', 5, $branchId);
    }

    /** Target food cost (persen). */
    public function foodCostTarget(): string
    {
        return $this->percent($this->get('food_cost_target') ?? config('sapore.food_cost_target', 35));
    }

    /** @return array{name: string, footer: string, paper: int} */
    public function receipt(): array
    {
        $paper = (int) ($this->get('receipt_paper') ?? config('sapore.receipt.paper', 80));

        return [
            'name' => (string) ($this->get('receipt_name') ?? config('sapore.receipt.name', 'SAPORÉ')),
            'footer' => (string) ($this->get('receipt_footer') ?? config('sapore.receipt.footer', 'Terima kasih atas kunjungan Anda')),
            'paper' => $paper === 58 ? 58 : 80,
        ];
    }

    /**
     * Manajemen meja aktif? Otomatis aktif begitu sudah ada meja aktif (Penjualan > Meja), kecuali dimatikan
     * secara sadar di Pengaturan Usaha. Setelah diatur di sana, pilihan itu yang dipakai.
     */
    public function tablesEnabled(): bool
    {
        $v = $this->get('table_management');
        if ($v === '1' || $v === '0') {
            return $v === '1';
        }

        return \App\Models\DiningTable::where('is_active', true)->exists();
    }

    /**
     * Kapan meja kosong lagi: 'manual' = tetap terisi setelah dibayar sampai dikosongkan (bayar di depan, bawaan);
     * 'on_payment' = kosong begitu order dibayar (bayar di belakang).
     */
    public function tableRelease(): string
    {
        return $this->get('table_release') === 'on_payment' ? 'on_payment' : 'manual';
    }

    /** Mode manual: kosongkan otomatis N menit setelah dibayar. 0 = hanya manual. */
    public function tableReleaseMinutes(): int
    {
        return max(0, min(720, (int) $this->get('table_release_minutes')));
    }

    /** Dine In wajib memilih meja. Hanya bermakna bila manajemen meja aktif. */
    public function tableRequired(): bool
    {
        return $this->tablesEnabled() && $this->get('table_required') === '1';
    }

    private const KITCHEN_KEYS = ['kitchen_print', 'kitchen_mode', 'kitchen_trigger', 'kitchen_copies', 'kitchen_notes'];

    /** Cetak struk dapur aktif? (Pengaturan > Cetak Dapur, mendukung override per cabang). Bawaan: tidak. */
    public function kitchenEnabled(?int $branchId = null): bool
    {
        return $this->kitchenValue('kitchen_print', $branchId) === '1';
    }

    /** combined = satu struk makanan + minuman; split = struk terpisah per stasiun (makanan / minuman). */
    public function kitchenMode(?int $branchId = null): string
    {
        return $this->kitchenValue('kitchen_mode', $branchId) === 'split' ? 'split' : 'combined';
    }

    /** with_receipt = ikut tercetak saat kasir mencetak struk; on_order = saat order dibuat/ditambah; manual = hanya lewat tombol. */
    public function kitchenTrigger(?int $branchId = null): string
    {
        $t = (string) $this->kitchenValue('kitchen_trigger', $branchId);

        return in_array($t, ['with_receipt', 'on_order', 'manual'], true) ? $t : 'with_receipt';
    }

    public function kitchenCopies(?int $branchId = null): int
    {
        return max(1, min(3, (int) ($this->kitchenValue('kitchen_copies', $branchId) ?: 1)));
    }

    public function kitchenShowNotes(?int $branchId = null): bool
    {
        return $this->kitchenValue('kitchen_notes', $branchId) !== '0'; // bawaan: tampil
    }

    public function hasKitchenOverride(int $branchId): bool
    {
        $all = $this->all();
        foreach (self::KITCHEN_KEYS as $key) {
            if (($all[$this->branchKitchenKey($branchId, $key)] ?? null) !== null && $all[$this->branchKitchenKey($branchId, $key)] !== '') {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string|int|float|null> $values */
    public function setBranchKitchen(int $branchId, array $values): void
    {
        $mapped = [];
        foreach (self::KITCHEN_KEYS as $key) {
            if (array_key_exists($key, $values)) {
                $mapped[$this->branchKitchenKey($branchId, $key)] = $values[$key];
            }
        }
        $this->setMany($mapped);
    }

    public function clearBranchKitchen(int $branchId): void
    {
        $keys = array_map(fn (string $key) => $this->branchKitchenKey($branchId, $key), self::KITCHEN_KEYS);
        Setting::whereIn('key', $keys)->delete();
        Cache::forget(self::CACHE_KEY);
    }

    private function kitchenValue(string $key, ?int $branchId): ?string
    {
        if ($branchId) {
            $override = $this->get($this->branchKitchenKey($branchId, $key));
            if ($override !== null) {
                return $override;
            }
        }

        return $this->get($key);
    }

    private function branchKitchenKey(int $branchId, string $key): string
    {
        return "branch.{$branchId}.{$key}";
    }

    private function rate(string $key, int $fallback, ?int $branchId): string
    {
        if ($branchId) {
            $branch = Branch::whereKey($branchId)->first(['id', $key]);
            if ($branch && $branch->{$key} !== null) {
                return $this->percent($branch->{$key});
            }
        }

        return $this->percent($this->get($key) ?? config("sapore.{$key}", $fallback));
    }

    /** "10.00" -> "10", "11.50" -> "11.5", "0.00" -> "0". */
    private function percent(mixed $value): string
    {
        $v = number_format((float) $value, 2, '.', '');

        return rtrim(rtrim($v, '0'), '.') ?: '0';
    }
}
