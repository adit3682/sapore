<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Menu extends Model
{
    use SoftDeletes;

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

    /** URL foto (null bila belum ada), mengikuti host yang dipanggil klien. Berkas dilayani lewat /storage (symlink atau rute cadangan). */
    public function imageUrl(): ?string
    {
        return $this->image_path ? url('/storage/'.ltrim($this->image_path, '/')) : null;
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }
}
