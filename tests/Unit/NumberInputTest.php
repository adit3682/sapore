<?php

namespace Tests\Unit;

use App\Support\NumberInput;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Illuminate\Contracts\Validation\ValidationRule;
use Tests\TestCase;

class NumberInputTest extends TestCase
{
    public function test_parses_clean_and_decimal_formats_without_multiplying(): void
    {
        $this->assertSame('50', NumberInput::parse('50'));
        $this->assertSame('50', NumberInput::parse(50));
        $this->assertSame('50', NumberInput::parse('00050'));
        $this->assertSame('50', NumberInput::parse('50.00'));
        $this->assertSame('50', NumberInput::parse('50,00'));
        $this->assertSame('50', NumberInput::parse('50.0000'));
        $this->assertSame('5000', NumberInput::parse('5000.0000'));
        $this->assertSame('50.25', NumberInput::parse('50,25'));
        $this->assertSame('50.25', NumberInput::parse('50.25'));
        $this->assertSame('0.5', NumberInput::parse('0.500'));
        $this->assertSame('0.001', NumberInput::parse('0,001'));
        $this->assertSame('1500.25', NumberInput::parse('1.500,25'));
        $this->assertSame('1500.25', NumberInput::parse('1,500.25'));
        $this->assertSame('1000000', NumberInput::parse('1.000.000'));
        $this->assertSame('1000000', NumberInput::parse('1,000,000'));
        $this->assertSame('-12.5', NumberInput::parse('-12,5', allowNegative: true));
        $this->assertSame('0', NumberInput::parse('-0.00', allowNegative: true));
        $this->assertNull(NumberInput::parse(''));
        $this->assertNull(NumberInput::parse(null));
    }

    public function test_rejects_ambiguous_three_digit_suffix_when_integer_nonzero(): void
    {
        foreach (['1.500', '1,500', '50.000', '50,000'] as $bad) {
            try {
                NumberInput::parse($bad);
                $this->fail("Seharusnya ditolak: {$bad}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('ambigu', $e->getMessage());
            }
        }
    }

    public function test_rejects_malformed_and_excess_precision(): void
    {
        foreach (['50.', '50,', '.5', ',5', '1e3', '50 kg', '1.23.45', '50..5', '50.,5', '5 0'] as $bad) {
            $this->assertNull(NumberInput::parseOrNull($bad), "Seharusnya null: {$bad}");
        }

        $this->assertNull(NumberInput::parseOrNull('50.12345', maxDecimals: 4));
        $this->assertNull(NumberInput::parseOrNull('10.5', maxDecimals: 0));
        $this->assertNull(NumberInput::parseOrNull('-5', allowNegative: false));
    }

    public function test_validation_rule_boundaries_and_formats(): void
    {
        $rule = NumberInput::rule(maxDecimals: 4, min: '0.0001', max: '10000000');
        $this->assertInstanceOf(ValidationRule::class, $rule);
        $this->assertTrue(Validator::make(['v' => '50,00'], ['v' => [$rule]])->passes());
        $this->assertTrue(Validator::make(['v' => ''], ['v' => [$rule]])->passes());
        $this->assertTrue(Validator::make(['v' => '50.000'], ['v' => [$rule]])->fails());
        $this->assertTrue(Validator::make(['v' => '0'], ['v' => [$rule]])->fails());
        $this->assertTrue(Validator::make(['v' => '10000001'], ['v' => [$rule]])->fails());

        $deltaRule = NumberInput::rule(maxDecimals: 4, min: '-10000', max: '10000', allowNegative: true, nonZero: true);
        $this->assertTrue(Validator::make(['v' => '0'], ['v' => [$deltaRule]])->fails());
        $this->assertTrue(Validator::make(['v' => '-2,5'], ['v' => [$deltaRule]])->passes());
    }

    public function test_format_helpers(): void
    {
        $this->assertSame('5000', NumberInput::formatPlain('5000.0000'));
        $this->assertSame('50.25', NumberInput::formatPlain('50.2500'));
        $this->assertNull(NumberInput::formatPlain(null));
        $this->assertSame('5.000', NumberInput::formatDisplay('5000.0000'));
        $this->assertSame('50,25', NumberInput::formatDisplay('50.2500'));
        $this->assertSame('-1.250,5', NumberInput::formatDisplay('-1250.5000'));
    }
}