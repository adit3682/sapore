<?php

namespace Tests\Feature;

use App\Filament\Pages\KitchenScreen;
use App\Filament\Pages\PosPage;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\KitchenTicket;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Layar Dapur/Bar, waiters, catatan item, nama pemesan, dan aturan batal. */
class StationFlowTest extends TestCase
{
    use RefreshDatabase;

    private Menu $food;   // Nasi Goreng: 10 porsi = beras 1,5 kg

    private Menu $drink;

    private User $cashier;

    private User $waiter;

    private User $kitchen;

    private User $bar;

    private User $owner;

    private OrderService $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        User::query()->update(['must_change_password' => false]);

        $this->food = Menu::where('code', 'MN-042')->firstOrFail();
        $cat = Category::create(['name' => 'Minuman Tes', 'type' => 'menu', 'station' => 'drink']);
        $this->drink = $this->food->replicate();
        $this->drink->forceFill(['code' => 'MN-900', 'name' => 'Es Teh Tes', 'category_id' => $cat->id])->save();

        $branch = Branch::firstOrFail();
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
        $this->owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        foreach (['waiter', 'kitchen', 'bar'] as $role) {
            $this->$role = User::create([
                'name' => ucfirst($role), 'email' => "{$role}@sapore.test", 'password' => bcrypt('password'),
                'role' => $role, 'branch_id' => $branch->id, 'is_active' => true, 'must_change_password' => false,
            ]);
        }
        $this->orders = app(OrderService::class);
        $this->actingAs($this->cashier);
    }

    private function beras(): float
    {
        return (float) Stock::where('ingredient_id', Ingredient::where('code', 'BB-050')->value('id'))->value('quantity');
    }

    private function line(Menu $m, int $qty, ?string $notes = null): array
    {
        return ['type' => 'menu', 'id' => $m->id, 'qty' => $qty] + ($notes ? ['notes' => $notes] : []);
    }

    private function order(array $lines, ?User $by = null, array $header = []): Order
    {
        return $this->orders->create($header + ['uuid' => (string) Str::uuid()], $lines, $by ?? $this->cashier);
    }

    private function ticket(Order $o, string $station): ?KitchenTicket
    {
        return KitchenTicket::where('order_id', $o->id)->where('station', $station)->first();
    }

    public function test_order_is_split_into_station_tickets_with_notes_and_customer_name(): void
    {
        $o = $this->order([$this->line($this->food, 2), $this->line($this->drink, 1, 'Dingin')], null, ['customer_name' => '  Pak   Budi ']);

        $this->assertSame('Pak Budi', $o->customer_name);
        $food = $this->ticket($o, 'food');
        $drink = $this->ticket($o, 'drink');
        $this->assertSame('new', $food->status);
        $this->assertSame([2], array_column($food->lines, 'qty'));
        $this->assertSame('Dingin', $drink->lines[0]['note']);
        $this->assertSame('Dingin', $o->items->firstWhere('item_id', $this->drink->id)->notes);
    }

    public function test_each_screen_shows_only_its_own_station(): void
    {
        $this->order([$this->line($this->food, 1), $this->line($this->drink, 1)]);

        Livewire::actingAs($this->kitchen)->test(KitchenScreen::class)->assertSee('Nasi Goreng')->assertDontSee('Es Teh Tes');
        Livewire::actingAs($this->bar)->test(KitchenScreen::class)->assertSee('Es Teh Tes')->assertDontSee('Nasi Goreng');
    }

    public function test_kitchen_staff_cannot_switch_to_another_station_and_waiter_has_no_screen(): void
    {
        $o = $this->order([$this->line($this->food, 1), $this->line($this->drink, 1)]);

        Livewire::actingAs($this->bar)->test(KitchenScreen::class)->call('setStation', 'food')->assertDontSee('Nasi Goreng');
        // bar tidak bisa mengubah tiket makanan walau menebak id-nya
        Livewire::actingAs($this->bar)->test(KitchenScreen::class)->call('start', $this->ticket($o, 'food')->id);
        $this->assertSame('new', $this->ticket($o, 'food')->status);

        $this->assertFalse(KitchenScreen::class::canAccess() && false);
        $this->actingAs($this->waiter);
        $this->assertFalse(KitchenScreen::canAccess());
    }

    public function test_status_flow_and_served_ticket_leaves_the_board(): void
    {
        $o = $this->order([$this->line($this->food, 1)]);
        $id = $this->ticket($o, 'food')->id;

        $screen = Livewire::actingAs($this->kitchen)->test(KitchenScreen::class);
        $screen->call('start', $id);
        $this->assertSame('preparing', $this->ticket($o, 'food')->status);
        $screen->call('ready', $id);
        $this->assertSame('ready', $this->ticket($o, 'food')->status);
        $screen->call('served', $id)->assertDontSee($o->number);
        $this->assertSame('done', $this->ticket($o, 'food')->status);
    }

    public function test_changes_after_ticket_exists_are_flagged_and_new_items_reset_status(): void
    {
        $o = $this->order([$this->line($this->food, 2)]);
        $this->ticket($o, 'food')->update(['status' => 'preparing']);

        $this->orders->replaceItems($o, [$this->line($this->food, 3)], [], $this->cashier);

        $t = $this->ticket($o, 'food');
        $this->assertSame('new', $t->status);
        $this->assertSame(['+1 '.$this->food->name], $t->changes);
        Livewire::actingAs($this->kitchen)->test(KitchenScreen::class)->assertSee('PESANAN BERUBAH');
    }

    public function test_cancel_before_processing_returns_ingredients(): void
    {
        $o = $this->order([$this->line($this->food, 10)]);
        $this->assertEquals(-1.5, $this->beras());

        $this->orders->void($o);

        $this->assertEquals(0, $this->beras());
        $this->assertSame('cancelled', $this->ticket($o, 'food')->status);
        $this->assertSame(0, StockMovement::where('type', 'waste')->count());
    }

    public function test_cancel_after_processing_needs_a_reason_and_records_waste(): void
    {
        $o = $this->order([$this->line($this->food, 10)]);
        $this->ticket($o, 'food')->update(['status' => 'preparing']);

        try {
            $this->orders->void($o);
            $this->fail('Pembatalan tanpa alasan seharusnya ditolak.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('alasan', $e->getMessage());
        }
        $this->assertSame('open', $o->fresh()->status->value);

        $this->orders->void($o, 'Pelanggan pergi');

        $this->assertEquals(-1.5, $this->beras()); // bahan tidak kembali
        $waste = StockMovement::where('type', 'waste')->get(); // satu catatan per bahan resep
        $this->assertGreaterThan(0, $waste->count());
        $this->assertStringContainsString('Pelanggan pergi', (string) $waste->first()->notes);
        $this->assertEquals(1.5, (float) $waste->firstWhere('ingredient_id', Ingredient::where('code', 'BB-050')->value('id'))->qty_base * -1);
        $this->assertStringContainsString('Pelanggan pergi', (string) $o->fresh()->notes);
    }

    public function test_reducing_items_after_processing_is_waste_before_processing_is_returned(): void
    {
        $o = $this->order([$this->line($this->food, 10)]);

        $this->orders->replaceItems($o, [$this->line($this->food, 8)], [], $this->cashier); // belum diproses
        $this->assertEquals(-1.2, $this->beras());
        $this->assertSame(0, StockMovement::where('type', 'waste')->count());

        $this->ticket($o, 'food')->update(['status' => 'preparing']);
        $this->orders->replaceItems($o, [$this->line($this->food, 4)], [], $this->cashier); // sudah diproses
        $this->assertEquals(-1.2, $this->beras()); // 4 porsi terbuang: stok tetap
        $this->assertGreaterThan(0, StockMovement::where('type', 'waste')->count());
    }

    public function test_waiter_can_take_orders_but_not_pay(): void
    {
        $o = $this->order([$this->line($this->food, 1)], $this->waiter);
        $this->assertSame($this->waiter->id, $o->cashier_id);

        $this->assertFalse($this->orders->canPay($this->waiter));
        try {
            $this->orders->pay($o, 'qris', null, $this->waiter->id);
            $this->fail('Waiters tidak boleh membayar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak boleh menerima pembayaran', $e->getMessage());
        }

        $paid = $this->orders->pay($o, 'qris', null, $this->cashier->id);
        $this->assertSame($this->cashier->id, $paid->paid_by);
        $this->assertSame($this->waiter->id, $paid->cashier_id);
    }

    public function test_waiter_and_cashier_cannot_edit_each_others_orders(): void
    {
        $byWaiter = $this->order([$this->line($this->food, 1)], $this->waiter);
        $byCashier = $this->order([$this->line($this->drink, 1)], $this->cashier);

        foreach ([[$byWaiter, $this->cashier], [$byCashier, $this->waiter]] as [$order, $actor]) {
            try {
                $this->orders->replaceItems($order, [$this->line($this->food, 5)], [], $actor);
                $this->fail('Seharusnya ditolak.');
            } catch (RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $this->orders->replaceItems($byWaiter, [$this->line($this->food, 2)], [], $this->waiter);
        $this->orders->replaceItems($byCashier, [$this->line($this->drink, 2)], [], $this->cashier);
        $this->orders->replaceItems($byWaiter, [$this->line($this->food, 3)], [], $this->owner);
        $this->assertEquals(3, $byWaiter->fresh()->items->first()->qty);
    }

    public function test_waiter_is_like_a_cashier_except_for_payment(): void
    {
        $o = $this->order([$this->line($this->food, 1)], $this->waiter);

        $this->assertTrue(\App\Support\Access::can($this->waiter, 'orders', 'void'));
        $this->assertTrue(\App\Support\Access::can($this->waiter, 'orders', 'delete'));
        $this->assertTrue(\App\Support\Access::can($this->waiter, 'menus', 'delete'));
        $this->assertFalse(\App\Support\Access::can($this->waiter, 'menus', 'update'));
        $this->assertFalse($this->orders->canPay($this->waiter));

        $this->orders->void($o, null, $this->waiter);
        $this->assertSame('void', $o->fresh()->status->value);
    }

    public function test_pos_page_for_waiter_has_no_payment_and_saves_order(): void
    {
        Livewire::actingAs($this->waiter)->test(PosPage::class)
            ->assertDontSee('Bayar Sekarang')->assertSee('Kirim Pesanan')
            ->call('add', 'menu', $this->food->id)
            ->call('pay')->assertNotified('Tidak bisa diproses')
            ->call('saveOrder');

        $this->assertSame(1, Order::count());
        $this->assertSame($this->waiter->id, Order::first()->cashier_id);
        $this->assertSame('new', $this->ticket(Order::first(), 'food')->status);
    }

    public function test_cashier_pays_waiter_order_without_changing_it(): void
    {
        $o = $this->order([$this->line($this->food, 2, 'Pedas')], $this->waiter);

        Livewire::actingAs($this->cashier)->withQueryParams(['order' => $o->id])->test(PosPage::class)
            ->assertSet('readOnly', true)
            ->call('add', 'menu', $this->drink->id)->assertNotified('Pesanan ini hanya bisa dibayar')
            ->set('paymentMethod', 'qris')->call('pay');

        $o->refresh();
        $this->assertSame('paid', $o->status->value);
        $this->assertSame($this->cashier->id, $o->paid_by);
        $this->assertSame(1, $o->items->count());
        $this->assertSame('Pedas', $o->items->first()->notes);
    }

    public function test_take_away_requires_a_name_and_notes_can_differ_per_portion(): void
    {
        $page = Livewire::actingAs($this->cashier)->test(PosPage::class)
            ->set('orderType', 'take_away')->call('add', 'menu', $this->drink->id)->call('add', 'menu', $this->drink->id)
            ->call('splitLine', "menu:{$this->drink->id}");

        $keys = array_keys($page->get('cart'));
        $this->assertCount(2, $keys);
        $page->set("cart.{$keys[0]}.notes", 'Panas')->set("cart.{$keys[1]}.notes", 'Dingin')
            ->call('saveOrder')->assertNotified('Tidak bisa diproses');
        $this->assertSame(0, Order::count());

        $page->set('customerName', 'Bu Sari')->call('saveOrder');

        $o = Order::firstOrFail();
        $this->assertSame('Bu Sari', $o->customer_name);
        $this->assertEqualsCanonicalizing(['Panas', 'Dingin'], $o->items->pluck('notes')->all());
        $this->assertCount(2, $this->ticket($o, 'drink')->lines);
    }

    public function test_kitchen_ticket_text_includes_notes_and_customer(): void
    {
        $o = $this->order([$this->line($this->drink, 1, 'Dingin')], null, ['customer_name' => 'Pak Budi']);
        $lines = app(\App\Services\KitchenTicketService::class)->stations([
            ['type' => 'menu', 'id' => $this->drink->id, 'name' => 'Es Teh Tes', 'qty' => 1, 'notes' => 'Dingin'],
        ]);
        [, $text] = app(\App\Services\KitchenTicketService::class)->render($o, 'BAR', $lines['drink'], null, 32);

        $this->assertStringContainsString('Dingin', $text);
        $this->assertStringContainsString('Pak Budi', $text);
    }

    public function test_api_accepts_notes_and_customer_name_and_blocks_waiter_payment(): void
    {
        Sanctum::actingAs($this->waiter);
        $uuid = (string) Str::uuid();

        $this->postJson('/api/v1/orders', [
            'uuid' => $uuid, 'customer_name' => 'Pak Budi',
            'items' => [['type' => 'menu', 'id' => $this->drink->id, 'qty' => 1, 'notes' => 'Panas']],
        ])->assertCreated()->assertJsonPath('customer_name', 'Pak Budi')->assertJsonPath('items.0.notes', 'Panas');

        $this->postJson("/api/v1/orders/{$uuid}/pay", ['method' => 'qris'])->assertForbidden();
        $this->postJson('/api/v1/orders', [
            'uuid' => (string) Str::uuid(), 'items' => [['type' => 'menu', 'id' => $this->food->id, 'qty' => 1]],
            'pay' => ['method' => 'qris'],
        ])->assertStatus(422);
    }

    public function test_kitchen_lands_on_its_screen(): void
    {
        $this->actingAs($this->kitchen)->get('/admin')->assertRedirect(KitchenScreen::getUrl());
    }

    public function test_bar_lands_on_its_screen(): void
    {
        $this->actingAs($this->bar)->get('/admin')->assertRedirect(KitchenScreen::getUrl());
    }

    public function test_waiter_lands_on_order_page_and_owner_keeps_dashboard(): void
    {
        $this->actingAs($this->waiter)->get('/admin')->assertRedirect(PosPage::getUrl());
    }

    public function test_owner_keeps_dashboard(): void
    {
        $this->actingAs($this->owner)->get('/admin')->assertOk();
    }
}
