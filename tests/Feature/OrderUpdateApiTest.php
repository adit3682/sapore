<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** PUT /api/v1/orders/{uuid}: order tersimpan dilanjutkan (tambah/ubah pesanan) dari aplikasi kasir. */
class OrderUpdateApiTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;
    private Menu $menu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        config(['sapore.tax_rate' => 10, 'sapore.service_rate' => 5]);
        User::query()->update(['must_change_password' => false]);
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
        $this->menu = Menu::where('code', 'MN-042')->firstOrFail();
        Sanctum::actingAs($this->cashier);
    }

    private function items(int $qty): array
    {
        return [['type' => 'menu', 'id' => $this->menu->id, 'qty' => $qty]];
    }

    private function open(array $extra = []): string
    {
        $uuid = (string) Str::uuid();
        $this->postJson('/api/v1/orders', ['uuid' => $uuid, 'items' => $this->items(1)] + $extra)->assertCreated()->assertJsonPath('status', 'open');

        return $uuid;
    }

    public function test_update_replaces_items_and_recalculates_totals(): void
    {
        $uuid = $this->open();

        $this->putJson("/api/v1/orders/{$uuid}", ['items' => $this->items(3)])->assertOk()
            ->assertJsonPath('status', 'open')
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('subtotal', '120000.00')
            ->assertJsonPath('total', '138000.00');

        // yang tersimpan sama dengan yang dikembalikan
        $this->getJson("/api/v1/orders/{$uuid}")->assertOk()->assertJsonPath('total', '138000.00');
    }

    public function test_update_can_still_be_paid_afterwards(): void
    {
        $uuid = $this->open();
        $this->putJson("/api/v1/orders/{$uuid}", ['items' => $this->items(2)])->assertOk();

        $this->postJson("/api/v1/orders/{$uuid}/pay", ['method' => 'cash', 'amount_paid' => 500000])
            ->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('total', '92000.00')->assertJsonPath('change_amount', '408000.00');
    }

    public function test_paid_or_void_orders_cannot_be_updated(): void
    {
        $paid = $this->open();
        $this->postJson("/api/v1/orders/{$paid}/pay", ['method' => 'cash', 'amount_paid' => 500000])->assertOk();
        $this->putJson("/api/v1/orders/{$paid}", ['items' => $this->items(2)])->assertStatus(422);

        $void = $this->open();
        $this->postJson("/api/v1/orders/{$void}/void")->assertOk();
        $this->putJson("/api/v1/orders/{$void}", ['items' => $this->items(2)])->assertStatus(422);
    }

    public function test_update_validates_and_scopes_the_order(): void
    {
        $uuid = $this->open();
        $this->putJson("/api/v1/orders/{$uuid}", ['items' => []])->assertStatus(422);
        $this->putJson("/api/v1/orders/{$uuid}", ['items' => [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 0]]])->assertStatus(422);
        $this->putJson('/api/v1/orders/'.Str::uuid(), ['items' => $this->items(1)])->assertNotFound();

        Sanctum::actingAs(User::where('email', 'chef@sapore.test')->firstOrFail());
        $this->putJson("/api/v1/orders/{$uuid}", ['items' => $this->items(2)])->assertForbidden();
    }

    public function test_update_can_move_and_release_the_table(): void
    {
        app(SettingsService::class)->setMany(['table_management' => '1']);
        $a = DiningTable::create(['branch_id' => $this->cashier->branch_id, 'name' => 'Meja 1', 'capacity' => 4, 'is_active' => true]);
        $b = DiningTable::create(['branch_id' => $this->cashier->branch_id, 'name' => 'Meja 2', 'capacity' => 4, 'is_active' => true]);
        $uuid = $this->open(['dining_table_id' => $a->id]);

        $this->putJson("/api/v1/orders/{$uuid}", ['items' => $this->items(1), 'dining_table_id' => $b->id])->assertOk()
            ->assertJsonPath('dining_table_id', $b->id)->assertJsonPath('table_label', 'Meja 2');
        $this->assertSame('free', $a->fresh()->occupancy());
        $this->assertSame('open', $b->fresh()->occupancy());

        $this->putJson("/api/v1/orders/{$uuid}", ['items' => $this->items(1), 'dining_table_id' => null])->assertOk()
            ->assertJsonPath('dining_table_id', null);
        $this->assertSame('free', $b->fresh()->occupancy());
    }

    public function test_void_defaults_to_waste_for_legacy_clients_and_accepts_restock(): void
    {
        $legacy = $this->open();
        $this->postJson("/api/v1/orders/{$legacy}/void")->assertOk()
            ->assertJsonPath('status', 'void')
            ->assertJsonPath('void_mode', 'waste');

        $restock = $this->open();
        $this->postJson("/api/v1/orders/{$restock}/void", ['mode' => 'restock', 'reason' => 'Belum dimasak'])->assertOk()
            ->assertJsonPath('status', 'void')
            ->assertJsonPath('void_mode', 'restock')
            ->assertJsonPath('void_reason', 'Belum dimasak');
    }
}
