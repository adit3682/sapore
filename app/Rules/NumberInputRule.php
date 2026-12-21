<?php

namespace App\Rules;

use App\Support\NumberInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

class NumberInputRule implements ValidationRule
{
    public function __construct(
        private readonly int $maxDecimals = 4,
        private readonly ?string $min = null,
        private readonly ?string $max = null,
        private readonly bool $allowNegative = false,
        private readonly bool $nonZero = false,
    ) {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return;
        }

        try {
            $normalized = NumberInput::parse($value, $this->maxDecimals, $this->allowNegative);
        } catch (InvalidArgumentException $e) {
            $fail($e->getMessage());

            return;
        }

        if ($normalized === null) {
            return;
        }

        $scale = max($this->maxDecimals, 6);

        if ($this->nonZero && bccomp($normalized, '0', $scale) === 0) {
            $fail('Nilai tidak boleh nol.');

            return;
        }

        if ($this->min !== null && bccomp($normalized, $this->min, $scale) < 0) {
            $fail('Nilai minimal '.NumberInput::formatDisplay($this->min).'.');

            return;
        }

        if ($this->max !== null && bccomp($normalized, $this->max, $scale) > 0) {
            $fail('Nilai maksimal '.NumberInput::formatDisplay($this->max).'.');
        }
    }
}