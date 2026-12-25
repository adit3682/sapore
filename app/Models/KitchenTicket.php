<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tiket pesanan untuk satu stasiun (Dapur = food, Bar = drink) pada satu order. */
class KitchenTicket extends Model
{
    public const STATIONS = ['food' => 'Dapur', 'drink' => 'Bar'];

    public const ACTIVE = ['new', 'preparing', 'ready'];

    /** Sudah mulai dikerjakan: pembatalan setelah ini tercatat sebagai waste, bukan bahan kembali. */
    public const PROCESSED = ['preparing', 'ready', 'done'];

    protected $fillable = ['order_id', 'station', 'status', 'lines', 'changes', 'changed_at', 'started_at', 'ready_at', 'closed_at'];

    protected $casts = [
        'lines' => 'array', 'changes' => 'array',
        'changed_at' => 'datetime', 'started_at' => 'datetime', 'ready_at' => 'datetime', 'closed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }
}
