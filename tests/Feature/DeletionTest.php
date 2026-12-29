<?php

namespace Tests\Feature;

use App\Filament\Pages\BusinessSettings;
use App\Filament\Pages\TrashPage;
use App\Filament\Resources\MenuResource\Pages\ListMenus;
use App\Filament\Resources\PurchaseRequestResource\Pages\CreatePurchaseRequest;
use App\Filament\Resources\PurchaseRequestResource\Pages\ListPurchaseRequests;
use App\Models\Branch;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\PurchaseRequest;
use App\Models\Stock;
use App\Models\User;
use App\Services\DeletionService;
use App\Services\OrderReturnService;
use App\Services\OrderService;
use App\Services\ReportService;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Hapus order dan menu dengan password hapus, Sampah, dan permintaan pembelian untuk semua role. */
class DeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private User $owner;

    private User $manager;

    private Menu $menu;

    private DeletionService $del;

    private OrderService $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        User::query()->update(['must_change_password' => false]);
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
        $this->owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        $this->manager = User::where('email', 'manager@sapore.test')->firstOrFail();
        $this->menu = Menu::where('code', 'MN-042')->firstOrFail();
        $this->del = app(DeletionService::class);
        $this->orders = app(OrderService::class);
        RateLimiter::clear('delete-password:'.$this->cashier->id);
        $this->actingAs($this->cashier);
    }

    private function order(int $qty = 10): Order
    {
        return $this->orders->create(['uuid' => (string) Str::uuid()], [['type' => 'menu', 'id' => $this->menu->id, 'qty' => $qty]], $this->cashier);
    }

    /** Menu yang tidak ada di paket mana pun (MN-042 dipakai paket contoh). */
    private function spare(): Menu
    {
        $m = $this->menu->replicate();
        $m->forceFill(['code' => 'MN-901', 'name' => 'Menu Cadangan'])->save();

        return $m;
    }

    private function beras(): float
    {
        return (float) Stock::where('ingredient_id', Ingredient::where('code', 'BB-050')->value('id'))->value('quantity');
    }

    public function test_password_is_stored_as_hash_and_wrong_password_is_rejected(): void
    {
        $this->assertFalse($this->del->isConfigured());
        $this->del->setPassword('rahasia1');
        $this->assertTrue($this->del->isConfigured());
        $this->assertStringNotContainsString('rahasia1', (string) \App\Models\Setting::where('key', DeletionService::SETTING)->value('value'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Password hapus salah');
        $this->del->authorize($this->cashier, 'salah');
    }

    public function test_cashier_needs_a_configured_password_and_is_locked_after_five_mistakes(): void
    {
        try {
            $this->del->authorize($this->cashier, 'apa saja');
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('belum diatur', $e->getMessage());
        }

        $this->del->setPassword('rahasia1');
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->del->authorize($this->cashier, 'salah');
            } catch (RuntimeException) {
            }
        }
        try {
            $this->del->authorize($this->cashier, 'rahasia1'); // benar, tapi sudah terkunci
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Terlalu banyak percobaan', $e->getMessage());
        }
        $this->del->authorize($this->owner, null); // Owner tidak memerlukan password
    }

    public function test_menu_delete_goes_to_trash_and_can_be_restored(): void
    {
        $this->del->setPassword('rahasia1');
        $menu = $this->spare();
        $this->del->deleteMenu($menu, 'Salah input', $this->cashier, 'rahasia1');

        $this->assertSoftDeleted('menus', ['id' => $menu->id]);
        $row = Menu::onlyTrashed()->find($menu->id);
        $this->assertSame($this->cashier->id, $row->deleted_by);
        $this->assertSame('Salah input', $row->delete_reason);

        Livewire::actingAs($this->manager)->test(TrashPage::class)->set('tab', 'menus')
            ->assertCanSeeTableRecords(collect([$row]))->callTableAction('restore', $row);
        $this->assertNotSoftDeleted('menus', ['id' => $menu->id]);
        $this->assertNull(Menu::find($menu->id)->delete_reason);
    }

    public function test_menu_in_an_open_order_or_a_package_cannot_be_deleted(): void
    {
        $this->order(1);
        try {
            $this->del->deleteMenu($this->menu, 'tes', $this->owner);
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('belum dibayar', $e->getMessage());
        }

        Order::query()->each(fn ($o) => $this->orders->void($o));
        $package = Package::firstOrFail();
        PackageItem::where('package_id', $package->id)->update(['menu_id' => $this->menu->id]);
        $this->expectExceptionMessage('dipakai paket');
        $this->del->deleteMenu($this->menu, 'tes', $this->owner);
    }

    public function test_deleting_an_open_order_returns_stock_and_hides_it(): void
    {
        $this->del->setPassword('rahasia1');
        $o = $this->order(10);
        $this->assertEquals(-1.5, $this->beras());

        $this->del->deleteOrder($o, 'Pelanggan batal', $this->cashier, 'rahasia1');

        $this->assertEquals(0, $this->beras());
        $this->assertSoftDeleted('orders', ['id' => $o->id]);
        $this->assertSame('void', Order::onlyTrashed()->find($o->id)->status->value);
        $this->assertNull(Order::find($o->id));
    }

    public function test_paid_orders_only_for_owner_and_manager_and_stock_stays(): void
    {
        $this->del->setPassword('rahasia1');
        $o = $this->orders->pay($this->order(10), 'qris', null, $this->cashier->id);
        $stock = $this->beras();

        $this->assertFalse($this->del->canDeleteOrder($this->cashier, $o));
        try {
            $this->del->deleteOrder($o, 'tes', $this->cashier, 'rahasia1');
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('hanya bisa dihapus Owner atau Manager', $e->getMessage());
        }

        $this->assertTrue($this->del->canDeleteOrder($this->manager, $o));
        $this->del->deleteOrder($o, 'Salah catat', $this->manager);
        $this->assertSoftDeleted('orders', ['id' => $o->id]);
        $this->assertEquals($stock, $this->beras()); // stok tidak dikembalikan
    }

    public function test_orders_with_returns_cannot_be_deleted(): void
    {
        $o = $this->orders->pay($this->order(4), 'qris', null, $this->cashier->id);
        app(OrderReturnService::class)->create($o->fresh(), [
            'uuid' => (string) Str::uuid(), 'mode' => 'waste', 'reason' => 'Dibuang', 'refund_method' => 'qris',
            'items' => [['order_item_id' => $o->items->first()->id, 'qty' => 1]],
        ], $this->manager);

        $this->assertFalse($this->del->canDeleteOrder($this->owner, $o));
        $this->expectExceptionMessage('punya retur');
        $this->del->deleteOrder($o, 'tes', $this->owner);
    }

    public function test_deleted_orders_leave_reports(): void
    {
        $o = $this->orders->pay($this->order(2), 'qris', null, $this->cashier->id);
        $reports = app(ReportService::class);
        $from = now()->startOfDay();
        $to = now()->endOfDay();
        $this->assertCount(1, $reports->salesDaily($from, $to, null)['rows']);

        $this->del->deleteOrder($o, 'Salah catat', $this->owner);

        $this->assertCount(0, $reports->salesDaily($from, $to, null)['rows']);
    }

    public function test_trash_access_and_purge_rules(): void
    {
        $o = $this->order(1);
        $this->del->deleteOrder($o, 'Salah catat', $this->owner);
        $row = Order::onlyTrashed()->findOrFail($o->id);

        $open = $this->order(1);
        $this->del->deleteOrder($open, 'Salah catat', $this->owner);
        Order::onlyTrashed()->whereKey($open->id)->update(['status' => 'open']);
        $openRow = Order::onlyTrashed()->findOrFail($open->id);

        $this->actingAs($this->cashier);
        $this->assertFalse(TrashPage::canAccess());

        Livewire::actingAs($this->manager)->test(TrashPage::class)->assertTableActionHidden('purge', $row)->assertTableActionVisible('restore', $row);
        Livewire::actingAs($this->owner)->test(TrashPage::class)->callTableAction('purge', $row);
        $this->assertDatabaseHas('orders', ['id' => $o->id]);

        Livewire::actingAs($this->owner)->test(TrashPage::class)->callTableAction('purge', $openRow);
        $this->assertDatabaseMissing('orders', ['id' => $open->id]);
    }

    public function test_old_trash_is_purged_by_command(): void
    {
        $oldHistory = $this->order(1);
        $this->del->deleteOrder($oldHistory, 'Salah catat', $this->owner);
        $oldOpen = $this->order(1);
        $this->del->deleteOrder($oldOpen, 'Salah catat', $this->owner);
        $freshOpen = $this->order(1);
        $this->del->deleteOrder($freshOpen, 'Salah catat', $this->owner);

        Order::onlyTrashed()->whereKey($oldHistory->id)->update(['deleted_at' => now()->subDays(31)]);
        Order::onlyTrashed()->whereKey($oldOpen->id)->update(['status' => 'open', 'deleted_at' => now()->subDays(31)]);
        Order::onlyTrashed()->whereKey($freshOpen->id)->update(['status' => 'open']);

        $this->artisan('sapore:purge-trash')->assertSuccessful();

        $this->assertDatabaseHas('orders', ['id' => $oldHistory->id]);
        $this->assertDatabaseMissing('orders', ['id' => $oldOpen->id]);
        $this->assertDatabaseHas('orders', ['id' => $freshOpen->id]);
    }

    public function test_owner_sets_the_delete_password_in_business_settings(): void
    {
        Livewire::actingAs($this->owner)->test(BusinessSettings::class)
            ->set('data.delete_password', 'rahasia1')->call('save');

        $this->assertTrue($this->del->isConfigured());
        $this->del->authorize($this->cashier, 'rahasia1');
    }

    public function test_cashier_sees_menus_without_costs_and_can_delete_with_password(): void
    {
        $this->del->setPassword('rahasia1');
        $menu = $this->spare();

        Livewire::actingAs($this->cashier)->test(ListMenus::class)
            ->assertTableColumnHidden('hpp')->assertTableColumnHidden('margin')
            ->assertTableActionHidden('edit', $menu)
            ->callTableAction('hapus', $menu, ['reason' => 'Salah input', 'password' => 'salah'])
            ->assertNotified('Tidak bisa dihapus');
        $this->assertNotSoftDeleted('menus', ['id' => $menu->id]);

        Livewire::actingAs($this->cashier)->test(ListMenus::class)
            ->callTableAction('hapus', $menu, ['reason' => 'Salah input', 'password' => 'rahasia1'])->assertNotified('Menu dihapus');
        $this->assertSoftDeleted('menus', ['id' => $menu->id]);
    }

    public function test_every_role_can_request_purchases_and_sees_only_its_own(): void
    {
        $ingredient = Ingredient::where('code', 'BB-050')->firstOrFail();
        $other = User::where('email', 'chef@sapore.test')->firstOrFail();
        $this->actingAs($other);
        $theirs = app(\App\Services\PurchaseRequestService::class)->createManual(['notes' => 'Milik chef', 'submit_now' => true], $other);

        Livewire::actingAs($this->cashier)->test(CreatePurchaseRequest::class)
            ->fillForm(['items' => [['ingredient_id' => $ingredient->id, 'qty' => 5]], 'notes' => 'Tisu habis', 'submit_now' => true])
            ->call('create')->assertHasNoFormErrors();

        $mine = PurchaseRequest::where('created_by', $this->cashier->id)->firstOrFail();
        $this->assertSame('submitted', $mine->status->value);
        $this->assertSame('Tisu habis', $mine->notes);
        $this->assertSame(1, $mine->items->count());

        Livewire::actingAs($this->cashier)->test(ListPurchaseRequests::class)
            ->assertCanSeeTableRecords(collect([$mine]))->assertCanNotSeeTableRecords(collect([$theirs]));
        Livewire::actingAs($this->manager)->test(ListPurchaseRequests::class)
            ->assertCanSeeTableRecords(collect([$mine]));
    }

    public function test_purchase_request_needs_items_or_notes(): void
    {
        $this->expectException(RuntimeException::class);
        app(\App\Services\PurchaseRequestService::class)->createManual(['items' => [], 'notes' => ' '], $this->cashier);
    }
}
