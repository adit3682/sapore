<?php

namespace App\Models;

use App\Exceptions\ConversionException;
use App\Services\RecipeCostService;
use App\Services\UnitConverter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnitConversion extends Model
{
    protected $fillable = ['from_unit_id', 'to_unit_id', 'multiplier', 'ingredient_id'];

    protected $casts = ['multiplier' => 'decimal:6'];

    protected static function booted(): void
    {
        static::updating(function (self $conversion) {
            if (! $conversion->isDirty(['from_unit_id', 'to_unit_id', 'ingredient_id'])) {
                return;
            }
            $old = new self();
            $old->forceFill($conversion->getOriginal());
            $broken = app(UnitConverter::class)->recipesBrokenByChange($old, [
                'from_unit_id' => $conversion->from_unit_id,
                'to_unit_id' => $conversion->to_unit_id,
                'multiplier' => $conversion->multiplier,
                'ingredient_id' => $conversion->ingredient_id,
            ]);
            if ($broken) {
                throw new ConversionException(self::blockedMessage($broken, 'diubah'));
            }
        });

        static::deleting(function (self $conversion) {
            $broken = app(UnitConverter::class)->recipesBrokenByChange($conversion);
            if ($broken) {
                throw new ConversionException(self::blockedMessage($broken, 'dihapus'));
            }
        });

        static::created(function (self $conversion) {
            self::recalculateAffected($conversion->ingredient_id !== null ? (int) $conversion->ingredient_id : null);
        });

        static::updated(function (self $conversion) {
            $orig = $conversion->getOriginal('ingredient_id');
            $curr = $conversion->ingredient_id;
            self::recalculateAffected(
                $orig !== null ? (int) $orig : null,
                $curr !== null ? (int) $curr : null,
                true,
            );
        });

        static::deleted(function (self $conversion) {
            self::recalculateAffected($conversion->ingredient_id !== null ? (int) $conversion->ingredient_id : null);
        });
    }

    /** @param string[] $recipes */
    public static function blockedMessage(array $recipes, string $action = 'dihapus'): string
    {
        $shown = array_slice($recipes, 0, 3);
        $more = count($recipes) > 3 ? ' (dan '.(count($recipes) - 3).' lainnya)' : '';

        return "Konversi satuan tidak bisa {$action} karena masih dipakai resep: ".implode(', ', $shown).$more.'. Ubah satuan pada resep terkait terlebih dahulu.';
    }

    private static function recalculateAffected(?int $firstIngredientId, ?int $secondIngredientId = null, bool $hasSecond = false): void
    {
        app(UnitConverter::class)->clearCache();
        $costs = app(RecipeCostService::class);

        if ($firstIngredientId === null || ($hasSecond && $secondIngredientId === null)) {
            $costs->recalculateAll();

            return;
        }

        $costs->recalculateForIngredient($firstIngredientId);
        if ($hasSecond && $secondIngredientId !== $firstIngredientId) {
            $costs->recalculateForIngredient($secondIngredientId);
        }
    }

    public function fromUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'from_unit_id');
    }

    public function toUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'to_unit_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}