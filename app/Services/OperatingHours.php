<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Jam operasional per hari. Hari operasional dimulai saat BUKA dan berakhir saat buka berikutnya, sehingga order yang
 * masuk lewat tengah malam (mis. tutup pukul 02.00) tetap masuk hari yang sama dan tidak ada order yang "hilang".
 * Bawaan 00:00 = hari kalender biasa.
 */
class OperatingHours
{
    public const DAYS = ['mon' => 'Senin', 'tue' => 'Selasa', 'wed' => 'Rabu', 'thu' => 'Kamis', 'fri' => 'Jumat', 'sat' => 'Sabtu', 'sun' => 'Minggu'];

    public function __construct(private readonly SettingsService $settings)
    {
    }

    /** @return array<string, array{open: string, close: string}> */
    public function all(): array
    {
        $saved = json_decode((string) $this->settings->get('operating_hours'), true) ?: [];
        $out = [];
        foreach (array_keys(self::DAYS) as $key) {
            $out[$key] = [
                'open' => $this->time($saved[$key]['open'] ?? '00:00'),
                'close' => $this->time($saved[$key]['close'] ?? '00:00'),
            ];
        }

        return $out;
    }

    public function save(array $hours): void
    {
        $clean = [];
        foreach (array_keys(self::DAYS) as $key) {
            $clean[$key] = ['open' => $this->time($hours[$key]['open'] ?? '00:00'), 'close' => $this->time($hours[$key]['close'] ?? '00:00')];
        }
        $this->settings->set('operating_hours', json_encode($clean));
        Cache::forget(SettingsService::CACHE_KEY);
    }

    public function isDefault(): bool
    {
        return collect($this->all())->every(fn ($h) => $h['open'] === '00:00');
    }

    /** @return array{0: Carbon, 1: Carbon} awal (termasuk) dan akhir (tidak termasuk) hari operasional pada tanggal itu */
    public function window(string|Carbon $date): array
    {
        $day = Carbon::parse($date)->startOfDay();
        $hours = $this->all();
        $keys = array_keys(self::DAYS);

        $start = $day->copy()->setTimeFromTimeString($hours[$keys[$day->dayOfWeekIso - 1]]['open']);
        $next = $day->copy()->addDay();
        $end = $next->copy()->setTimeFromTimeString($hours[$keys[$next->dayOfWeekIso - 1]]['open']);

        return [$start, $end];
    }

    private function time(mixed $value): string
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d/', (string) $value) ? substr((string) $value, 0, 5) : '00:00';
    }
}
