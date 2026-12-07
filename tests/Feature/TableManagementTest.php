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
use App\Support\Access;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class TableManagementTest extends TestCase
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
        User::query()->update(['must_change_password' => false]);
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
        $this->menu = Menu::where('code', 'MN-042')->firstOrFail();
    }

    private function enable(bool $required = false): void
    {
        app(SettingsService::class)->setMany(['table_management' => '1', 'table_required' => $required ? '1' : '0']);
    }

    private function table(string $name, array $extra = []): DiningTable
    {
        return DiningTable::create($extra + ['branch_id' => $this->cashier->branch_id, 'name' => $name, 'area' => 'Indoor', 'capacity' => 4, 'is_active' => true]);
    }

    private function order(array $header = []): Order
    {
        return app(OrderService::class)->create(
            $header + ['uuid' => (string) Str::uuid()],
            [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 1]],
            $this->cashier,
        );
    }

    public function test_explicitly_disabled_ignores_table_and_keeps_free_text_label(): void
    {
        app(SettingsService::class)->setMany(['table_management' => '0']);
        $t = $this->table('Meja 1');
        $order = $this->order(['dining_table_id' => $t->id, 'table_label' => 'Teras']);

        $this->assertNull($order->dining_table_id);
        $this->assertSame('Teras', $order->table_label);
        $this->assertFalse(app(SettingsService::class)->tablesEnabled());
    }

    public function test_feature_turns_on_by_itself_once_tables_exist(): void
    {
        $s = app(SettingsService::class);
        $this->assertFalse($s->tablesEnabled(), 'belum ada meja: kasir tetap memakai teks bebas');

        $t = $this->table('Meja 1');
        $this->assertTrue($s->tablesEnabled(), 'ada meja aktif: otomatis aktif tanpa menyentuh pengaturan');
        $order = $this->order(['dining_table_id' => $t->id]);
        $this->assertSame($order->id, $t->fresh()->openOrder?->id, 'status terisi otomatis');

        $t->update(['is_active' => false]);
        $this->assertFalse($s->tablesEnabled(), 'semua meja ditutup: kembali ke teks bebas');

        $t->update(['is_active' => true]);
        $s->setMany(['table_management' => '0']);
        $this->assertFalse($s->tablesEnabled(), 'dimatikan sadar: pilihan itu menang');
    }

    public function test_selected_table_sets_label_and_is_occupied_until_paid(): void
    {
        $this->enable();
        $t = $this->table('Meja 1');
        $order = $this->order(['dining_table_id' => $t->id]);

        $this->assertSame($t->id, $order->dining_table_id);
        $this->assertSame('Meja 1', $order->table_label);
        $this->assertSame($order->id, $t->fresh()->openOrder?->id);

        app(OrderService::class)->pay($order, 'cash', '9999999', $this->cashier->id);
        $this->assertNull($t->fresh()->openOrder);
        $this->assertSame('Meja 1', $order->fresh()->table_label, 'riwayat tetap mencatat nama meja');
    }

    public function test_one_open_order_per_table_and_void_frees_it(): void
    {
        $this->enable();
        $t = $this->table('Meja 1');
        $first = $this->order(['dining_table_id' => $t->id]);

        try {
            $this->order(['dining_table_id' => $t->id]);
            $this->fail('Meja yang sedang dipakai seharusnya ditolak.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sedang dipakai', $e->getMessage());
            $this->assertStringContainsString($first->number, $e->getMessage());
        }
        $this->assertSame(1, Order::count());

        app(OrderService::class)->void($first);
        $this->order(['dining_table_id' => $t->id]); // sekarang boleh
        $this->assertSame(2, Order::count());
    }

    public function test_required_applies_to_dine_in_only_and_take_away_drops_table(): void
    {
        $this->enable(required: true);
        $t = $this->table('Meja 1');

        try {
            $this->order(['order_type' => 'dine_in']);
            $this->fail('Dine In tanpa meja seharusnya ditolak saat wajib.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Pilih meja', $e->getMessage());
        }

        $takeAway = $this->order(['order_type' => 'take_away', 'dining_table_id' => $t->id]);
        $this->assertNull($takeAway->dining_table_id);
        $this->assertNull($t->fresh()->openOrder);
    }

    public function test_inactive_table_is_rejected(): void
    {
        $this->enable();
        $t = $this->table('Meja 9', ['is_active' => false]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tidak ditemukan atau tidak aktif');
        $this->order(['dining_table_id' => $t->id]);
    }

    public function test_replace_items_can_move_and_release_table(): void
    {
        $this->enable();
        $a = $this->table('Meja 1');
        $b = $this->table('Meja 2');
        $c = $this->table('Meja 3');
        $service = app(OrderService::class);
        $order = $this->order(['dining_table_id' => $a->id]);
        $this->order(['dining_table_id' => $c->id]); // Meja 3 terisi order lain
        $lines = [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 2]];

        $service->replaceItems($order, $lines, ['dining_table_id' => $b->id]);
        $this->assertNull($a->fresh()->openOrder);
        $this->assertSame($order->id, $b->fresh()->openOrder?->id);
        $this->assertSame('Meja 2', $order->fresh()->table_label);

        try {
            $service->replaceItems($order, $lines, ['dining_table_id' => $c->id]);
            $this->fail('Pindah ke meja terisi seharusnya ditolak.');
        } catch (RuntimeException) {
        }
        $this->assertSame($b->id, $order->fresh()->dining_table_id, 'gagal pindah: tetap di meja lama');

        $service->replaceItems($order, $lines, ['dining_table_id' => null]);
        $this->assertNull($order->fresh()->dining_table_id);
    }

    public function test_api_tables_endpoint(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/tables')->assertOk()->assertJsonPath('enabled', false)->assertJsonCount(0, 'data');

        $this->enable(required: true);
        $t1 = $this->table('Meja 10');
        $t2 = $this->table('Meja 2');
        $order = $this->order(['dining_table_id' => $t1->id]);

        $res = $this->getJson('/api/v1/tables')->assertOk()
            ->assertJsonPath('enabled', true)->assertJsonPath('required', true)->assertJsonCount(2, 'data');
        $this->assertSame(['Meja 2', 'Meja 10'], array_column($res->json('data'), 'name'), 'urutan alami');
        $busy = collect($res->json('data'))->firstWhere('id', $t1->id);
        $this->assertTrue($busy['occupied']);
        $this->assertSame($order->number, $busy['order_number']);
        $this->assertFalse(collect($res->json('data'))->firstWhere('id', $t2->id)['occupied']);
    }

    public function test_api_order_with_table(): void
    {
        $this->enable();
        $t = $this->table('Meja 5');
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/v1/orders', [
            'uuid' => (string) Str::uuid(), 'dining_table_id' => $t->id,
            'items' => [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 1]],
        ])->assertCreated()->assertJsonPath('dining_table_id', $t->id)->assertJsonPath('table_label', 'Meja 5');

        $this->postJson('/api/v1/orders', [
            'uuid' => (string) Str::uuid(), 'dining_table_id' => $t->id,
            'items' => [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 1]],
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'sedang dipakai'));
    }

    public function test_settings_page_saves_toggles_and_required_needs_management(): void
    {
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        Livewire::actingAs($owner)->test(BusinessSettings::class)
            ->set('data.table_management', true)->set('data.table_required', true)
            ->call('save')->assertHasNoErrors();

        $s = app(SettingsService::class);
        $this->assertTrue($s->tablesEnabled());
        $this->assertTrue($s->tableRequired());

        Livewire::actingAs($owner)->test(BusinessSettings::class)
            ->set('data.table_management', false)->set('data.table_required', true)
            ->call('save')->assertHasNoErrors();
        $this->assertFalse($s->tablesEnabled());
        $this->assertFalse($s->tableRequired(), 'wajib pilih meja tidak berlaku bila manajemen meja mati');
    }

    public function test_access_matrix_for_tables(): void
    {
        $this->assertTrue(Access::can($this->cashier, 'tables', 'view'));
        $this->assertFalse(Access::can($this->cashier, 'tables', 'create'));
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        $this->assertTrue(Access::can($owner, 'tables', 'delete'));
    }

    public function test_management_page_lists_tables(): void
    {
        $this->enable();
        $t = $this->table('Meja 1');
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();

        Livewire::actingAs($owner)->test(ManageDiningTables::class)->assertSuccessful()->assertCanSeeTableRecords([$t]);
    }

    public function test_management_page_renders_an_occupied_table(): void
    {
        $this->enable();
        $t = $this->table('Meja 1');
        $order = $this->order(['dining_table_id' => $t->id]);
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();

        Livewire::actingAs($owner)->test(ManageDiningTables::class)->assertSuccessful()
            ->assertCanSeeTableRecords([$t])->assertSee($order->number);
    }

    public function test_bulk_action_creates_missing_tables(): void
    {
        $this->enable();
        $this->table('Meja 1');
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();

        Livewire::actingAs($owner)->test(ManageDiningTables::class)
            ->callAction('bulk', ['branch_id' => $this->cashier->branch_id, 'prefix' => 'Meja ', 'start' => 1, 'count' => 3, 'area' => 'Indoor', 'capacity' => 4]);

        $this->assertSame(3, DiningTable::count(), 'Meja 1 sudah ada (dilewati), Meja 2 dan 3 dibuat');
    }

    public function test_board_page_shows_tables(): void
    {
        $this->enable();
        $t = $this->table('Meja 1');
        $this->table('Meja 3');
        $this->order(['dining_table_id' => $t->id]);
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();

        Livewire::actingAs($owner)->test(TableBoard::class)->set('branchId', $this->cashier->branch_id)
            ->assertSuccessful()->assertSee('Meja 1')->assertSee('Meja 3');
    }
}
