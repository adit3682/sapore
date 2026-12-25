<?php

namespace App\Console\Commands;

use App\Services\DailyStockService;
use Illuminate\Console\Command;

class RecountPortions extends Command
{
    protected $signature = 'sapore:recount-porsi {--from= : Tanggal awal (YYYY-MM-DD), bawaan hari ini}';

    protected $description = 'Hitung ulang porsi "Terpesan" di Stok Menu Harian dari data order';

    public function handle(DailyStockService $daily): int
    {
        $changes = $daily->recount($this->option('from') ?: today()->toDateString());
        foreach ($changes as $c) {
            $this->line("{$c['date']} cabang {$c['branch_id']} menu {$c['menu_id']}: {$c['from']} -> {$c['to']}");
        }
        $this->info(count($changes).' baris diperbaiki.');

        return self::SUCCESS;
    }
}
