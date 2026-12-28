<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\KitchenTicket;
use App\Models\Menu;
use App\Models\Order;
use App\Models\User;
use App\Services\DeletionService;
use App\Services\OrderService;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** API untuk aplikasi: waiters setara kasir, layar Dapur/Bar, status tiket, hapus dengan password. */
class ApiAppTest extends TestCase
{
    use RefreshDatabase;

    private Menu $food;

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
        Cache::flush();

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
    }

    private function order(User $by, array $menus = null, string $notes = null): Order
    {
        $menus ??= [$this->food];
        $lines = array_map(fn (Menu $m) => ['type' => 'menu', 'id' => $m->id, 'qty' => 1] + ($notes ? ['notes' => $notes] : []), $menus);

        return $this->orders->create(['uuid' => (string) Str::uuid()], $lines, $by);
    }

    private function spare(): Menu
    {
        $m = $this->food->replicate();
        $m->forceFill(['code' => 'MN-901', 'name' => 'Menu Cadangan'])->save();

        return $m;
    }

    public function test_waiter_sees_all_orders_like_cashier_but_cannot_edit_the_cashiers(): void
    {
        $byCashier = $this->order($this->cashier);
        Sanctum::actingAs($this->waiter);

        $this->getJson('/api/v1/orders')->assertOk()->assertJsonFragment(['uuid' => $byCashier->uuid]);
        $this->getJson("/api/v1/orders/{$byCashier->uuid}")->assertOk();
        $this->putJson("/api/v1/orders/{$byCashier->uuid}", ['items' => [['type' => 'menu', 'id' => $this->food->id, 'qty' => 3]]])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'bukan buatan Anda'));
    }

    public function test_me_reports_abilities_per_role(): void
    {
        Sanctum::actingAs($this->waiter);
        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('user.abilities.pay', false)->assertJsonPath('user.abilities.void', true)
            ->assertJsonPath('user.abilities.delete_order', true)->assertJsonPath('user.abilities.delete_menu', true)
            ->assertJsonPath('user.abilities.delete_needs_password', true)->assertJsonPath('user.abilities.kitchen_screen', false);

        Sanctum::actingAs($this->kitchen);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.abilities.kitchen_station', 'food')->assertJsonPath('user.abilities.kitchen_screen', true);

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.abilities.pay', true)->assertJsonPath('user.abilities.delete_needs_password', false)
            ->assertJsonPath('user.abilities.kitchen_station', null);
    }

    public function test_catalog_has_note_presets_and_deleted_menus_sync_as_inactive(): void
    {
        Sanctum::actingAs($this->cashier);
        $since = now()->subMinute()->toIso8601String();
        $menu = $this->spare();

        $res = $this->getJson('/api/v1/catalog')->assertOk();
        $this->assertContains('Panas', $res->json('note_presets'));
        $this->assertContains((string) $menu->id, collect($res->json('data'))->where('type', 'menu')->pluck('id')->map('strval')->all());

        app(DeletionService::class)->deleteMenu($menu, 'Salah input', $this->owner);

        $this->assertNotContains($menu->id, collect($this->getJson('/api/v1/catalog')->json('data'))->where('type', 'menu')->pluck('id')->all());
        $delta = collect($this->getJson('/api/v1/catalog?updated_since='.urlencode($since))->json('data'))->where('type', 'menu')->firstWhere('id', $menu->id);
        $this->assertNotNull($delta);
        $this->assertFalse($delta['is_active']);
    }

    public function test_kitchen_api_is_locked_to_the_stations_and_follows_the_status_flow(): void
    {
        $o = $this->order($this->waiter, [$this->food, $this->drink], 'Dingin');
        $drinkTicket = KitchenTicket::where('order_id', $o->id)->where('station', 'drink')->firstOrFail();
        $foodTicket = KitchenTicket::where('order_id', $o->id)->where('station', 'food')->firstOrFail();

        Sanctum::actingAs($this->waiter);
        $this->getJson('/api/v1/kitchen/tickets')->assertForbidden();

        Sanctum::actingAs($this->bar);
        $list = $this->getJson('/api/v1/kitchen/tickets?station=food')->assertOk(); // diabaikan: Bar terkunci
        $list->assertJsonPath('station', 'drink')->assertJsonPath('locked', true)->assertJsonCount(1, 'tickets')
            ->assertJsonPath('tickets.0.order.number', $o->number)->assertJsonPath('tickets.0.lines.0.note', 'Dingin');

        $this->postJson("/api/v1/kitchen/tickets/{$foodTicket->id}/start")->assertNotFound(); // tiket stasiun lain
        $this->postJson("/api/v1/kitchen/tickets/{$drinkTicket->id}/start")->assertOk()->assertJsonPath('ticket.status', 'preparing');
        $this->postJson("/api/v1/kitchen/tickets/{$drinkTicket->id}/start")->assertStatus(422);
        $this->postJson("/api/v1/kitchen/tickets/{$drinkTicket->id}/ready")->assertOk()->assertJsonPath('ticket.status', 'ready');
        $this->postJson("/api/v1/kitchen/tickets/{$drinkTicket->id}/served")->assertOk();
        $this->getJson('/api/v1/kitchen/tickets')->assertJsonCount(0, 'tickets');
        $this->postJson("/api/v1/kitchen/tickets/{$drinkTicket->id}/dihapus")->assertNotFound(); // aksi tak dikenal

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/kitchen/tickets?station=food')->assertJsonPath('station', 'food')->assertJsonPath('locked', false)->assertJsonCount(1, 'tickets');
    }

    public function test_changes_and_cancellation_reach_the_kitchen_api(): void
    {
        $o = $this->order($this->waiter);
        $this->orders->replaceItems($o, [['type' => 'menu', 'id' => $this->food->id, 'qty' => 2]], [], $this->waiter);

        Sanctum::actingAs($this->kitchen);
        $this->getJson('/api/v1/kitchen/tickets')->assertJsonPath('tickets.0.changes.0', '+1 '.$this->food->name);

        $this->orders->void($o, null, $this->waiter);
        $this->getJson('/api/v1/kitchen/tickets')->assertJsonPath('tickets.0.status', 'cancelled');
        $id = $this->getJson('/api/v1/kitchen/tickets')->json('tickets.0.id');
        $this->postJson("/api/v1/kitchen/tickets/{$id}/close")->assertOk();
        $this->getJson('/api/v1/kitchen/tickets')->assertJsonCount(0, 'tickets');
    }

    public function test_waiter_can_track_when_the_order_is_ready(): void
    {
        $o = $this->order($this->waiter, [$this->drink]);
        Sanctum::actingAs($this->waiter);
        $this->getJson('/api/v1/orders?kitchen_status=ready')->assertJsonCount(0);
        $this->getJson("/api/v1/orders/{$o->uuid}")->assertJsonPath('tickets.0.status', 'new');

        $ticket = KitchenTicket::where('order_id', $o->id)->firstOrFail();
        Sanctum::actingAs($this->bar);
        $this->postJson("/api/v1/kitchen/tickets/{$ticket->id}/ready")->assertOk();

        Sanctum::actingAs($this->waiter);
        $this->getJson('/api/v1/orders?kitchen_status=ready')->assertJsonCount(1)
            ->assertJsonPath('0.uuid', $o->uuid)->assertJsonPath('0.tickets.0.status', 'ready');
    }

    public function test_delete_order_through_the_api_follows_the_password_and_role_rules(): void
    {
        app(DeletionService::class)->setPassword('rahasia1');
        $open = $this->order($this->waiter);

        Sanctum::actingAs($this->waiter);
        $this->postJson("/api/v1/orders/{$open->uuid}/delete", ['reason' => 'x'])->assertStatus(422); // alasan terlalu pendek
        $this->postJson("/api/v1/orders/{$open->uuid}/delete", ['reason' => 'Salah catat', 'password' => 'salah'])->assertStatus(422)
            ->assertJsonPath('message', 'Password hapus salah.');
        $this->postJson("/api/v1/orders/{$open->uuid}/delete", ['reason' => 'Salah catat', 'password' => 'rahasia1'])->assertOk();
        $this->assertSoftDeleted('orders', ['id' => $open->id]);

        $paid = $this->orders->pay($this->order($this->cashier), 'qris', null, $this->cashier->id);
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/orders/{$paid->uuid}/delete", ['reason' => 'Salah catat', 'password' => 'rahasia1'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Owner atau Manager'));

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/orders/{$paid->uuid}/delete", ['reason' => 'Salah catat'])->assertOk();
    }

    public function test_delete_menu_through_the_api(): void
    {
        $menu = $this->spare();
        Sanctum::actingAs($this->waiter);

        $this->postJson("/api/v1/menus/{$menu->id}/delete", ['reason' => 'Salah input', 'password' => 'apa saja'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'belum diatur'));

        app(DeletionService::class)->setPassword('rahasia1');
        $this->postJson("/api/v1/menus/{$menu->id}/delete", ['reason' => 'Salah input', 'password' => 'rahasia1'])->assertOk();
        $this->assertSoftDeleted('menus', ['id' => $menu->id]);

        $this->postJson("/api/v1/menus/{$this->food->id}/delete", ['reason' => 'Coba hapus', 'password' => 'rahasia1'])
            ->assertStatus(422); // MN-042 ada di paket contoh
    }
}
