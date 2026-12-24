<?php

namespace App\Services;

use App\Models\KitchenTicket;
use App\Models\Order;

/**
 * Tiket per stasiun (Dapur = food, Bar = drink). Isi tiket mengikuti isi order; setiap perubahan setelah tiket dibuat
 * dicatat di `changes` supaya stasiun melihat peringatannya. sync() mengembalikan menu yang DIBATALKAN setelah mulai
 * dikerjakan: bahannya tidak kembali ke stok, melainkan dicatat sebagai waste oleh OrderService.
 */
class StationTicketService
{
    public function __construct(private readonly KitchenTicketService $split)
    {
    }

    /**
     * @return array<int, array{type: string, id: int, qty: int}> menu yang sudah dikerjakan lalu dihapus/dikurangi
     */
    public function sync(Order $order, bool $cancelAll = false): array
    {
        $order->load('items');
        $lines = $cancelAll ? [] : $order->items->map(fn ($i) => [
            'type' => $i->item_type, 'id' => $i->item_id, 'name' => $i->name, 'qty' => $i->qty, 'notes' => $i->notes,
        ])->all();
        $split = $this->split->stations($lines);

        $waste = [];
        foreach (array_keys(KitchenTicket::STATIONS) as $station) {
            $new = $this->aggregate($split[$station] ?? []);
            $ticket = KitchenTicket::where('order_id', $order->id)->where('station', $station)->first();

            if (! $new) {
                if ($ticket && $ticket->status !== 'cancelled') {
                    if (in_array($ticket->status, KitchenTicket::PROCESSED, true)) {
                        $waste = array_merge($waste, $this->asMenuLines($ticket->lines ?? []));
                    }
                    $ticket->update(['status' => 'cancelled', 'changes' => ['Pesanan dibatalkan'], 'changed_at' => now(), 'closed_at' => null]);
                }

                continue;
            }

            if (! $ticket) {
                KitchenTicket::create(['order_id' => $order->id, 'station' => $station, 'status' => 'new', 'lines' => $new]);

                continue;
            }

            $old = $ticket->status === 'cancelled' ? [] : ($ticket->lines ?? []);
            [$changes, $added, $removed] = $this->diff($old, $new);
            if (! $changes) {
                continue;
            }
            if ($removed && in_array($ticket->status, KitchenTicket::PROCESSED, true)) {
                $waste = array_merge($waste, $this->asMenuLines($removed));
            }

            $reset = $added || $ticket->status === 'cancelled';
            $ticket->update([
                'lines' => $new, 'changes' => $changes, 'changed_at' => now(),
                'status' => $reset ? 'new' : $ticket->status,
                'started_at' => $reset ? null : $ticket->started_at,
                'ready_at' => $reset ? null : $ticket->ready_at,
                'closed_at' => null,
            ]);
        }

        return $waste;
    }

    /** @return array<int, array{id: int, name: string, note: ?string, qty: int, from: ?string}> */
    private function aggregate(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $note = filled($l['note'] ?? null) ? (string) $l['note'] : null;
            $key = $l['id'].'|'.$note;
            if (isset($out[$key])) {
                $out[$key]['qty'] += (int) $l['qty'];

                continue;
            }
            $out[$key] = ['id' => (int) $l['id'], 'name' => (string) $l['name'], 'note' => $note, 'qty' => (int) $l['qty'], 'from' => $l['from'] ?? null];
        }

        return array_values($out);
    }

    /**
     * @return array{0: array<int, string>, 1: bool, 2: array<int, array{id: int, qty: int, name: string, note: ?string}>}
     */
    private function diff(array $old, array $new): array
    {
        $key = fn (array $l) => $l['id'].'|'.($l['note'] ?? '');
        $oldMap = collect($old)->keyBy($key);
        $newMap = collect($new)->keyBy($key);

        $changes = [];
        $removed = [];
        $added = false;
        foreach ($newMap as $k => $l) {
            $delta = $l['qty'] - (int) ($oldMap[$k]['qty'] ?? 0);
            if ($delta > 0) {
                $added = true;
                $changes[] = "+{$delta} ".$this->label($l);
            } elseif ($delta < 0) {
                $changes[] = $delta.' '.$this->label($l);
                $removed[] = ['id' => $l['id'], 'qty' => -$delta, 'name' => $l['name'], 'note' => $l['note'] ?? null];
            }
        }
        foreach ($oldMap as $k => $l) {
            if (! isset($newMap[$k])) {
                $changes[] = '-'.$l['qty'].' '.$this->label($l);
                $removed[] = ['id' => $l['id'], 'qty' => (int) $l['qty'], 'name' => $l['name'], 'note' => $l['note'] ?? null];
            }
        }

        return [$changes, $added, $removed];
    }

    private function label(array $l): string
    {
        return $l['name'].(filled($l['note'] ?? null) ? " ({$l['note']})" : '');
    }

    /** @return array<int, array{type: string, id: int, qty: int}> */
    private function asMenuLines(array $lines): array
    {
        return array_map(fn ($l) => ['type' => 'menu', 'id' => (int) $l['id'], 'qty' => (int) $l['qty']], $lines);
    }
}
