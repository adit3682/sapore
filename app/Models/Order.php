<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Order extends Model
{
    use SoftDeletes;

    protected $fillable = ['dining_table_id', 'table_released_at', 
        'uuid', 'number', 'branch_id', 'cashier_id', 'order_type', 'table_label', 'status',
        'subtotal', 'tax_rate', 'tax_amount', 'service_rate', 'service_amount', 'total',
        'payment_method', 'amount_paid', 'change_amount', 'refunded_total', 'paid_at', 'notes', 'customer_name', 'paid_by',
        'void_mode', 'void_reason', 'voided_by', 'voided_at', 'wasted_portions',
    ];

    protected $casts = [
        'table_released_at' => 'datetime',
        'status' => OrderStatus::class,
        'subtotal' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'service_rate' => 'decimal:2',
        'service_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'change_amount' => 'decimal:2',
        'refunded_total' => 'decimal:2',
        'paid_at' => 'datetime',
        'voided_at' => 'datetime',
        'wasted_portions' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $m->uuid ??= (string) Str::uuid();
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(KitchenTicket::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class);
    }

    /** none | partial | full: seberapa besar order ini sudah diretur. */
    public function returnState(): string
    {
        $refunded = (float) $this->refunded_total;
        if ($refunded <= 0) {
            return 'none';
        }

        return $refunded + 0.004 >= (float) $this->total ? 'full' : 'partial';
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /**
     * Order yang sedang menahan meja: belum dibayar, atau (mode manual) sudah dibayar tetapi mejanya belum dikosongkan
     * dan belum lewat batas kosong-otomatis. Void tidak pernah menahan meja.
     */
    public function scopeHoldingTable(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $s = app(\App\Services\SettingsService::class);

        return $query->where(function ($w) use ($s) {
            $w->where('status', \App\Enums\OrderStatus::Open->value);
            if ($s->tableRelease() === 'manual') {
                $w->orWhere(function ($p) use ($s) {
                    $p->whereIn('status', [\App\Enums\OrderStatus::Paid->value, \App\Enums\OrderStatus::Returned->value])
                        ->whereNull('table_released_at');
                    if (($minutes = $s->tableReleaseMinutes()) > 0) {
                        $p->where('paid_at', '>', now()->subMinutes($minutes));
                    }
                });
            }
        });
    }

    public function diningTable(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }
}
