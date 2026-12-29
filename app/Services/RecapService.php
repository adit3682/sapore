<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\DailyMenuStock;
use App\Models\Order;
use App\Support\EscPos;
use Illuminate\Support\Facades\DB;

/** Rekap harian satu cabang maupun gabungan semua cabang (masing-masing tetap ikut jam operasional cabangnya). */
class RecapService
{
    private const METHOD = ['cash' => 'Tunai', 'qris' => 'QRIS', 'card' => 'Kartu', 'transfer' => 'Transfer'];
    private const TYPE = ['dine_in' => 'Dine In', 'take_away' => 'Take Away'];

    /** @return array<string, mixed> */
    public function daily(int $branchId, string $date): array
    {
        $hours = app(OperatingHours::class);
        [$from, $to] = $hours->window($date, $branchId);
        $between = fn ($q, string $col) => $q->where($col, '>=', $from)->where($col, '<', $to);

        $paid = fn () => $between(DB::table('orders')->whereNull('orders.deleted_at')->whereIn('status', ['paid', 'returned'])
            ->where('branch_id', $branchId), 'paid_at');

        $sum = $paid()->selectRaw('COUNT(*) as c, COALESCE(SUM(subtotal),0) as subtotal, COALESCE(SUM(tax_amount),0) as tax, COALESCE(SUM(service_amount),0) as service, COALESCE(SUM(total),0) as total')->first();
        $byMethod = $paid()->selectRaw('payment_method as k, COUNT(*) as c, COALESCE(SUM(total),0) as total')->groupBy('payment_method')->get();
        $byType = $paid()->selectRaw('order_type as k, COUNT(*) as c, COALESCE(SUM(total),0) as total')->groupBy('order_type')->get();

        $returns = fn () => $between(
            DB::table('order_returns')
                ->join('orders', 'orders.id', '=', 'order_returns.order_id')
                ->whereNull('orders.deleted_at')
                ->where('order_returns.branch_id', $branchId),
            'order_returns.returned_at'
        );
        $ret = $returns()->selectRaw('COUNT(*) as c, COALESCE(SUM(order_returns.total_refund),0) as total')->first();
        $retByMethod = $returns()->selectRaw('order_returns.refund_method as k, COALESCE(SUM(order_returns.total_refund),0) as total')->groupBy('order_returns.refund_method')->pluck('total', 'k');

        $items = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNull('orders.deleted_at')
            ->whereIn('orders.status', ['paid', 'returned'])->where('orders.branch_id', $branchId)->where('orders.paid_at', '>=', $from)->where('orders.paid_at', '<', $to)
            ->selectRaw('order_items.name as name, SUM(order_items.qty) as qty, SUM(order_items.line_total) as total')
            ->groupBy('order_items.name')->orderByDesc('qty')->orderBy('order_items.name')->limit(15)->get();

        // nota void tetap tampil di rekap (merah), lengkap dengan siapa dan alasannya
        $voids = Order::with('voidedBy')->where('branch_id', $branchId)->where('status', 'void')
            ->whereRaw('COALESCE(voided_at, created_at) >= ? AND COALESCE(voided_at, created_at) < ?', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->orderByRaw('COALESCE(voided_at, created_at)')->get()
            ->map(fn (Order $o) => [
                'number' => $o->number,
                'time' => ($o->voided_at ?? $o->created_at)->format('H:i'),
                'total' => (float) $o->total,
                'by' => $o->voidedBy?->name,
                'reason' => $o->void_reason,
                'where' => $o->table_label ?: (self::TYPE[$o->order_type] ?? ''),
            ])->all();

        // nota di Sampah (soft-deleted) tetap muncul terpisah untuk audit tanpa mengubah total kas
        $statusMap = ['open' => 'Belum bayar', 'paid' => 'Dibayar', 'returned' => 'Retur', 'void' => 'Void'];
        $deleted = Order::onlyTrashed()->with(['cashier', 'deleter'])
            ->where('branch_id', $branchId)
            ->where(function ($q) use ($from, $to) {
                $f = $from->toDateTimeString();
                $t = $to->toDateTimeString();
                $q->whereRaw('COALESCE(paid_at, voided_at, created_at) >= ? AND COALESCE(paid_at, voided_at, created_at) < ?', [$f, $t])
                    ->orWhereRaw('deleted_at >= ? AND deleted_at < ?', [$f, $t]);
            })
            ->orderByRaw('COALESCE(deleted_at, created_at)')->get()
            ->map(function (Order $o) use ($statusMap) {
                $st = $o->status instanceof \BackedEnum ? $o->status->value : (string) $o->status;

                return [
                    'number' => $o->number,
                    'time' => ($o->deleted_at ?? $o->created_at)->format('d/m H:i'),
                    'total' => (float) $o->total,
                    'status' => $statusMap[$st] ?? $st,
                    'where' => $o->table_label ?: (self::TYPE[$o->order_type] ?? ''),
                    'cashier' => $o->cashier?->name,
                    'by' => $o->deleter?->name,
                    'reason' => $o->delete_reason,
                    'void_reason' => $o->void_reason,
                ];
            })->all();

        $cashSales = (float) ($byMethod->firstWhere('k', 'cash')->total ?? 0);
        $cashRefunds = (float) ($retByMethod['cash'] ?? 0);
        $gross = (float) $sum->total;
        $history = $hours->history($branchId);

        return [
            'date' => $date,
            'branch_id' => $branchId,
            'branch' => Branch::find($branchId)?->name,
            'is_all' => false,
            'branches' => [],
            'orders' => (int) $sum->c,
            'subtotal' => (float) $sum->subtotal,
            'tax' => (float) $sum->tax,
            'service' => (float) $sum->service,
            'gross' => $gross,
            'returns_count' => (int) $ret->c,
            'returns_total' => (float) $ret->total,
            'net' => $gross - (float) $ret->total,
            'by_method' => $byMethod->map(fn ($r) => ['label' => self::METHOD[$r->k] ?? (string) $r->k, 'count' => (int) $r->c, 'total' => (float) $r->total])->values()->all(),
            'by_type' => $byType->map(fn ($r) => ['label' => self::TYPE[$r->k] ?? (string) $r->k, 'count' => (int) $r->c, 'total' => (float) $r->total])->values()->all(),
            'cash_expected' => $cashSales - $cashRefunds, // tunai yang seharusnya ada di laci dari penjualan hari itu
            'items' => $items->map(fn ($r) => ['name' => $r->name, 'qty' => (float) $r->qty, 'total' => (float) $r->total])->all(),
            'voided' => count($voids),
            'voids' => $voids,
            'deleted_count' => count($deleted),
            'deleted' => $deleted,
            'window' => $hours->isDefault($branchId) ? null : $from->format('d/m H:i').' - '.$to->format('d/m H:i'),
            'window_full' => $from->format('d/m H:i').' - '.$to->format('d/m H:i'),
            'last_change' => $history[0] ?? null,
            'open' => DB::table('orders')->whereNull('orders.deleted_at')->where('branch_id', $branchId)->where('status', 'open')->count(),
            'stock' => DailyMenuStock::with(['menu' => fn ($q) => $q->withTrashed()])
                ->where('branch_id', $branchId)->whereDate('stock_date', $date)->get()
                ->map(fn ($s) => [
                    'name' => $s->menu ? $s->menu->name.($s->menu->trashed() ? ' (dihapus)' : '') : '(menu terhapus)',
                    'quota' => $s->quota, 'sold' => $s->sold, 'left' => $s->remaining(),
                ])
                ->sortBy('name')->values()->all(),
        ];
    }

    /**
     * Gabungan beberapa cabang; tiap cabang dihitung memakai jam operasionalnya sendiri lalu dijumlahkan.
     *
     * @param  array<int, int|string>  $branchIds
     * @return array<string, mixed>
     */
    public function allBranches(string $date, array $branchIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $branchIds), fn (int $id) => $id > 0)));
        $subtotal = $tax = $service = $gross = $returnsTotal = $cashExpected = 0.0;
        $orders = $returnsCount = $voided = $deletedCount = $open = 0;
        $byMethod = $byType = $items = $stock = $voids = $deleted = $branches = [];

        foreach ($ids as $bid) {
            $r = $this->daily($bid, $date);
            $orders += $r['orders'];
            $subtotal += $r['subtotal'];
            $tax += $r['tax'];
            $service += $r['service'];
            $gross += $r['gross'];
            $returnsCount += $r['returns_count'];
            $returnsTotal += $r['returns_total'];
            $cashExpected += $r['cash_expected'];
            $voided += $r['voided'];
            $deletedCount += $r['deleted_count'] ?? 0;
            $open += $r['open'];

            foreach ($r['by_method'] as $x) {
                $label = $x['label'];
                $byMethod[$label] ??= ['label' => $label, 'count' => 0, 'total' => 0.0];
                $byMethod[$label]['count'] += $x['count'];
                $byMethod[$label]['total'] += $x['total'];
            }
            foreach ($r['by_type'] as $x) {
                $label = $x['label'];
                $byType[$label] ??= ['label' => $label, 'count' => 0, 'total' => 0.0];
                $byType[$label]['count'] += $x['count'];
                $byType[$label]['total'] += $x['total'];
            }
            foreach ($r['items'] as $x) {
                $name = $x['name'];
                $items[$name] ??= ['name' => $name, 'qty' => 0.0, 'total' => 0.0];
                $items[$name]['qty'] += $x['qty'];
                $items[$name]['total'] += $x['total'];
            }
            foreach ($r['stock'] as $x) {
                $stock[] = [
                    'name' => ($r['branch'] ? $r['branch'].' · ' : '').$x['name'],
                    'quota' => $x['quota'],
                    'sold' => $x['sold'],
                    'left' => $x['left'],
                ];
            }
            foreach ($r['voids'] as $v) {
                $v['branch'] = $r['branch'];
                $voids[] = $v;
            }
            foreach ($r['deleted'] ?? [] as $d) {
                $d['branch'] = $r['branch'];
                $deleted[] = $d;
            }

            $branches[] = [
                'id' => $bid,
                'name' => $r['branch'] ?? "Cabang #{$bid}",
                'window' => $r['window'] ?? $r['window_full'],
                'orders' => $r['orders'],
                'gross' => $r['gross'],
                'returns_total' => $r['returns_total'],
                'net' => $r['net'],
                'voided' => $r['voided'],
                'open' => $r['open'],
                'last_change' => $r['last_change'],
            ];
        }

        usort($items, fn ($a, $b) => $b['qty'] <=> $a['qty'] ?: strcmp($a['name'], $b['name']));
        usort($voids, fn ($a, $b) => strcmp($a['time'].$a['number'], $b['time'].$b['number']));
        usort($deleted, fn ($a, $b) => strcmp($a['time'].$a['number'], $b['time'].$b['number']));

        return [
            'date' => $date,
            'branch_id' => null,
            'branch' => 'Semua cabang ('.count($ids).')',
            'is_all' => true,
            'branches' => $branches,
            'orders' => $orders,
            'subtotal' => $subtotal,
            'tax' => $tax,
            'service' => $service,
            'gross' => $gross,
            'returns_count' => $returnsCount,
            'returns_total' => $returnsTotal,
            'net' => $gross - $returnsTotal,
            'by_method' => array_values($byMethod),
            'by_type' => array_values($byType),
            'cash_expected' => $cashExpected,
            'items' => array_slice($items, 0, 15),
            'voided' => $voided,
            'voids' => $voids,
            'deleted_count' => $deletedCount,
            'deleted' => $deleted,
            'window' => null,
            'last_change' => null,
            'open' => $open,
            'stock' => $stock,
        ];
    }

    /** @param array<string, mixed> $r */
    public function text(array $r, int $width = 48): string
    {
        $e = new EscPos($width);
        $m = fn ($v) => number_format((float) $v, 0, ',', '.');
        $q = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
        $center = fn (string $t) => $e->line(rtrim(str_pad(EscPos::ascii($t), $width, ' ', STR_PAD_BOTH)));

        $center('REKAP HARIAN');
        if ($r['branch']) {
            $center((string) $r['branch']);
        }
        $center(\Illuminate\Support\Carbon::parse($r['date'])->format('d/m/Y'));
        if (! empty($r['window'])) {
            $center('Hari operasional '.$r['window']);
        }
        $e->rule();
        $e->lr('Order dibayar', (string) $r['orders']);
        $e->lr('Subtotal', $m($r['subtotal']));
        $e->lr('Pajak', $m($r['tax']));
        $e->lr('Service', $m($r['service']));
        $e->lr('Penjualan', $m($r['gross']));
        $e->lr('Retur ('.$r['returns_count'].')', '-'.$m($r['returns_total']));
        $e->line(str_repeat('=', $width));
        $e->lr('TOTAL BERSIH', $m($r['net']));
        $e->line(str_repeat('=', $width));

        if (! empty($r['is_all']) && ! empty($r['branches'])) {
            $e->rule()->line('Ringkasan per cabang');
            foreach ($r['branches'] as $b) {
                $e->wrap($b['name'].' ('.$b['window'].')');
                $e->lr("  {$b['orders']} order, {$b['voided']} void", $m($b['net']));
            }
        }

        $e->rule();
        $e->line('Metode bayar');
        foreach ($r['by_method'] as $x) {
            $e->lr("  {$x['label']} ({$x['count']})", $m($x['total']));
        }
        $e->lr('Tunai di laci', $m($r['cash_expected']));
        $e->line('Tipe pesanan');
        foreach ($r['by_type'] as $x) {
            $e->lr("  {$x['label']} ({$x['count']})", $m($x['total']));
        }

        if ($r['items']) {
            $e->rule()->line('Menu terjual (15 teratas)');
            foreach ($r['items'] as $x) {
                $label = $q($x['qty']).'x '.$x['name'];
                $val = $m($x['total']);
                if (strlen(EscPos::ascii($label)) + 1 + strlen(EscPos::ascii($val)) > $width) {
                    $e->wrap($label)->lr('', $val);
                } else {
                    $e->lr($label, $val);
                }
            }
        }
        if ($r['stock']) {
            $e->rule()->line('Stok menu harian (terpesan/kuota)');
            foreach ($r['stock'] as $x) {
                $label = (string) $x['name'];
                $val = "{$x['sold']}/{$x['quota']} sisa {$x['left']}";
                if (strlen(EscPos::ascii($label)) + 1 + strlen(EscPos::ascii($val)) > $width) {
                    $e->wrap($label)->lr('', $val);
                } else {
                    $e->lr($label, $val);
                }
            }
        }
        $e->rule();
        $e->lr('Order void', (string) $r['voided']);
        foreach ($r['voids'] as $v) {
            $title = 'VOID '.(! empty($v['branch']) ? $v['branch'].' ' : '').$v['number'];
            $e->bold(true)->lr($title, $m($v['total']))->bold(false);
            $e->wrap($v['time'].($v['by'] ? ' oleh '.$v['by'] : '').($v['reason'] ? ' - '.$v['reason'] : ''), '  ');
        }
        if (! empty($r['deleted_count'])) {
            $e->lr('Nota dihapus (Sampah)', (string) $r['deleted_count']);
            foreach ($r['deleted'] as $d) {
                $title = 'HAPUS '.(! empty($d['branch']) ? $d['branch'].' ' : '').$d['number'];
                $e->bold(true)->lr($title, $m($d['total']))->bold(false);
                $meta = 'Hapus '.$d['time'].' | '.$d['status'].($d['where'] ? ' | '.$d['where'] : '');
                if (! empty($d['by'])) {
                    $meta .= ' | oleh '.$d['by'];
                }
                if (! empty($d['reason'])) {
                    $meta .= ' - '.$d['reason'];
                }
                $e->wrap($meta, '  ');
            }
        }
        $e->lr('Belum dibayar', (string) $r['open']);
        $e->line('Dicetak '.now()->format('d/m/Y H:i'));

        return rtrim($e->plain(), "\n");
    }
}
