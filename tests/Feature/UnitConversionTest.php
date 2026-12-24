<?php

namespace Tests\Feature;

use App\Filament\Resources\IngredientResource\Pages\ManageIngredients;
use App\Filament\Resources\UnitConversionResource\Pages\ManageUnitConversions;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UnitConversionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        $this->actingAs(User::where('email', 'owner@sapore.test')->firstOrFail());
    }

    private function conversion(string $from, string $to): UnitConversion
    {
        return UnitConversion::whereHas('fromUnit', fn ($q) => $q->where('symbol', $from))
            ->whereHas('toUnit', fn ($q) => $q->where('symbol', $to))->firstOrFail();
    }

    public function test_deleting_a_conversion_used_by_recipes_is_refused(): void
    {
        $conv = $this->conversion('kg', 'g');
        $cost = Recipe::findOrFail(1)->total_cost;

        Livewire::test(ManageUnitConversions::class)->callTableAction('delete', $conv)->assertNotified('Perubahan ditolak');

        $this->assertDatabaseHas('unit_conversions', ['id' => $conv->id]);
        $this->assertEquals($cost, Recipe::findOrFail(1)->total_cost);
    }

    public function test_editing_a_conversion_recalculates_recipe_cost(): void
    {
        $conv = $this->conversion('kg', 'g');
        $before = (float) Recipe::findOrFail(1)->total_cost;

        Livewire::test(ManageUnitConversions::class)
            ->callTableAction('edit', $conv, ['multiplier' => 500])->assertHasNoTableActionErrors();

        $this->assertGreaterThan($before, (float) Recipe::findOrFail(1)->fresh()->total_cost); // 1 kg = 500 g -> gram lebih mahal
    }

    public function test_unused_conversion_can_be_created_and_deleted(): void
    {
        $g = Unit::where('symbol', 'g')->firstOrFail();
        $kg = Unit::where('symbol', 'kg')->firstOrFail();
        $egg = Ingredient::firstOrFail();

        Livewire::test(ManageUnitConversions::class)
            ->callAction('create', ['from_unit_id' => $g->id, 'to_unit_id' => $kg->id, 'multiplier' => 0.001, 'ingredient_id' => $egg->id])
            ->assertHasNoActionErrors();

        $new = UnitConversion::where('ingredient_id', $egg->id)->firstOrFail();
        Livewire::test(ManageUnitConversions::class)->callTableAction('delete', $new);
        $this->assertDatabaseMissing('unit_conversions', ['id' => $new->id]);
    }

    public function test_ingredient_form_keeps_unit_and_both_prices_together(): void
    {
        $kg = Unit::where('symbol', 'kg')->firstOrFail();

        Livewire::test(ManageIngredients::class)
            ->callAction('create', ['code' => 'BB-900', 'name' => 'Tes bahan', 'base_unit_id' => $kg->id, 'avg_cost' => 45000, 'last_cost' => 47000, 'min_stock' => 0])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('ingredients', ['code' => 'BB-900', 'base_unit_id' => $kg->id, 'avg_cost' => 45000, 'last_cost' => 47000]);
    }
}
