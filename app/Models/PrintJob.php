<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrintJob extends Model
{
    protected $fillable = [
        'branch_id', 'printer_id', 'order_id', 'kind', 'role', 'title', 'content', 'payload',
        'status', 'attempts', 'last_error', 'printed_at', 'created_by',
    ];

    protected $casts = ['printed_at' => 'datetime', 'attempts' => 'integer'];

    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
