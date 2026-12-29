<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Jam operasional per cabang dan per hari.
 * Hari operasional dimulai saat BUKA dan berakhir saat buka berikutnya, sehingga order yang masuk lewat
 * tengah malam tetap masuk hari yang sama. Bawaan 00:00 = hari kalender biasa.
 */
class OperatingHours
{
    public const DAYS = ['mon' => 'Senin', 'tue' => 'Selasa', 'wed' => 'Rabu', 'thu' => 'Kamis', 'fri' => 'Jumat', 'sat' => 'Sabtu', 'sun' => 'Minggu'];

    public function __construct(private readonly SettingsService $settings)
    {
    }

    private function key(?int $branchId = null): string
    {
        return $branchId ? "branch.{$branchId}.operating_hours" : 'operating_hours';
    }

    private function logKey(int $branchId): string
    {
        return "branch.{$branchId}.operating_hours_log";
    }

    /** @return array<string, array{open: string, close: string}> */
    public function all(?int $branchId = null): array
    {
        $raw = $branchId ? $this->settings->get($this->key($branchId)) : null;
        if ($raw === null) {
            $raw = $this->settings->get('operating_hours');
        }

        $saved = json_decode((string) $raw, true) ?: [];
        $out = [];
        foreach (array_keys(self::DAYS) as $key) {
            $out[$key] = [
                'open' => $this->time($saved[$key]['open'] ?? '00:00'),
                'close' => $this->time($saved[$key]['close'] ?? '00:00'),
            ];
        }

        return $out;
    }

    public function hasBranchOverride(int $branchId): bool
    {
        return $this->settings->get($this->key($branchId)) !== null;
    }

    public function save(array $hours, ?int $branchId = null, ?User $by = null): void
    {
        $clean = [];
        foreach (array_keys(self::DAYS) as $key) {
            $clean[$key] = [
                'open' => $this->time($hours[$key]['open'] ?? '00:00'),
                'close' => $this->time($hours[$key]['close'] ?? '00:00'),
            ];
        }

        $before = $branchId ? $this->all($branchId) : null;
        $this->settings->set($this->key($branchId), json_encode($clean));

        if ($branchId && $by && $before !== $clean) {
            $changes = [];
            foreach (self::DAYS as $k => $label) {
                if ($before[$k]['open'] !== $clean[$k]['open'] || $before[$k]['close'] !== $clean[$k]['close']) {
                    $changes[] = "{$label} {$before[$k]['open']}-{$before[$k]['close']} -> {$clean[$k]['open']}-{$clean[$k]['close']}";
                }
            }
            if ($changes) {
                $log = $this->history($branchId);
                array_unshift($log, [
                    'at' => now()->format('d/m/Y H:i'),
                    'by' => $by->name,
                    'changes' => implode(', ', $changes),
                ]);
                $this->settings->set($this->logKey($branchId), json_encode(array_slice($log, 0, 10)));
            }
        }

        Cache::forget(SettingsService::CACHE_KEY);
    }

    /** @return array<int, array{at: string, by: string, changes: string}> */
    public function history(int $branchId): array
    {
        return json_decode((string) $this->settings->get($this->logKey($branchId)), true) ?: [];
    }

    public function isDefault(?int $branchId = null): bool
    {
        return collect($this->all($branchId))->every(fn ($h) => $h['open'] === '00:00');
    }

    /** @return array{0: Carbon, 1: Carbon} awal (termasuk) dan akhir (tidak termasuk) hari operasional pada tanggal itu */
    public function window(string|Carbon $date, ?int $branchId = null): array
    {
        $day = Carbon::parse($date)->startOfDay();
        $hours = $this->all($branchId);
        $keys = array_keys(self::DAYS);

        $start = $day->copy()->setTimeFromTimeString($hours[$keys[$day->dayOfWeekIso - 1]]['open']);
        $next = $day->copy()->addDay();
        $end = $next->copy()->setTimeFromTimeString($hours[$keys[$next->dayOfWeekIso - 1]]['open']);

        return [$start, $end];
    }

    /** Tanggal hari operasional (Y-m-d) untuk sebuah waktu pada cabang tertentu. */
    public function operatingDay(string|Carbon $timestamp, ?int $branchId = null): string
    {
        $ts = Carbon::parse($timestamp);
        $day = $ts->copy()->startOfDay();
        $hours = $this->all($branchId);
        $keys = array_keys(self::DAYS);
        $open = $day->copy()->setTimeFromTimeString($hours[$keys[$day->dayOfWeekIso - 1]]['open']);

        return $ts->lessThan($open) ? $day->subDay()->toDateString() : $day->toDateString();
    }

    private function time(mixed $value): string
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d/', (string) $value) ? substr((string) $value, 0, 5) : '00:00';
    }
}
