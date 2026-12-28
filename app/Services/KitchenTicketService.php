<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Menu;
use App\Models\Order;
use App\Models\PackageItem;
use App\Support\Access;
use App\Support\EscPos;

/** Membagi item order per stasiun dapur dan merender struk dapur (ESC/POS + pratinjau teks). */
class KitchenTicketService
{
    private const TYPE = ['dine_in' => 'Dine In', 'take_away' => 'Take Away'];

    /**
     * Item order -> baris per stasiun. Paket diurai menjadi menu isinya (masing-masing mengikuti stasiun kategorinya).
     *
     * @param  array<int, array{type: string, id: int|string, name: string, qty: int|float, notes?: ?string}>  $lines
     * @return array{food: array<int, array{qty: int, name: string, from: ?string}>, drink: array<int, array{qty: int, name: string, from: ?string}>}
     */
    public function stations(array $lines): array
    {
        $packageIds = collect($lines)->where('type', 'package')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $components = $packageIds
            ? PackageItem::with('menu.category')->whereIn('package_id', $packageIds)->get()->groupBy('package_id')
            : collect();
        $menuIds = collect($lines)->where('type', 'menu')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $menus = $menuIds ? Menu::with('category')->whereIn('id', $menuIds)->get()->keyBy('id') : collect();

        $out = ['food' => [], 'drink' => []];
        foreach ($lines as $l) {
            $qty = (int) ceil((float) $l['qty']);
            if (($l['type'] ?? '') === 'package') {
                foreach ($components[(int) $l['id']] ?? [] as $pi) {
                    $m = $pi->menu;
                    $station = $m?->category?->station === 'drink' ? 'drink' : 'food';
                    $out[$station][] = [
                        'qty' => (int) ceil($qty * (float) $pi->qty - 0.0001),
                        'name' => $m?->name ?? 'Menu',
                        'from' => "{$qty}x {$l['name']}",
                        'id' => (int) $pi->menu_id,
                        'note' => $l['notes'] ?? null,
                    ];
                }
            } else {
                $station = ($menus[(int) $l['id']] ?? null)?->category?->station === 'drink' ? 'drink' : 'food';
                $out[$station][] = ['qty' => $qty, 'name' => (string) $l['name'], 'from' => null, 'id' => (int) $l['id'], 'note' => $l['notes'] ?? null];
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array{qty: int, name: string, from: ?string}>  $lines
     * @return array{0: string, 1: string} [byte ESC/POS, pratinjau teks]
     */
    public function render(Order $order, string $title, array $lines, ?string $label, int $width, int $copies = 1, bool $showNotes = true, ?string $ticketNote = null): array
    {
        $order->loadMissing('cashier');
        $e = (new EscPos($width))->init();

        for ($c = 0; $c < max(1, $copies); $c++) {
            $e->align('center')->bold(true)->size(2, 2)->line($title)->size(1, 1);
            if ($label) {
                $e->line("*** {$label} ***");
            }
            $e->bold(false)->align('left')->rule();

            $e->bold(true)->line($order->number)->bold(false);
            if ($order->table_label) {
                $t = strtoupper((string) $order->table_label);
                $big = strlen($t) <= intdiv($width, 2);
                $e->bold(true)->size($big ? 2 : 1, 1)->line($t)->size(1, 1)->bold(false);
            }
            $e->lr('Tipe', self::TYPE[$order->order_type] ?? (string) $order->order_type)
                ->lr('Jam', now()->format('H:i'));
            if ($order->cashier?->name) {
                $e->lr(Access::roleOf($order->cashier) === Role::Waiter ? 'Waiters' : 'Kasir', $order->cashier->name);
            }
            if (filled($order->customer_name)) {
                $e->bold(true)->lr('Pemesan', $order->customer_name)->bold(false);
            }
            $e->rule();

            $group = null;
            foreach ($lines as $l) {
                if ($l['from'] !== null && $l['from'] !== $group) {
                    $e->bold(true)->wrap('PAKET '.$l['from'])->bold(false);
                }
                $group = $l['from'];
                $e->bold(true)->size(1, 2)->wrap($l['qty'].'x '.$l['name'], $l['from'] !== null ? '  ' : '')->size(1, 1)->bold(false);
                if ($showNotes && filled($l['note'] ?? null)) {
                    $e->bold(true)->wrap('   >> '.$l['note'])->bold(false);
                }
            }

            if (filled($ticketNote)) {
                $e->rule()->bold(true)->wrap('Alasan: '.$ticketNote)->bold(false);
            }
            if ($showNotes && filled($order->notes)) {
                $e->rule()->bold(true)->wrap('Catatan: '.$order->notes)->bold(false);
            }
            $e->rule()->feed(3)->cut();
        }

        return [$e->bytes(), $e->plain()];
    }
}
