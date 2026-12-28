<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\KitchenTicket */
class KitchenTicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $o = $this->order;

        return [
            'id' => $this->id,
            'station' => $this->station,
            'status' => $this->status,
            'order' => [
                'uuid' => $o->uuid, 'number' => $o->number, 'order_type' => $o->order_type,
                'table_label' => $o->table_label, 'customer_name' => $o->customer_name,
                'taken_by' => $o->cashier?->name, 'branch' => $o->branch?->name,
            ],
            'lines' => $this->lines ?? [],        // [{id, name, note, qty, from}]
            'changes' => $this->changes,           // peringatan perubahan pesanan, null bila tidak ada
            'waiting_minutes' => (int) $this->created_at->diffInMinutes(now()),
            'created_at' => $this->created_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'ready_at' => $this->ready_at?->toIso8601String(),
        ];
    }
}
