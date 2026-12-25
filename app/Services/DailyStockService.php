<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\DailyMenuStock;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageItem;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * Kuota porsi menu per hari (mis. "Sapi BBQ 11 porsi").
 *
 * - Porsi DIPESAN saat order dibuat/diubah (bukan saat dibayar), supaya kasir berikutnya langsung melihat sisa yang benar.
 * - Void mengembalikan porsi; retur mode "restock" mengembalikan porsi; retur "waste" tidak (makanan sudah dimasak).
 * - Paket memakai porsi menu isinya (jumlah paket x qty menu di dalam paket).
 * - Menu tanpa baris kuota (dan tanpa kuota default) tidak dibatasi.
 * - reserve()/release() harus dipanggil di dalam transaksi database; baris dikunci agar dua kasir tidak menjual porsi yang sama.
 */
class DailyStockService
{
    /**
     * @param  array<int, array{type: string, id: int|string, qty: int|float|string}>  $lines
     * @return array<int, int> menu_id => jumlah porsi (dibulatkan ke atas)
     */
    public function demand(array $lines): array
    {
        $packageIds = collect($lines)->where('type', 'package')->pluck('id')->map(fn ($i) => (int) $i)->unique()->all();
        $packageItems = $packageIds ? PackageItem::whereIn('package_id', $packageIds)->get()->groupBy('package_id') : collect();

        $raw = [];
        foreach ($lines as $l) {
            $id = (int) $l['id'];
            $qty = (float) $l['qty'];
            if (($l['type'] ?? '') === 'menu') {
                $raw[$id] = ($raw[$id] ?? 0) + $qty;
            } elseif (($l['type'] ?? '') === 'package') {
                foreach ($packageItems[$id] ?? [] as $pi) {
                    $raw[(int) $pi->menu_id] = ($raw[(int) $pi->menu_id] ?? 0) + $qty * (float) $pi->qty;
                }
            }
        }

        return collect($raw)->map(fn ($n) => (int) ceil($n - 0.0001))->filter(fn ($n) => $n > 0)->sortKeys()->all();
    }

    /** @param array<int, array{type: string, id: int|string, qty: int|float|string}> $lines */
    public function reserve(int $branchId, string $date, array $lines, ?int $exceptOrderId = null): void
    {
        $demand = $this->demand($lines);
        if (! $demand) {
            return;
        }
        $menus = Menu::whereIn('id', array_keys($demand))->get()->keyBy('id');

        foreach ($demand as $menuId => $portions) { // urutan menu_id tetap: mencegah deadlock antar transaksi
            $menu = $menus[$menuId] ?? null;
            if (! $menu) {
                continue;
            }
            $row = $this->lockedRow($branchId, $date, $menu, $exceptOrderId);
            if (! $row) {
                continue; // tidak dibatasi
            }
            $left = $row->remaining();
            if ($portions > $left) {
                throw new RuntimeException($left <= 0
                    ? "{$menu->name} sudah habis hari ini."
                    : "{$menu->name} hanya tersisa {$left} porsi hari ini.");
            }
            $row->update(['sold' => $row->sold + $portions]);
        }
    }

    /** @param array<int, array{type: string, id: int|string, qty: int|float|string}> $lines */
    public function release(int $branchId, string $date, array $lines): void
    {
        foreach ($this->demand($lines) as $menuId => $portions) {
            $row = DailyMenuStock::where(['branch_id' => $branchId, 'menu_id' => $menuId])
                ->whereDate('stock_date', $date)->lockForUpdate()->first();
            if ($row) {
                $row->update(['sold' => max(0, $row->sold - $portions)]);
            }
        }
    }

    /**
     * Ubah pesanan dengan mode waste: hanya memesan selisih kenaikan porsi; porsi yang turun TIDAK dilepas
     * dan dikembalikan agar tercatat di orders.wasted_portions.
     *
     * @param  array<int, array{type: string, id: int|string, qty: int|float|string}>  $oldLines
     * @param  array<int, array{type: string, id: int|string, qty: int|float|string}>  $newLines
     * @return array<int, int> menu_id => jumlah porsi terbuang
     */
    public function reserveDelta(int $branchId, string $date, array $oldLines, array $newLines, ?int $exceptOrderId = null): array
    {
        $oldDemand = $this->demand($oldLines);
        $newDemand = $this->demand($newLines);
        $addLines = [];
        $wasted = [];

        foreach (array_unique(array_merge(array_keys($oldDemand), array_keys($newDemand))) as $menuId) {
            $diff = ($newDemand[$menuId] ?? 0) - ($oldDemand[$menuId] ?? 0);
            if ($diff > 0) {
                $addLines[] = ['type' => 'menu', 'id' => (int) $menuId, 'qty' => $diff];
            } elseif ($diff < 0) {
                $wasted[(int) $menuId] = -$diff;
            }
        }

        if ($addLines) {
            // null agar saat baris kuota dibuat ulang, porsi lama order ini tetap ikut terhitung sebelum ditambah delta
            $this->reserve($branchId, $date, $addLines, null);
        }

        return $wasted;
    }

    /**
     * Sisa porsi untuk katalog kasir. Kunci: "menu-{id}" dan "package-{id}"; item tanpa batas tidak ikut.
     *
     * @return array<string, int>
     */
    public function catalogRemaining(int $branchId, string $date): array
    {
        $rows = DailyMenuStock::where('branch_id', $branchId)->whereDate('stock_date', $date)->get()->keyBy('menu_id');

        $ordered = $this->orderedByMenu($branchId, $date);

        $perMenu = [];
        foreach (Menu::where('is_active', true)->get(['id', 'daily_quota']) as $m) {
            if ($rows->has($m->id)) {
                $perMenu[$m->id] = $rows[$m->id]->remaining();
            } elseif ($m->daily_quota !== null) {
                $perMenu[$m->id] = max(0, $m->daily_quota - ($ordered[$m->id] ?? 0)); // baris belum dibuat
            }
        }

        $out = [];
        foreach ($perMenu as $id => $left) {
            $out["menu-{$id}"] = $left;
        }
        foreach (Package::with('items')->where('is_active', true)->get() as $p) {
            $can = null;
            foreach ($p->items as $pi) {
                if (! array_key_exists($pi->menu_id, $perMenu)) {
                    continue;
                }
                $per = max(1.0, (float) $pi->qty);
                $n = (int) floor($perMenu[$pi->menu_id] / $per);
                $can = $can === null ? $n : min($can, $n);
            }
            if ($can !== null) {
                $out["package-{$p->id}"] = $can;
            }
        }

        return $out;
    }

    /** Buat baris kuota dari kuota harian default menu untuk tanggal itu (yang belum ada). */
    public function prepare(int $branchId, string $date): int
    {
        $made = 0;
        $ordered = $this->orderedByMenu($branchId, $date);
        foreach (Menu::where('is_active', true)->whereNotNull('daily_quota')->get() as $m) {
            $row = DailyMenuStock::firstOrCreate(
                ['branch_id' => $branchId, 'menu_id' => $m->id, 'stock_date' => $date],
                ['quota' => $m->daily_quota, 'sold' => $ordered[$m->id] ?? 0],
            );
            $made += $row->wasRecentlyCreated ? 1 : 0;
        }

        return $made;
    }

    /** Salin kuota dari tanggal lain (terpesan dihitung dari order tanggal tujuan) untuk menu yang belum punya baris di tanggal tujuan. */
    public function copy(int $branchId, string $fromDate, string $toDate): int
    {
        $made = 0;
        $ordered = $this->orderedByMenu($branchId, $toDate);
        foreach (DailyMenuStock::where('branch_id', $branchId)->whereDate('stock_date', $fromDate)->get() as $src) {
            $row = DailyMenuStock::firstOrCreate(
                ['branch_id' => $branchId, 'menu_id' => $src->menu_id, 'stock_date' => $toDate],
                ['quota' => $src->quota, 'sold' => $ordered[$src->menu_id] ?? 0],
            );
            $made += $row->wasRecentlyCreated ? 1 : 0;
        }

        return $made;
    }

    /** Buat atau ubah kuota. Baris baru langsung menghitung porsi yang sudah dipesan pada tanggal itu. */
    public function setQuota(int $branchId, int $menuId, string $date, int $quota): DailyMenuStock
    {
        $row = DailyMenuStock::where(['branch_id' => $branchId, 'menu_id' => $menuId])->whereDate('stock_date', $date)->first();
        if ($row) {
            $row->update(['quota' => $quota]);

            return $row;
        }

        return DailyMenuStock::create([
            'branch_id' => $branchId, 'menu_id' => $menuId, 'stock_date' => $date, 'quota' => $quota,
            'sold' => $this->orderedByMenu($branchId, $date)[$menuId] ?? 0,
        ]);
    }

    /**
     * Porsi per menu dari order yang tidak dibatalkan pada tanggal itu, dikurangi retur "restock".
     *
     * @return array<int, int> menu_id => porsi
     */
    /**
     * Hitung ulang porsi "terpesan" dari order. Mengembalikan baris yang berbeda (dan memperbaikinya kecuali $dryRun).
     *
     * @return array<int, array{date: string, branch_id: int, menu_id: int, from: int, to: int}>
     */
    public function recount(string $fromDate, bool $dryRun = false): array
    {
        $cache = [];
        $changes = [];
        foreach (DailyMenuStock::whereDate('stock_date', '>=', $fromDate)->get() as $row) {
            $date = $row->stock_date->toDateString();
            $cache["{$row->branch_id}|{$date}"] ??= $this->orderedByMenu($row->branch_id, $date);
            $sold = $cache["{$row->branch_id}|{$date}"][$row->menu_id] ?? 0;
            if ($sold !== $row->sold) {
                $changes[] = ['date' => $date, 'branch_id' => $row->branch_id, 'menu_id' => $row->menu_id, 'from' => (int) $row->sold, 'to' => $sold];
                if (! $dryRun) {
                    $row->update(['sold' => $sold]);
                }
            }
        }

        return $changes;
    }

    public function orderedByMenu(int $branchId, string $date, ?int $exceptOrderId = null): array
    {
        $orders = Order::with(['items', 'returns.items'])
            ->where('branch_id', $branchId)->whereDate('created_at', $date)
            ->get();

        $lines = [];
        $extraWaste = [];
        foreach ($orders as $order) {
            foreach ((array) ($order->wasted_portions ?? []) as $menuId => $portions) {
                $extraWaste[(int) $menuId] = ($extraWaste[(int) $menuId] ?? 0) + (int) $portions;
            }
            if ($exceptOrderId && $order->id === $exceptOrderId) {
                continue;
            }
            // order void hanya tetap dihitung bila dibatalkan sebagai waste (sudah dimasak)
            if ($order->status === OrderStatus::Void && $order->void_mode !== 'waste') {
                continue;
            }
            foreach ($order->items as $i) {
                $lines[] = ['type' => $i->item_type, 'id' => $i->item_id, 'qty' => (float) $i->qty];
            }
            foreach ($order->returns as $return) {
                if ($return->mode !== 'restock') {
                    continue;
                }
                foreach ($return->items as $i) {
                    $lines[] = ['type' => $i->item_type, 'id' => $i->item_id, 'qty' => -(float) $i->qty];
                }
            }
        }

        $totals = $this->demand($lines);
        foreach ($extraWaste as $menuId => $portions) {
            if ($portions > 0) {
                $totals[$menuId] = ($totals[$menuId] ?? 0) + $portions;
            }
        }
        ksort($totals);

        return $totals;
    }

    private function lockedRow(int $branchId, string $date, Menu $menu, ?int $exceptOrderId = null): ?DailyMenuStock
    {
        $find = fn () => DailyMenuStock::where(['branch_id' => $branchId, 'menu_id' => $menu->id])
            ->whereDate('stock_date', $date)->lockForUpdate()->first();

        $row = $find();
        if (! $row && $menu->daily_quota !== null) {
            try {
                DailyMenuStock::create(['branch_id' => $branchId, 'menu_id' => $menu->id, 'stock_date' => $date, 'quota' => $menu->daily_quota, 'sold' => $this->orderedByMenu($branchId, $date, $exceptOrderId)[$menu->id] ?? 0]);
            } catch (QueryException) {
                // kasir lain membuatnya lebih dulu; ambil barisnya
            }
            $row = $find();
        }

        return $row;
    }
}
