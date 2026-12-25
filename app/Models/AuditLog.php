<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'details', 'ip'];

    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    public static function record(string $action, array $details = [], ?int $userId = null): self
    {
        return static::create([
            'user_id' => $userId ?? auth()->id(), 'action' => $action, 'details' => $details ?: null,
            'ip' => request()?->ip(),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
