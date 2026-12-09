<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DiningTable extends Model
{
    protected $fillable = ['branch_id', 'name', 'area', 'capacity', 'is_active'];

    protected $casts = ['capacity' => 'integer', 'is_active' => 'boolean'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** Order yang sedang memakai meja ini (belum dibayar/dibatalkan). Null = meja kosong. */
    public function openOrder(): HasOne
    {
        return $this->hasOne(Order::class)->where('status', OrderStatus::Open->value);
    }

    /** Order yang menahan meja ini; yang belum dibayar didahulukan, lalu yang terbaru. Null = meja kosong. */
    public function heldOrder(): HasOne
    {
        return $this->hasOne(Order::class)->holdingTable()
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->latest('id');
    }

    /** free = kosong, open = ada order belum dibayar, seated = sudah dibayar tetapi masih terisi (belum dikosongkan). */
    public function occupancy(): string
    {
        $o = $this->heldOrder;
        if (! $o) {
            return 'free';
        }

        return $o->status === OrderStatus::Open ? 'open' : 'seated';
    }

    public function isOccupied(): bool
    {
        return $this->openOrder !== null;
    }
}
