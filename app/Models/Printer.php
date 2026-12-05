<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Printer extends Model
{
    public const ROLES = [
        'cashier' => 'Kasir (struk dan rekap)',
        'kitchen_food' => 'Dapur: makanan',
        'kitchen_drink' => 'Dapur: minuman',
        'kitchen_all' => 'Dapur: gabungan',
    ];

    protected $fillable = ['branch_id', 'name', 'role', 'host', 'port', 'paper', 'is_active'];

    protected $casts = ['port' => 'integer', 'paper' => 'integer', 'is_active' => 'boolean'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
