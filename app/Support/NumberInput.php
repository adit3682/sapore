<?php

namespace App\Support;

use App\Rules\NumberInputRule;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * Parser & validator angka ketat untuk input Indonesia maupun titik-desimal.
 *
 * - "50,00" dan "50.00" selalu menjadi "50" (tidak pernah berubah jadi 5000).
 * - "1.500,25" dan "1,500.25" diterima.
 * - "1.500" / "50.000" / "1,500" (satu pemisah diikuti tepat 3 digit, bagian bulat != 0)
 *   ditolak karena ambigu (bisa dibaca ribuan atau desimal).
 * - Desimal berawalan nol seperti "0.500" atau "0,001" tetap diterima.
 * - Menolak notasi ilmiah (1e3), huruf, satuan, serta pemisah gantung ("50.").
 */
class NumberInput
{
    public static function parse(mixed $value, int $maxDecimals = 4, bool $allowNegative = false): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            if ($value < 0 && ! $allowNegative) {
                throw new InvalidArgumentException('Angka tidak boleh negatif.');
            }

            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('Format angka tidak valid.');
            }
            $value = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') ?: '0';
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        $negative = false;
        if (str_starts_with($raw, '-')) {
            if (! $allowNegative) {
                throw new InvalidArgumentException('Angka tidak boleh negatif.');
            }
            $negative = true;
            $raw = substr($raw, 1);
        } elseif (str_starts_with($raw, '+')) {
            if (! $allowNegative) {
                throw new InvalidArgumentException('Format angka tidak valid.');
            }
            $raw = substr($raw, 1);
        }

        if ($raw === '' || ! preg_match('/^[0-9.,]+$/', $raw)) {
            throw new InvalidArgumentException('Masukkan angka saja (tanpa huruf, spasi, atau simbol lain).');
        }

        $hasDot = str_contains($raw, '.');
        $hasComma = str_contains($raw, ',');

        if ($hasDot && $hasComma) {
            $lastDot = strrpos($raw, '.');
            $lastComma = strrpos($raw, ',');
            if ($lastComma > $lastDot) {
                // Format Indonesia: 1.500,25
                $intRaw = substr($raw, 0, $lastComma);
                $fracRaw = substr($raw, $lastComma + 1);
                if ($fracRaw === '' || ! preg_match('/^\d{1,3}(\.\d{3})+$/', $intRaw) || ! ctype_digit($fracRaw)) {
                    throw new InvalidArgumentException("Format angka \"{$raw}\" tidak valid.");
                }
                $intPart = str_replace('.', '', $intRaw);
                $fracPart = $fracRaw;
            } else {
                // Format US: 1,500.25
                $intRaw = substr($raw, 0, $lastDot);
                $fracRaw = substr($raw, $lastDot + 1);
                if ($fracRaw === '' || ! preg_match('/^\d{1,3}(,\d{3})+$/', $intRaw) || ! ctype_digit($fracRaw)) {
                    throw new InvalidArgumentException("Format angka \"{$raw}\" tidak valid.");
                }
                $intPart = str_replace(',', '', $intRaw);
                $fracPart = $fracRaw;
            }
        } elseif (substr_count($raw, '.') > 1) {
            if (! preg_match('/^\d{1,3}(\.\d{3})+$/', $raw)) {
                throw new InvalidArgumentException("Format angka \"{$raw}\" tidak valid.");
            }
            $intPart = str_replace('.', '', $raw);
            $fracPart = '';
        } elseif (substr_count($raw, ',') > 1) {
            if (! preg_match('/^\d{1,3}(,\d{3})+$/', $raw)) {
                throw new InvalidArgumentException("Format angka \"{$raw}\" tidak valid.");
            }
            $intPart = str_replace(',', '', $raw);
            $fracPart = '';
        } elseif ($hasDot || $hasComma) {
            $sep = $hasDot ? '.' : ',';
            [$intPart, $fracPart] = explode($sep, $raw, 2);

            if ($intPart === '' || $fracPart === '' || ! ctype_digit($intPart) || ! ctype_digit($fracPart)) {
                throw new InvalidArgumentException("Format angka \"{$raw}\" tidak valid. Contoh benar: 50 atau 12,5.");
            }

            if (strlen($fracPart) === 3 && ltrim($intPart, '0') !== '') {
                throw new InvalidArgumentException(
                    "Format \"{$raw}\" ambigu (bisa berarti {$intPart},{$fracPart} atau {$intPart}{$fracPart}). "
                    ."Untuk ribuan tulis tanpa titik/koma ({$intPart}{$fracPart}), untuk desimal tulis misalnya 1,5."
                );
            }
        } else {
            $intPart = $raw;
            $fracPart = '';
        }

        $intPart = ltrim($intPart, '0');
        $intPart = $intPart === '' ? '0' : $intPart;
        $fracPart = rtrim($fracPart, '0');

        if ($maxDecimals === 0 && $fracPart !== '') {
            throw new InvalidArgumentException('Harus bilangan bulat (tanpa koma/desimal).');
        }
        if (strlen($fracPart) > $maxDecimals) {
            throw new InvalidArgumentException("Maksimal {$maxDecimals} angka di belakang koma.");
        }

        $normalized = $fracPart === '' ? $intPart : "{$intPart}.{$fracPart}";
        if ($normalized === '0') {
            return '0';
        }

        return $negative ? "-{$normalized}" : $normalized;
    }

    public static function parseOrNull(mixed $value, int $maxDecimals = 4, bool $allowNegative = false): ?string
    {
        try {
            return self::parse($value, $maxDecimals, $allowNegative);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function dehydrate(mixed $value, int $maxDecimals = 4, bool $allowNegative = false): ?string
    {
        return self::parseOrNull($value, $maxDecimals, $allowNegative);
    }

    public static function rule(
        int $maxDecimals = 4,
        ?string $min = null,
        ?string $max = null,
        bool $allowNegative = false,
        bool $nonZero = false,
    ): ValidationRule {
        return new NumberInputRule($maxDecimals, $min, $max, $allowNegative, $nonZero);
    }

    /** Format polos untuk value input edit: "5000.0000" -> "5000", "50.2500" -> "50.25". */
    public static function formatPlain(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }
        if (str_contains($str, '.')) {
            $str = rtrim(rtrim($str, '0'), '.');
        }
        if ($str === '' || $str === '-0') {
            return '0';
        }

        return $str;
    }

    /** Format tampilan Indonesia tanpa float rounding: "5000.2500" -> "5.000,25". */
    public static function formatDisplay(mixed $value): string
    {
        $plain = self::formatPlain($value);
        if ($plain === null) {
            return '-';
        }
        $neg = str_starts_with($plain, '-');
        if ($neg) {
            $plain = substr($plain, 1);
        }
        if (str_contains($plain, '.')) {
            [$intPart, $fracPart] = explode('.', $plain, 2);
        } else {
            $intPart = $plain;
            $fracPart = '';
        }
        $intFormatted = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $intPart) ?? $intPart;
        $out = $fracPart === '' ? $intFormatted : "{$intFormatted},{$fracPart}";

        return $neg && $out !== '0' ? "-{$out}" : $out;
    }
}