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

    public function isOccupied(): bool
    {
        return $this->openOrder !== null;
    }
}
