<?php

namespace App\Console\Commands;

use App\Models\DailyMenuStock;
use App\Services\DailyStockService;
use Illuminate\Console\Command;

class RecountPortions extends Command
{
    protected $signature = 'sapore:recount-porsi {--from= : Tanggal awal (YYYY-MM-DD), bawaan hari ini}';

    protected $description = 'Hitung ulang porsi "Terpesan" di Stok Menu Harian dari data order';

    public function handle(DailyStockService $daily): int
    {
        $from = $this->option('from') ?: today()->toDateString();
        $cache = [];
        $fixed = 0;

        foreach (DailyMenuStock::whereDate('stock_date', '>=', $from)->get() as $row) {
            $date = $row->stock_date->toDateString();
            $cache["{$row->branch_id}|{$date}"] ??= $daily->orderedByMenu($row->branch_id, $date);
            $sold = $cache["{$row->branch_id}|{$date}"][$row->menu_id] ?? 0;

            if ($sold !== $row->sold) {
                $this->line("{$date} cabang {$row->branch_id} menu {$row->menu_id}: {$row->sold} -> {$sold}");
                $row->update(['sold' => $sold]);
                $fixed++;
            }
        }
        $this->info("{$fixed} baris diperbaiki.");

        return self::SUCCESS;
    }
}
