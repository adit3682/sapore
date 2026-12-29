<?php

namespace App\Console\Commands;

use App\Models\DailyMenuStock;
use App\Models\Menu;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class PurgeTrash extends Command
{
    protected $signature = 'sapore:purge-trash {--days=30 : Umur minimal di Sampah sebelum dibuang permanen}';

    protected $description = 'Buang permanen order dan menu yang sudah lama di Sampah';

    public function handle(): int
    {
        $cutoff = now()->subDays(max(1, (int) $this->option('days')));
        $count = 0;

        foreach ([Order::class, Menu::class] as $model) {
            foreach ($model::onlyTrashed()->where('deleted_at', '<', $cutoff)->get() as $record) {
                if ($this->hasRecapHistory($record)) {
                    $this->warn(class_basename($model)." #{$record->id} masih punya histori rekap/stok, dilewati.");

                    continue;
                }
                try {
                    $record->forceDelete();
                    $count++;
                } catch (QueryException $e) {
                    $this->warn(class_basename($model)." #{$record->id} masih dipakai data lain, dilewati.");
                }
            }
        }
        $this->info("{$count} data dibuang permanen.");

        return self::SUCCESS;
    }

    private function hasRecapHistory(Order|Menu $record): bool
    {
        if ($record instanceof Menu) {
            return DailyMenuStock::where('menu_id', $record->id)->exists();
        }

        $status = $record->status instanceof \BackedEnum ? $record->status->value : (string) $record->status;

        return in_array($status, ['paid', 'returned', 'void'], true)
            || DB::table('order_returns')->where('order_id', $record->id)->exists();
    }
}
