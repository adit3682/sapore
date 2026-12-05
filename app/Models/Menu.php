<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Menu extends Model
{
    protected $fillable = ['image_path', 'daily_quota', 'code', 'name', 'category_id', 'recipe_id', 'selling_price', 'is_active'];

    protected $casts = [
        'daily_quota' => 'integer',
        'selling_price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** URL foto menu (null bila belum ada). Butuh `php artisan storage:link`. */
    public function imageUrl(): ?string
    {
        return $this->image_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->image_path) : null;
    }
}
