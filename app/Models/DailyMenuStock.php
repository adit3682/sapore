<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyMenuStock extends Model
{
    protected $fillable = ['branch_id', 'menu_id', 'stock_date', 'quota', 'sold'];

    protected $casts = ['stock_date' => 'date', 'quota' => 'integer', 'sold' => 'integer'];

    public function remaining(): int
    {
        return max(0, $this->quota - $this->sold);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }
}
