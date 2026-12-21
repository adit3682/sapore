<?php

namespace App\Services;

use App\Exceptions\ConversionException;
use App\Models\Ingredient;
use App\Models\RecipeItem;
use App\Models\Unit;
use App\Models\UnitConversion;

/**
 * Konversi satuan berbasis graf. Memakai bcmath (presisi tetap, bukan float).
 *
 * - Konversi umum (ingredient_id NULL) berlaku untuk semua bahan, mis. kg <-> g.
 * - Konversi khusus bahan (ingredient_id terisi) menimpa konversi umum untuk pasangan yang sama,
 *   mis. 1 butir telur = 0.06 kg.
 * - Arah balik dihitung otomatis (1/multiplier), dan rantai konversi ditelusuri (BFS).
 */
class UnitConverter
{
    public const SCALE = 6;
    private const INTERNAL_SCALE = 12;

    /** @var array<int, array<int, array<int, string>>> */
    private array $graphs = [];

    public function clearCache(): void
    {
        $this->graphs = [];
    }

    /**
     * Cek nama resep yang sebelumnya bisa dikonversi tetapi menjadi gagal bila konversi $original
     * dihapus ($replacement = null) atau diubah ke $replacement.
     *
     * @param  array{from_unit_id: int|string, to_unit_id: int|string, multiplier?: int|float|string, ingredient_id?: int|string|null}|null  $replacement
     * @return string[]
     */
    public function recipesBrokenByChange(UnitConversion $original, ?array $replacement = null): array
    {
        $oldIng = $original->ingredient_id !== null ? (int) $original->ingredient_id : null;

        if ($replacement !== null) {
            $newFrom = (int) $replacement['from_unit_id'];
            $newTo = (int) $replacement['to_unit_id'];
            $newIng = isset($replacement['ingredient_id']) && $replacement['ingredient_id'] !== '' ? (int) $replacement['ingredient_id'] : null;

            if ($newFrom === (int) $original->from_unit_id && $newTo === (int) $original->to_unit_id && $newIng === $oldIng) {
                return []; // hanya pengali yang berubah; konektivitas satuan tetap sama
            }
        }

        $allRows = UnitConversion::query()->get();
        $newRows = $allRows->reject(fn (UnitConversion $r) => (int) $r->id === (int) $original->id)->values();
        if ($replacement !== null) {
            $newRows->push((object) [
                'id' => (int) $original->id,
                'from_unit_id' => (int) $replacement['from_unit_id'],
                'to_unit_id' => (int) $replacement['to_unit_id'],
                'multiplier' => $replacement['multiplier'] ?? $original->multiplier,
                'ingredient_id' => isset($replacement['ingredient_id']) && $replacement['ingredient_id'] !== '' ? (int) $replacement['ingredient_id'] : null,
            ]);
        }

        $beforeGraphs = [];
        $afterGraphs = [];
        $before = function (?int $ingId) use (&$beforeGraphs, $allRows): array {
            $key = $ingId ?? 0;

            return $beforeGraphs[$key] ??= $this->buildGraph($allRows, $ingId);
        };
        $after = function (?int $ingId) use (&$afterGraphs, $newRows): array {
            $key = $ingId ?? 0;

            return $afterGraphs[$key] ??= $this->buildGraph($newRows, $ingId);
        };

        $broken = [];
        $items = RecipeItem::with(['recipe:id,name', 'ingredient:id,base_unit_id', 'subRecipe:id,yield_unit_id'])->get();

        foreach ($items as $item) {
            $from = (int) $item->unit_id;
            if ($item->ingredient_id && $item->ingredient) {
                $to = (int) $item->ingredient->base_unit_id;
                $ingId = (int) $item->ingredient_id;
                if ($from === $to || ($oldIng !== null && $oldIng !== $ingId)) {
                    continue;
                }
                $okBefore = $this->canReach($before($ingId), $from, $to);
                $okAfter = $this->canReach($after($ingId), $from, $to);
            } elseif ($item->sub_recipe_id && $item->subRecipe) {
                $to = (int) $item->subRecipe->yield_unit_id;
                if ($from === $to || $oldIng !== null) {
                    continue;
                }
                $okBefore = $this->canReach($before(null), $from, $to);
                $okAfter = $this->canReach($after(null), $from, $to);
            } else {
                continue;
            }

            if ($okBefore && ! $okAfter) {
                $name = $item->recipe?->name ?? "Resep #{$item->recipe_id}";
                $broken[$name] = $name;
            }
        }

        ksort($broken);

        return array_values($broken);
    }

    public function convert(string|int|float $qty, int $fromUnitId, int $toUnitId, ?int $ingredientId = null): string
    {
        $qty = self::normalize($qty);

        if ($fromUnitId === $toUnitId) {
            return bcadd($qty, '0', self::SCALE);
        }

        return bcmul($qty, $this->factor($fromUnitId, $toUnitId, $ingredientId), self::SCALE);
    }

    /** Konversi ke satuan dasar sebuah bahan. */
    public function toBase(string|int|float $qty, int $unitId, Ingredient $ingredient): string
    {
        return $this->convert($qty, $unitId, $ingredient->base_unit_id, $ingredient->id);
    }

    /** Pengali from -> to (string bcmath). */
    public function factor(int $fromUnitId, int $toUnitId, ?int $ingredientId = null): string
    {
        if ($fromUnitId === $toUnitId) {
            return '1';
        }

        $graph = $this->graph($ingredientId);

        $queue = [[$fromUnitId, '1']];
        $visited = [$fromUnitId => true];

        while ($queue) {
            [$current, $acc] = array_shift($queue);

            foreach ($graph[$current] ?? [] as $next => $mult) {
                if (isset($visited[$next])) {
                    continue;
                }
                $value = bcmul($acc, $mult, self::INTERNAL_SCALE);
                if ($next === $toUnitId) {
                    return $value;
                }
                $visited[$next] = true;
                $queue[] = [$next, $value];
            }
        }

        $symbols = Unit::whereIn('id', [$fromUnitId, $toUnitId])->pluck('symbol', 'id');
        $scope = $ingredientId ? ' untuk bahan ini' : '';
        throw new ConversionException(sprintf(
            'Belum ada konversi satuan dari %s ke %s%s. Tambahkan di menu Konversi Satuan.',
            $symbols[$fromUnitId] ?? $fromUnitId,
            $symbols[$toUnitId] ?? $toUnitId,
            $scope
        ));
    }

    /** @return array<int, array<int, string>> adjacency: from => [to => multiplier] */
    private function graph(?int $ingredientId): array
    {
        $key = $ingredientId ?? 0;
        if (isset($this->graphs[$key])) {
            return $this->graphs[$key];
        }

        $rows = UnitConversion::query()
            ->where(function ($q) use ($ingredientId) {
                $q->whereNull('ingredient_id');
                if ($ingredientId) {
                    $q->orWhere('ingredient_id', $ingredientId);
                }
            })
            ->get();

        return $this->graphs[$key] = $this->buildGraph($rows, $ingredientId);
    }

    /** @param iterable<int, object> $rows @return array<int, array<int, string>> */
    private function buildGraph(iterable $rows, ?int $ingredientId = null): array
    {
        $filtered = collect($rows)->filter(fn ($r) => $r->ingredient_id === null || ($ingredientId !== null && (int) $r->ingredient_id === $ingredientId));
        $graph = [];
        // umum dulu, lalu khusus bahan menimpa
        foreach ($filtered->sortBy(fn ($r) => $r->ingredient_id === null ? 0 : 1) as $row) {
            $mult = self::normalize($row->multiplier);
            if (bccomp($mult, '0', self::INTERNAL_SCALE) <= 0) {
                continue;
            }
            $from = (int) $row->from_unit_id;
            $to = (int) $row->to_unit_id;
            $graph[$from][$to] = $mult;
            $graph[$to][$from] = bcdiv('1', $mult, self::INTERNAL_SCALE);
        }

        return $graph;
    }

    /** @param array<int, array<int, string>> $graph */
    private function canReach(array $graph, int $fromUnitId, int $toUnitId): bool
    {
        if ($fromUnitId === $toUnitId) {
            return true;
        }

        $queue = [$fromUnitId];
        $visited = [$fromUnitId => true];

        while ($queue) {
            $current = array_shift($queue);
            foreach ($graph[$current] ?? [] as $next => $_mult) {
                if ($next === $toUnitId) {
                    return true;
                }
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return false;
    }

    public static function normalize(string|int|float $value): string
    {
        if (is_float($value)) {
            if (! is_finite($value)) {
                return '0';
            }

            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') ?: '0';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        $value = trim((string) $value);
        if ($value === '') {
            return '0';
        }
        if (is_numeric($value)) {
            return $value;
        }

        return \App\Support\NumberInput::parseOrNull($value, maxDecimals: 12, allowNegative: true) ?? '0';
    }
}
