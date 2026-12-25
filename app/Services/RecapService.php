<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\DailyMenuStock;
use App\Support\EscPos;
use Illuminate\Support\Facades\DB;

/** Rekap harian satu cabang (penjualan, metode bayar, retur, menu terjual, stok menu harian) untuk layar dan cetak. */
class RecapService
{
    private const METHOD = ['cash' => 'Tunai', 'qris' => 'QRIS', 'card' => 'Kartu', 'transfer' => 'Transfer'];
    private const TYPE = ['dine_in' => 'Dine In', 'take_away' => 'Take Away'];

    /** @return array<string, mixed> */
    public function daily(int $branchId, string $date): array
    {
        $paid = fn () => DB::table('orders')->whereNull('orders.deleted_at')->whereIn('status', ['paid', 'returned'])
            ->where('branch_id', $branchId)->whereDate('paid_at', $date);

        $sum = $paid()->selectRaw('COUNT(*) as c, COALESCE(SUM(subtotal),0) as subtotal, COALESCE(SUM(tax_amount),0) as tax, COALESCE(SUM(service_amount),0) as service, COALESCE(SUM(total),0) as total')->first();
        $byMethod = $paid()->selectRaw('payment_method as k, COUNT(*) as c, COALESCE(SUM(total),0) as total')->groupBy('payment_method')->get();
        $byType = $paid()->selectRaw('order_type as k, COUNT(*) as c, COALESCE(SUM(total),0) as total')->groupBy('order_type')->get();

        $returns = fn () => DB::table('order_returns')->where('branch_id', $branchId)->whereDate('returned_at', $date);
        $ret = $returns()->selectRaw('COUNT(*) as c, COALESCE(SUM(total_refund),0) as total')->first();
        $retByMethod = $returns()->selectRaw('refund_method as k, COALESCE(SUM(total_refund),0) as total')->groupBy('refund_method')->pluck('total', 'k');

        $items = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNull('orders.deleted_at')
            ->whereIn('orders.status', ['paid', 'returned'])->where('orders.branch_id', $branchId)->whereDate('orders.paid_at', $date)
            ->selectRaw('order_items.name as name, SUM(order_items.qty) as qty, SUM(order_items.line_total) as total')
            ->groupBy('order_items.name')->orderByDesc('qty')->orderBy('order_items.name')->limit(15)->get();

        $cashSales = (float) ($byMethod->firstWhere('k', 'cash')->total ?? 0);
        $cashRefunds = (float) ($retByMethod['cash'] ?? 0);
        $gross = (float) $sum->total;

        return [
            'date' => $date,
            'branch' => Branch::find($branchId)?->name,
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
            'voided' => DB::table('orders')->whereNull('orders.deleted_at')->where('branch_id', $branchId)->where('status', 'void')->whereDate('created_at', $date)->count(),
            'open' => DB::table('orders')->whereNull('orders.deleted_at')->where('branch_id', $branchId)->where('status', 'open')->count(),
            'stock' => DailyMenuStock::with('menu')->where('branch_id', $branchId)->whereDate('stock_date', $date)->get()
                ->map(fn ($s) => ['name' => $s->menu?->name ?? '-', 'quota' => $s->quota, 'sold' => $s->sold, 'left' => $s->remaining()])
                ->sortBy('name')->values()->all(),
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
        $e->rule();
        $e->lr('Order dibayar', (string) $r['orders']);
        $e->lr('Subtotal', $m($r['subtotal']));
        $e->lr('Pajak', $m($r['tax']));
        $e->lr('Service', $m($r['service']));
        $e->lr('Penjualan', $m($r['gross']));
        $e->lr('Retur ('.$r['returns_count'].')', '-'.$m($r['returns_total']));
        $e->lr('TOTAL BERSIH', $m($r['net']));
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
                $e->lr($q($x['qty']).'x '.$x['name'], $m($x['total']));
            }
        }
        if ($r['stock']) {
            $e->rule()->line('Stok menu harian (terpesan/kuota)');
            foreach ($r['stock'] as $x) {
                $e->lr($x['name'], "{$x['sold']}/{$x['quota']} sisa {$x['left']}");
            }
        }
        $e->rule();
        $e->lr('Order void', (string) $r['voided']);
        $e->lr('Belum dibayar', (string) $r['open']);
        $e->line('Dicetak '.now()->format('d/m/Y H:i'));

        return rtrim($e->plain(), "\n");
    }
}
