<?php

namespace Tests\Feature;

use App\Filament\Pages\BusinessSettings;
use App\Filament\Pages\TableBoard;
use App\Filament\Resources\DiningTableResource\Pages\ManageDiningTables;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SettingsService;
use App\Services\TableService;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Meja tetap terisi setelah dibayar (bayar di depan) sampai dikosongkan. */
class TableHoldTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;
    private User $owner;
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
        $this->owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        $this->menu = Menu::where('code', 'MN-042')->firstOrFail();
        app(SettingsService::class)->setMany(['table_management' => '1', 'table_required' => '0']);
    }

    private function table(string $name): DiningTable
    {
        return DiningTable::create(['branch_id' => $this->cashier->branch_id, 'name' => $name, 'area' => 'Indoor', 'capacity' => 4, 'is_active' => true]);
    }

    private function order(DiningTable $t): Order
    {
        return app(OrderService::class)->create(
            ['uuid' => (string) Str::uuid(), 'dining_table_id' => $t->id],
            [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 1]],
            $this->cashier,
        );
    }

    private function paid(DiningTable $t): Order
    {
        return app(OrderService::class)->pay($this->order($t), 'cash', '9999999', $this->cashier->id);
    }

    public function test_paid_order_keeps_the_table_seated_by_default(): void
    {
        $t = $this->table('Meja 1');
        $this->assertSame('free', $t->occupancy());

        $order = $this->paid($t);

        $this->assertNull($t->fresh()->openOrder, 'tidak ada order belum dibayar');
        $this->assertSame($order->id, $t->fresh()->heldOrder?->id);
        $this->assertSame('seated', $t->fresh()->occupancy());
    }

    public function test_on_payment_mode_frees_the_table_when_paid(): void
    {
        app(SettingsService::class)->setMany(['table_release' => 'on_payment']);
        $t = $this->table('Meja 1');
        $this->paid($t);

        $this->assertSame('free', $t->fresh()->occupancy());
    }

    public function test_additional_order_on_a_seated_table_is_allowed_but_open_order_blocks(): void
    {
        $t = $this->table('Meja 1');
        $this->paid($t);

        $second = $this->order($t); // tambah pesanan dari pelanggan yang sama
        $this->assertSame('open', $t->fresh()->occupancy(), 'order belum dibayar didahulukan');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sedang dipakai');
        $this->order($t);
    }

    public function test_release_frees_the_table_and_refuses_when_unpaid_order_exists(): void
    {
        $t = $this->table('Meja 1');
        $this->paid($t);
        $service = app(TableService::class);

        $this->assertSame(1, $service->release($t));
        $this->assertSame('free', $t->fresh()->occupancy());
        $this->assertSame(0, $service->release($t), 'sudah kosong');

        $open = $this->order($t);
        try {
            $service->release($t);
            $this->fail('Meja dengan order belum dibayar tidak boleh dikosongkan.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($open->number, $e->getMessage());
        }
    }

    public function test_auto_release_after_minutes(): void
    {
        app(SettingsService::class)->setMany(['table_release_minutes' => '30']);
        $t = $this->table('Meja 1');
        $order = $this->paid($t);

        Order::whereKey($order->id)->update(['paid_at' => now()->subMinutes(10)]);
        $this->assertSame('seated', $t->fresh()->occupancy());

        Order::whereKey($order->id)->update(['paid_at' => now()->subMinutes(31)]);
        $this->assertSame('free', $t->fresh()->occupancy());
    }

    public function test_void_frees_the_table_even_in_manual_mode(): void
    {
        $t = $this->table('Meja 1');
        $order = $this->order($t);
        app(OrderService::class)->void($order);

        $this->assertSame('free', $t->fresh()->occupancy());
    }

    public function test_api_tables_expose_state_and_release(): void
    {
        $seated = $this->table('Meja 1');
        $open = $this->table('Meja 2');
        $free = $this->table('Meja 3');
        $this->paid($seated);
        $this->order($open);
        Sanctum::actingAs($this->cashier);

        $rows = collect($this->getJson('/api/v1/tables')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('seated', $rows[$seated->id]['state']);
        $this->assertTrue($rows[$seated->id]['selectable']);
        $this->assertTrue($rows[$seated->id]['occupied']);
        $this->assertSame('open', $rows[$open->id]['state']);
        $this->assertFalse($rows[$open->id]['selectable']);
        $this->assertSame('free', $rows[$free->id]['state']);

        $this->postJson("/api/v1/tables/{$seated->id}/release")->assertOk()->assertJsonPath('released', 1);
        $this->assertSame('free', $seated->fresh()->occupancy());
        $this->postJson("/api/v1/tables/{$open->id}/release")->assertStatus(422);
        $this->postJson('/api/v1/tables/999999/release')->assertNotFound();
    }

    public function test_board_page_shows_states_and_releases(): void
    {
        $seated = $this->table('Meja 1');
        $this->table('Meja 2');
        $this->paid($seated);

        Livewire::actingAs($this->owner)->test(TableBoard::class)->set('branchId', $this->cashier->branch_id)
            ->assertSuccessful()->assertSee('Terisi · sudah bayar')->assertSee('Kosongkan')
            ->call('releaseTable', $seated->id);

        $this->assertSame('free', $seated->fresh()->occupancy());
    }

    public function test_management_table_can_release_a_seated_table(): void
    {
        $t = $this->table('Meja 1');
        $this->paid($t);

        Livewire::actingAs($this->owner)->test(ManageDiningTables::class)->assertSuccessful()
            ->callTableAction('release', $t);

        $this->assertSame('free', $t->fresh()->occupancy());
    }

    public function test_settings_page_saves_release_options(): void
    {
        Livewire::actingAs($this->owner)->test(BusinessSettings::class)
            ->set('data.table_management', true)->set('data.table_release', 'on_payment')->set('data.table_release_minutes', 45)
            ->call('save')->assertHasNoErrors();

        $s = app(SettingsService::class);
        $this->assertSame('on_payment', $s->tableRelease());
        $this->assertSame(45, $s->tableReleaseMinutes());
    }
}
