<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Ingredient;
use App\Models\Stock;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;

/** Perbaikan yang sudah ditentukan (daftar tetap): tidak ada SQL atau perintah bebas. Selalu ada pratinjau dan catatan audit. */
class RepairService
{
    public const ACTIONS = [
        'sync_stock' => 'Lengkapi baris stok',
        'recount_portions' => 'Hitung ulang porsi harian',
        'recalc_costs' => 'Hitung ulang HPP semua resep',
        'clear_cache' => 'Bersihkan cache aplikasi',
    ];

    public function __construct(private readonly DailyStockService $daily, private readonly RecipeCostService $costs)
    {
    }

    public function preview(string $key): string
    {
        $this->assertKnown($key);

        return match ($key) {
            'sync_stock' => max(0, Branch::count() * Ingredient::count() - Stock::count()).' baris stok (0) akan dibuat. Stok yang ada tidak diubah.',
            'recount_portions' => count($changes = $this->daily->recount(today()->toDateString(), true)).' baris porsi akan dikoreksi'
                .($changes ? ': '.collect($changes)->take(5)->map(fn ($c) => "{$c['date']} menu {$c['menu_id']} {$c['from']}→{$c['to']}")->implode('; ') : '.'),
            'recalc_costs' => 'HPP semua resep dan menu dihitung ulang dari harga bahan saat ini.',
            'clear_cache' => 'Cache konfigurasi, tampilan, dan rute dibersihkan. Data tidak berubah.',
        };
    }

    public function run(string $key, ?int $userId = null): string
    {
        $this->assertKnown($key);

        $result = match ($key) {
            'sync_stock' => (function () {
                Artisan::call('sapore:sync-stock');

                return trim(Artisan::output());
            })(),
            'recount_portions' => count($this->daily->recount(today()->toDateString())).' baris porsi dikoreksi.',
            'recalc_costs' => (function () {
                $this->costs->recalculateAll();

                return 'HPP dihitung ulang.';
            })(),
            'clear_cache' => (function () {
                Artisan::call('optimize:clear');

                return 'Cache dibersihkan.';
            })(),
        };

        AuditLog::record('repair', ['action' => $key, 'result' => $result], $userId);

        return $result;
    }

    private function assertKnown(string $key): void
    {
        if (! isset(self::ACTIONS[$key])) {
            throw new InvalidArgumentException('Perbaikan tidak dikenal.');
        }
    }
}
