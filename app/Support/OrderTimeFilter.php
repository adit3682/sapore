<?php

namespace App\Support;

use App\Models\Branch;
use App\Services\OperatingHours;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Filter waktu rinci: hari operasional per cabang, hari dalam pekan, dan rentang jam (boleh melewati tengah malam). */
class OrderTimeFilter
{
    public const WEEKDAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    public static function apply(Builder $query, array $data, string $column = 'created_at'): Builder
    {
        $from = self::hm($data['from'] ?? null);
        $until = self::hm($data['until'] ?? null);

        if (filled($data['day'] ?? null)) {
            if ($from !== null && $until !== null) {
                $day = Carbon::parse($data['day'])->startOfDay();
                $start = $day->copy()->setTimeFromTimeString($from);
                $end = $day->copy()->setTimeFromTimeString($until);
                if ($end->lessThanOrEqualTo($start)) {
                    $end->addDay(); // melewati tengah malam
                }

                return $query->where($column, '>=', $start)->where($column, '<', $end);
            }

            $hours = app(OperatingHours::class);
            $scope = Access::branchScope(auth()->user());
            if ($scope !== null && $scope > 0) {
                [$start, $end] = $hours->window($data['day'], $scope);

                return $query->where($column, '>=', $start)->where($column, '<', $end);
            }

            $branches = Branch::query()->pluck('id');
            if ($branches->isEmpty()) {
                [$start, $end] = $hours->window($data['day']);

                return $query->where($column, '>=', $start)->where($column, '<', $end);
            }

            $branchCol = $query->qualifyColumn('branch_id');
            $timeCol = $query->qualifyColumn($column);

            return $query->where(function (Builder $outer) use ($branches, $hours, $data, $branchCol, $timeCol) {
                foreach ($branches as $bid) {
                    [$start, $end] = $hours->window($data['day'], (int) $bid);
                    $outer->orWhere(fn (Builder $q) => $q->where($branchCol, $bid)->where($timeCol, '>=', $start)->where($timeCol, '<', $end));
                }
            });
        }

        if (filled($data['weekday'] ?? null)) {
            $iso = (int) $data['weekday'];
            DB::connection()->getDriverName() === 'sqlite'
                ? $query->whereRaw("CAST(strftime('%w', {$column}) AS INTEGER) = ?", [$iso === 7 ? 0 : $iso])
                : $query->whereRaw("WEEKDAY({$column}) + 1 = ?", [$iso]);
        }

        if ($from !== null && $until !== null) {
            $from <= $until
                ? $query->whereTime($column, '>=', $from)->whereTime($column, '<=', $until.':59')
                : $query->where(fn ($q) => $q->whereTime($column, '>=', $from)->orWhereTime($column, '<=', $until.':59'));
        } elseif ($from !== null) {
            $query->whereTime($column, '>=', $from);
        } elseif ($until !== null) {
            $query->whereTime($column, '<=', $until.':59');
        }

        return $query;
    }

    public static function indicators(array $data): array
    {
        $out = [];
        if (filled($data['day'] ?? null)) {
            $out[] = 'Hari operasional '.Carbon::parse($data['day'])->format('d M Y');
        }
        if (filled($data['weekday'] ?? null)) {
            $out[] = 'Hari '.self::WEEKDAYS[(int) $data['weekday']];
        }
        if (self::hm($data['from'] ?? null) || self::hm($data['until'] ?? null)) {
            $out[] = 'Jam '.(self::hm($data['from'] ?? null) ?? '00:00').'–'.(self::hm($data['until'] ?? null) ?? '23:59');
        }

        return $out;
    }

    private static function hm(mixed $v): ?string
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d/', (string) $v) ? substr((string) $v, 0, 5) : null;
    }
}
