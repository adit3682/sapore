<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAccount extends Model
{
    /** Tunai tidak perlu tujuan pembayaran. */
    public const METHODS = ['qris' => 'QRIS', 'transfer' => 'Transfer bank', 'card' => 'Kartu (EDC)'];

    protected $fillable = ['branch_id', 'method', 'label', 'account_number', 'account_name', 'image_path', 'note', 'sort', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'sort' => 'integer'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Yang aktif dan berlaku untuk cabang itu (termasuk yang untuk semua cabang), terurut. */
    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where('is_active', true)
            ->where(function ($w) use ($branchId) {
                $w->whereNull('branch_id');
                if ($branchId) {
                    $w->orWhere('branch_id', $branchId);
                }
            })
            ->orderBy('sort')->orderBy('id');
    }

    /** URL gambar (null bila belum ada), mengikuti host yang dipanggil klien. */
    public function imageUrl(): ?string
    {
        return $this->image_path ? url('/storage/'.ltrim($this->image_path, '/')) : null;
    }
}
