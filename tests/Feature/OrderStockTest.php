<?php

namespace Tests\Feature;

use App\Filament\Pages\PosPage;
use App\Filament\Resources\DailyMenuStockResource\Pages\ManageDailyMenuStocks;
use App\Models\Branch;
use App\Models\DailyMenuStock;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\DailyStockService;
use App\Services\OrderReturnService;
use App\Services\OrderService;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OrderStockTest extends TestCase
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
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
        $this->menu = Menu::where('code', 'MN-042')->firstOrFail(); // 10 porsi = beras 1,5 kg
        $this->actingAs($this->cashier);
    }

    private function lines(int $qty): array
    {
        return [['type' => 'menu', 'id' => $this->menu->id, 'qty' => $qty]];
    }

    private function order(int $qty): Order
    {
        return app(OrderService::class)->create(['uuid' => (string) Str::uuid()], $this->lines($qty), $this->cashier);
    }

    private function beras(): float
    {
        return (float) Stock::where('branch_id', $this->cashier->branch_id)
            ->where('ingredient_id', Ingredient::where('code', 'BB-050')->value('id'))->value('quantity');
    }

    private function sold(): int
    {
        return DailyMenuStock::where('menu_id', $this->menu->id)->firstOrFail()->sold;
    }

    public function test_stock_follows_saved_order_and_is_not_taken_twice_on_payment(): void
    {
        $svc = app(OrderService::class);
        $order = $this->order(10);
        $this->assertEquals(-1.5, $this->beras());

        $svc->replaceItems($order, $this->lines(20));
        $this->assertEquals(-3.0, $this->beras());
        $svc->replaceItems($order, $this->lines(4), [], reductionMode: 'restock', reductionReason: 'Belum dimasak');
        $this->assertEquals(-0.6, $this->beras());

        $count = StockMovement::count();
        $svc->replaceItems($order, $this->lines(4), [], reductionMode: 'restock', reductionReason: 'Belum dimasak'); // isi sama: tidak ada pergerakan baru
        $svc->pay($order, 'qris');
        $this->assertSame($count, StockMovement::count());
        $this->assertEquals(-0.6, $this->beras());
    }

    public function test_void_returns_ingredients(): void
    {
        $order = $this->order(10);
        app(OrderService::class)->void($order, reason: 'Belum dimasak', mode: 'restock');

        $this->assertEquals(0, $this->beras());
        $this->assertSame('restock', $order->fresh()->void_mode);
        $this->assertSame('Belum dimasak', $order->fresh()->void_reason);
    }

    public function test_void_waste_keeps_stock_deducted_and_quota_used(): void
    {
        $this->menu->update(['daily_quota' => 10]);
        $order = $this->order(4);
        app(OrderService::class)->void($order, reason: 'Sudah dimasak', mode: 'waste');

        $this->assertEquals(-0.6, $this->beras());
        $outCount = StockMovement::where('reference_type', 'order')->where('reference_id', $order->id)->where('type', \App\Enums\MovementType::Out)->count();
        $this->assertGreaterThan(0, $outCount);
        $this->assertSame($outCount, StockMovement::where('reference_type', 'order_waste')->where('reference_id', $order->id)->count());
        $this->assertSame(4, $this->sold());
        $this->artisan('sapore:recount-porsi')->assertSuccessful();
        $this->assertSame(4, $this->sold());
    }

    public function test_replace_items_waste_keeps_quota_and_syncs_subsequent_edits(): void
    {
        $this->menu->update(['daily_quota' => 10]);
        $svc = app(OrderService::class);
        $order = $this->order(10); // beras -1.5 kg, sold 10

        $svc->replaceItems($order, $this->lines(4), [], reductionMode: 'waste', reductionReason: 'Salah pesan 6 porsi');
        $this->assertEquals(-1.5, $this->beras()); // 0.6 aktif + 0.9 waste
        $this->assertSame(10, $this->sold());
        $this->artisan('sapore:recount-porsi')->assertSuccessful();
        $this->assertSame(10, $this->sold());

        // sisa 4 porsi dibatalkan sebelum dimasak (restock) -> hanya 6 porsi waste yang tersisa
        $svc->void($order->fresh(), reason: 'Sisa belum dimasak', mode: 'restock');
        $this->assertEquals(-0.9, $this->beras());
        $this->assertSame(6, $this->sold());
        $this->artisan('sapore:recount-porsi')->assertSuccessful();
        $this->assertSame(6, $this->sold());
    }

    public function test_old_open_order_without_deduction_is_taken_on_payment(): void
    {
        $order = $this->order(10);
        StockMovement::query()->delete(); // tiru order yang dibuat sebelum perbaikan
        Stock::query()->update(['quantity' => 0]);

        app(OrderService::class)->pay($order, 'qris');
        $this->assertEquals(-1.5, $this->beras());
    }

    public function test_old_open_order_void_does_not_add_stock(): void
    {
        $order = $this->order(10);
        StockMovement::query()->delete();
        Stock::query()->update(['quantity' => 0]);

        app(OrderService::class)->void($order);
        $this->assertEquals(0, $this->beras());
    }

    public function test_short_cash_on_cashier_page_saves_nothing(): void
    {
        Livewire::test(PosPage::class)->call('add', 'menu', $this->menu->id)->call('pay')
            ->assertNotified('Tidak bisa diproses');

        $this->assertSame(0, Order::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_quota_added_after_orders_counts_them(): void
    {
        $first = $this->order(4);
        $this->menu->update(['daily_quota' => 10]);
        $this->assertSame(6, app(DailyStockService::class)->catalogRemaining($this->cashier->branch_id, today()->toDateString())["menu-{$this->menu->id}"]);

        app(DailyStockService::class)->prepare($this->cashier->branch_id, today()->toDateString());
        $this->assertSame(4, $this->sold());
        $this->order(3);
        $this->assertSame(7, $this->sold());
        app(OrderService::class)->void($first, reason: 'Belum dimasak', mode: 'restock');
        $this->assertSame(3, $this->sold());
    }

    public function test_deleted_quota_row_is_recounted_without_double_counting(): void
    {
        $this->menu->update(['daily_quota' => 10]);
        $first = $this->order(6);
        DailyMenuStock::query()->delete();
        $this->order(1);
        $this->assertSame(7, $this->sold());

        DailyMenuStock::query()->delete();
        app(OrderService::class)->replaceItems($first, $this->lines(8));
        $this->assertSame(9, $this->sold());
    }

    public function test_recount_and_set_quota_respect_restock_returns(): void
    {
        $svc = app(OrderService::class);
        $order = $svc->pay($this->order(5), 'qris');
        app(OrderReturnService::class)->create($order, [
            'uuid' => (string) Str::uuid(), 'mode' => 'restock', 'reason' => 'Belum dimasak',
            'items' => [['order_item_id' => $order->items->first()->id, 'qty' => 2]],
        ], User::where('email', 'manager@sapore.test')->firstOrFail());

        app(DailyStockService::class)->setQuota($this->cashier->branch_id, $this->menu->id, today()->toDateString(), 10);
        $this->assertSame(3, $this->sold());

        DailyMenuStock::query()->update(['sold' => 0]);
        $this->artisan('sapore:recount-porsi')->assertSuccessful();
        $this->assertSame(3, $this->sold());
    }

    public function test_management_page_action_counts_existing_orders(): void
    {
        $this->order(4);
        Livewire::actingAs(User::where('email', 'owner@sapore.test')->firstOrFail())
            ->test(ManageDailyMenuStocks::class)
            ->callAction('create', [
                'branch_id' => $this->cashier->branch_id, 'menu_id' => $this->menu->id,
                'stock_date' => today()->toDateString(), 'quota' => 10,
            ])->assertHasNoActionErrors();

        $this->assertSame(4, $this->sold());
    }
}
