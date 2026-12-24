<?php

namespace Tests\Feature;

use App\Filament\Resources\DailyMenuStockResource\Pages\ManageDailyMenuStocks;
use App\Models\DailyMenuStock;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\User;
use App\Services\OrderReturnService;
use App\Services\OrderService;
use App\Support\Access;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DailyStockTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;
    private User $manager;
    private Menu $menu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        User::query()->update(['must_change_password' => false]);
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
        $this->manager = User::where('email', 'manager@sapore.test')->firstOrFail();
        $this->menu = Menu::where('code', 'MN-042')->firstOrFail();
    }

    private function lines(int $qty, string $type = 'menu', ?int $id = null): array
    {
        return [['type' => $type, 'id' => $id ?? $this->menu->id, 'qty' => $qty]];
    }

    private function order(int $qty): Order
    {
        return app(OrderService::class)->create(['uuid' => (string) Str::uuid()], $this->lines($qty), $this->cashier);
    }

    private function quota(int $quota, int $sold = 0): DailyMenuStock
    {
        return DailyMenuStock::create([
            'branch_id' => $this->cashier->branch_id, 'menu_id' => $this->menu->id,
            'stock_date' => today()->toDateString(), 'quota' => $quota, 'sold' => $sold,
        ]);
    }

    public function test_menu_without_quota_is_unlimited(): void
    {
        $this->order(500);
        $this->assertSame(0, DailyMenuStock::count());
    }

    public function test_order_reserves_portions_and_blocks_overselling(): void
    {
        $row = $this->quota(11);
        $this->order(10);
        $this->assertSame(10, $row->fresh()->sold);

        try {
            $this->order(2);
            $this->fail('Seharusnya ditolak: sisa 1 porsi.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tersisa 1', $e->getMessage());
        }
        $this->assertSame(1, Order::count(), 'order yang ditolak tidak boleh tersimpan');
        $this->assertSame(10, $row->fresh()->sold);

        $this->order(1);
        $this->assertSame(0, $row->fresh()->remaining());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sudah habis');
        $this->order(1);
    }

    public function test_void_releases_portions(): void
    {
        $row = $this->quota(11);
        $order = $this->order(10);
        app(OrderService::class)->void($order, reason: 'Belum dimasak', mode: 'restock');

        $this->assertSame(0, $row->fresh()->sold);
    }

    public function test_replace_items_adjusts_and_failure_changes_nothing(): void
    {
        $row = $this->quota(11);
        $service = app(OrderService::class);
        $order = $this->order(5);

        $service->replaceItems($order, $this->lines(8));
        $this->assertSame(8, $row->fresh()->sold);
        $service->replaceItems($order, $this->lines(2), [], reductionMode: 'restock', reductionReason: 'Salah input');
        $this->assertSame(2, $row->fresh()->sold);

        try {
            $service->replaceItems($order, $this->lines(20));
            $this->fail('Seharusnya ditolak.');
        } catch (RuntimeException) {
        }
        $this->assertSame(2, $row->fresh()->sold, 'gagal ubah: pemesanan lama tetap');
        $this->assertEquals(2, $order->fresh()->items->sum('qty'));
    }

    public function test_paying_does_not_consume_portions_twice(): void
    {
        $row = $this->quota(11);
        $order = $this->order(4);
        app(OrderService::class)->pay($order, 'cash', '9999999', $this->cashier->id);

        $this->assertSame(4, $row->fresh()->sold);
    }

    public function test_default_menu_quota_creates_the_row_lazily(): void
    {
        $this->menu->update(['daily_quota' => 6]);
        $this->order(4);

        $row = DailyMenuStock::firstOrFail();
        $this->assertSame(6, $row->quota);
        $this->assertSame(4, $row->sold);
        $this->expectException(RuntimeException::class);
        $this->order(3);
    }

    public function test_package_uses_component_menu_portions(): void
    {
        $row = $this->quota(11);
        $package = Package::create(['code' => 'PK-T1', 'name' => 'Paket Uji', 'selling_price' => 100000, 'is_active' => true]);
        PackageItem::create(['package_id' => $package->id, 'menu_id' => $this->menu->id, 'qty' => 2]);

        app(OrderService::class)->create(['uuid' => (string) Str::uuid()], $this->lines(3, 'package', $package->id), $this->cashier);

        $this->assertSame(6, $row->fresh()->sold); // 3 paket x 2 porsi
    }

    public function test_return_restock_releases_but_waste_does_not(): void
    {
        $row = $this->quota(11);
        $order = app(OrderService::class)->pay($this->order(4), 'cash', '9999999', $this->cashier->id);
        $item = $order->items->first();
        $returns = app(OrderReturnService::class);

        $returns->create($order, ['uuid' => (string) Str::uuid(), 'items' => [['order_item_id' => $item->id, 'qty' => 1]], 'mode' => 'waste', 'reason' => 'Dibuang'], $this->manager);
        $this->assertSame(4, $row->fresh()->sold);

        $returns->create($order->fresh(), ['uuid' => (string) Str::uuid(), 'items' => [['order_item_id' => $item->id, 'qty' => 2]], 'mode' => 'restock', 'reason' => 'Belum dimasak'], $this->manager);
        $this->assertSame(2, $row->fresh()->sold);
    }

    public function test_api_catalog_exposes_image_and_remaining_portions(): void
    {
        $this->menu->update(['image_path' => 'menu-images/sapi-bbq.jpg']);
        $this->quota(11, 4);
        Sanctum::actingAs($this->cashier);

        $res = $this->getJson('/api/v1/catalog')->assertOk();
        $res->assertJsonPath("daily_stock.menu-{$this->menu->id}", 7);
        $item = collect($res->json('data'))->first(fn ($i) => $i['type'] === 'menu' && $i['id'] === $this->menu->id);
        $this->assertStringEndsWith('/storage/menu-images/sapi-bbq.jpg', $item['image_url']);
    }

    public function test_api_rejects_sold_out_item_with_422(): void
    {
        $this->quota(2, 2);
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/v1/orders', ['uuid' => (string) Str::uuid(), 'items' => $this->lines(1)])
            ->assertStatus(422)
            ->assertJsonPath('message', "{$this->menu->name} sudah habis hari ini.");
        $this->assertSame(0, Order::count());
    }

    public function test_access_and_management_page(): void
    {
        $this->assertTrue(Access::can($this->cashier, 'daily_stock', 'view'));
        $this->assertFalse(Access::can($this->cashier, 'daily_stock', 'create'));
        $chef = User::where('email', 'chef@sapore.test')->firstOrFail();
        $this->assertTrue(Access::can($chef, 'daily_stock', 'update'));
        $this->assertFalse(Access::can($chef, 'daily_stock', 'delete'));

        $row = $this->quota(11);
        Livewire::actingAs(User::where('email', 'owner@sapore.test')->firstOrFail())
            ->test(ManageDailyMenuStocks::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$row]);
    }
}
