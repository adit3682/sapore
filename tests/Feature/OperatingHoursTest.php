<?php

namespace Tests\Feature;

use App\Filament\Pages\BusinessSettings;
use App\Filament\Pages\RecapPage;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\Menu;
use App\Models\Order;
use App\Models\User;
use App\Services\DeletionService;
use App\Services\OperatingHours;
use App\Services\OrderService;
use App\Services\RecapService;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Jam operasional, filter Riwayat Order rinci, nota void di rekap, dan Waiters setara kasir. */
class OperatingHoursTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private User $owner;

    private User $waiter;

    private Menu $menu;

    private OrderService $orders;

    private OperatingHours $hours;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        User::query()->update(['must_change_password' => false]);
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
        $this->owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        $this->waiter = User::create([
            'name' => 'Waiters', 'email' => 'waiter@sapore.test', 'password' => bcrypt('password'), 'role' => 'waiter',
            'branch_id' => $this->cashier->branch_id, 'is_active' => true, 'must_change_password' => false,
        ]);
        $this->menu = Menu::where('code', 'MN-042')->firstOrFail();
        $this->orders = app(OrderService::class);
        $this->hours = app(OperatingHours::class);
        $this->actingAs($this->cashier);
    }

    private function openAt(string $time): void
    {
        $this->hours->save(collect(array_keys(OperatingHours::DAYS))->mapWithKeys(fn ($d) => [$d => ['open' => $time, 'close' => '22:00']])->all());
    }

    private function order(string $createdAt, bool $paid = false): Order
    {
        $o = $this->orders->create(['uuid' => (string) Str::uuid()], [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 1]], $this->cashier);
        if ($paid) {
            $o = $this->orders->pay($o, 'qris', null, $this->cashier->id);
        }
        Order::whereKey($o->id)->update(['created_at' => $createdAt] + ($paid ? ['paid_at' => $createdAt] : []));

        return $o->fresh();
    }

    public function test_default_hours_are_the_calendar_day(): void
    {
        [$from, $to] = $this->hours->window('2027-01-04');

        $this->assertSame('2027-01-04 00:00:00', $from->toDateTimeString());
        $this->assertSame('2027-01-05 00:00:00', $to->toDateTimeString());
        $this->assertTrue($this->hours->isDefault());
    }

    public function test_operating_day_starts_at_opening_and_ends_at_the_next_opening(): void
    {
        $this->hours->save(['mon' => ['open' => '10:00', 'close' => '23:00'], 'tue' => ['open' => '11:30', 'close' => '23:00']]);

        [$from, $to] = $this->hours->window('2027-01-04'); // Senin

        $this->assertSame('2027-01-04 10:00:00', $from->toDateTimeString());
        $this->assertSame('2027-01-05 11:30:00', $to->toDateTimeString());
        $this->assertFalse($this->hours->isDefault());
    }

    public function test_recap_follows_the_operating_day_across_midnight(): void
    {
        $this->openAt('10:00');
        $this->order('2027-01-04 12:00:00', true);
        $this->order('2027-01-05 01:30:00', true);  // lewat tengah malam: masih hari Senin
        $this->order('2027-01-05 12:00:00', true);  // hari Selasa

        $recap = app(RecapService::class);
        $branch = $this->cashier->branch_id;

        $this->assertSame(2, $recap->daily($branch, '2027-01-04')['orders']);
        $this->assertSame(1, $recap->daily($branch, '2027-01-05')['orders']);
        $this->assertStringContainsString('04/01 10:00', (string) $recap->daily($branch, '2027-01-04')['window']);
    }

    public function test_voided_notes_stay_in_the_recap_in_red_with_who_and_why(): void
    {
        $paid = $this->order(now()->toDateTimeString(), true);
        $void = $this->orders->create(['uuid' => (string) Str::uuid()], [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 2]], $this->waiter);
        $this->orders->void($void, 'Pelanggan salah pesan', $this->waiter);

        $r = app(RecapService::class)->daily($this->cashier->branch_id, today()->toDateString());

        $this->assertSame(1, $r['voided']);
        $this->assertSame($void->number, $r['voids'][0]['number']);
        $this->assertSame('Waiters', $r['voids'][0]['by']);
        $this->assertSame('Pelanggan salah pesan', $r['voids'][0]['reason']);
        $this->assertEquals(1, $r['orders']);   // order void tidak dihitung sebagai penjualan

        $text = app(RecapService::class)->text($r);
        $this->assertStringContainsString('VOID '.$void->number, $text);
        $this->assertStringContainsString('Pelanggan salah pesan', $text);

        Livewire::actingAs($this->cashier)->test(RecapPage::class)
            ->assertSee('Nota void (1)')->assertSee($void->number)->assertSee('Pelanggan salah pesan');
    }

    public function test_order_list_can_be_filtered_by_weekday_and_time_range_and_operating_day(): void
    {
        $this->openAt('10:00');
        $monNoon = $this->order('2027-01-04 12:00:00');
        $monEvening = $this->order('2027-01-04 20:00:00');
        $tueEarly = $this->order('2027-01-05 01:00:00');
        $tueNoon = $this->order('2027-01-05 12:00:00');
        $page = fn () => Livewire::actingAs($this->owner)->test(ListOrders::class);

        $page()->filterTable('detail', ['weekday' => 1, 'from' => '11:00', 'until' => '14:00'])
            ->assertCanSeeTableRecords(collect([$monNoon]))->assertCanNotSeeTableRecords(collect([$monEvening, $tueNoon, $tueEarly]));

        $page()->filterTable('detail', ['day' => '2027-01-04'])
            ->assertCanSeeTableRecords(collect([$monNoon, $monEvening, $tueEarly]))->assertCanNotSeeTableRecords(collect([$tueNoon]));

        $page()->filterTable('detail', ['from' => '22:00', 'until' => '02:00'])
            ->assertCanSeeTableRecords(collect([$tueEarly]))->assertCanNotSeeTableRecords(collect([$monNoon, $monEvening, $tueNoon]));

        $page()->filterTable('detail', ['day' => '2027-01-04', 'from' => '18:00', 'until' => '21:00'])
            ->assertCanSeeTableRecords(collect([$monEvening]))->assertCanNotSeeTableRecords(collect([$monNoon]));
    }

    private function makeBranchB(): array
    {
        $branchB = \App\Models\Branch::create(['name' => 'Cabang B', 'is_active' => true]);
        $cashierB = User::create([
            'name' => 'Kasir B', 'email' => 'kasirb@sapore.test', 'password' => bcrypt('password'), 'role' => 'cashier',
            'branch_id' => $branchB->id, 'is_active' => true, 'must_change_password' => false,
        ]);
        foreach (\App\Models\Stock::where('branch_id', $this->cashier->branch_id)->get() as $st) {
            \App\Models\Stock::updateOrCreate(
                ['ingredient_id' => $st->ingredient_id, 'branch_id' => $branchB->id],
                ['quantity' => $st->quantity]
            );
        }

        return [$branchB, $cashierB];
    }

    private function orderFor(User $actor, string $createdAt, bool $paid = false): Order
    {
        $o = $this->orders->create(['uuid' => (string) Str::uuid()], [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 1]], $actor);
        if ($paid) {
            $o = $this->orders->pay($o, 'qris', null, $actor->id);
        }
        Order::whereKey($o->id)->update(['created_at' => $createdAt] + ($paid ? ['paid_at' => $createdAt] : []));

        return $o->fresh();
    }

    public function test_only_manager_can_access_and_save_own_branch_operating_hours(): void
    {
        $manager = User::where('email', 'manager@sapore.test')->firstOrFail();

        $this->actingAs($this->owner);
        $this->assertFalse(\App\Filament\Pages\OperatingHoursPage::canAccess());
        $this->actingAs($this->cashier);
        $this->assertFalse(\App\Filament\Pages\OperatingHoursPage::canAccess());
        $this->actingAs($this->waiter);
        $this->assertFalse(\App\Filament\Pages\OperatingHoursPage::canAccess());

        $this->actingAs($manager);
        $this->assertTrue(\App\Filament\Pages\OperatingHoursPage::canAccess());

        Livewire::actingAs($manager)->test(\App\Filament\Pages\OperatingHoursPage::class)
            ->set('data.hours.mon.open', '09:30')
            ->set('data.hours.mon.close', '22:00')
            ->call('save');

        $this->assertSame('09:30', $this->hours->all($manager->branch_id)['mon']['open']);
        $this->assertSame('00:00', $this->hours->all()['mon']['open']); // global tidak ikut berubah
        $history = $this->hours->history($manager->branch_id);
        $this->assertNotEmpty($history);
        $this->assertSame($manager->name, $history[0]['by']);
    }

    public function test_business_settings_no_longer_edits_operating_hours(): void
    {
        Livewire::actingAs($this->owner)->test(BusinessSettings::class)
            ->set('data.hours.mon.open', '09:30')->set('data.hours.mon.close', '22:00')->call('save');

        $this->assertSame('00:00', $this->hours->all()['mon']['open']);
    }

    public function test_owner_all_branches_recap_and_order_filter_use_each_branch_hours(): void
    {
        $branchA = $this->cashier->branch_id;
        [$branchB, $cashierB] = $this->makeBranchB();

        $this->hours->save(['mon' => ['open' => '10:00', 'close' => '23:00'], 'tue' => ['open' => '10:00', 'close' => '23:00']], $branchA);
        $this->hours->save(['mon' => ['open' => '08:00', 'close' => '22:00'], 'tue' => ['open' => '08:00', 'close' => '22:00']], $branchB->id);

        $a1 = $this->orderFor($this->cashier, '2027-01-04 12:00:00', true);
        $a2 = $this->orderFor($this->cashier, '2027-01-05 09:00:00', true); // masih Senin di Cabang A (buka 10:00)
        $b1 = $this->orderFor($cashierB, '2027-01-04 12:00:00', true);
        $b2 = $this->orderFor($cashierB, '2027-01-05 09:00:00', true);      // sudah Selasa di Cabang B (buka 08:00)

        $recap = app(RecapService::class);
        $this->assertSame(2, $recap->daily($branchA, '2027-01-04')['orders']);
        $this->assertSame(1, $recap->daily($branchB->id, '2027-01-04')['orders']);
        $this->assertSame(1, $recap->daily($branchB->id, '2027-01-05')['orders']);

        $all = $recap->allBranches('2027-01-04', [$branchA, $branchB->id]);
        $this->assertTrue($all['is_all']);
        $this->assertSame(3, $all['orders']);
        $this->assertCount(2, $all['branches']);

        Livewire::actingAs($this->owner)->test(RecapPage::class)
            ->set('date', '2027-01-04')
            ->set('branchId', 'all')
            ->assertSee('Semua cabang')
            ->assertSee('Ringkasan per cabang')
            ->assertSee('Cabang B');

        Livewire::actingAs($this->owner)->test(ListOrders::class)
            ->filterTable('detail', ['day' => '2027-01-04'])
            ->assertCanSeeTableRecords(collect([$a1, $a2, $b1]))
            ->assertCanNotSeeTableRecords(collect([$b2]));
    }

    public function test_sales_daily_report_aligns_with_branch_operating_hours(): void
    {
        $branchA = $this->cashier->branch_id;
        [$branchB, $cashierB] = $this->makeBranchB();

        $this->hours->save(['mon' => ['open' => '10:00', 'close' => '23:00'], 'tue' => ['open' => '10:00', 'close' => '23:00']], $branchA);
        $this->hours->save(['mon' => ['open' => '08:00', 'close' => '22:00'], 'tue' => ['open' => '08:00', 'close' => '22:00']], $branchB->id);

        $this->orderFor($this->cashier, '2027-01-04 12:00:00', true);
        $this->orderFor($this->cashier, '2027-01-05 09:00:00', true); // masih Senin di Cabang A (buka 10:00)
        $this->orderFor($cashierB, '2027-01-04 12:00:00', true);
        $this->orderFor($cashierB, '2027-01-05 09:00:00', true);      // sudah Selasa di Cabang B (buka 08:00)

        $this->assertSame('2027-01-04', $this->hours->operatingDay('2027-01-05 09:00:00', $branchA));
        $this->assertSame('2027-01-05', $this->hours->operatingDay('2027-01-05 09:00:00', $branchB->id));

        $reports = app(\App\Services\ReportService::class);
        $recap = app(RecapService::class);
        $monStart = \Illuminate\Support\Carbon::parse('2027-01-04')->startOfDay();
        $monEnd = \Illuminate\Support\Carbon::parse('2027-01-04')->endOfDay();
        $tueEnd = \Illuminate\Support\Carbon::parse('2027-01-05')->endOfDay();

        $dailyA = $reports->salesDaily($monStart, $monEnd, $branchA);
        $this->assertCount(1, $dailyA['rows']);
        $this->assertSame(2, $dailyA['rows'][0]['orders']);
        $this->assertEquals($recap->daily($branchA, '2027-01-04')['net'], (float) $dailyA['rows'][0]['total']);

        $dailyB = $reports->salesDaily($monStart, $monEnd, $branchB->id);
        $this->assertCount(1, $dailyB['rows']);
        $this->assertSame(1, $dailyB['rows'][0]['orders']);
        $this->assertEquals($recap->daily($branchB->id, '2027-01-04')['net'], (float) $dailyB['rows'][0]['total']);

        $dailyAllMon = $reports->salesDaily($monStart, $monEnd, null);
        $this->assertCount(1, $dailyAllMon['rows']);
        $this->assertSame(3, $dailyAllMon['rows'][0]['orders']);
        $this->assertEquals($recap->allBranches('2027-01-04', [$branchA, $branchB->id])['net'], (float) $dailyAllMon['rows'][0]['total']);

        $dailyAllTwoDays = $reports->salesDaily($monStart, $tueEnd, null);
        $this->assertCount(2, $dailyAllTwoDays['rows']);
        $this->assertSame(3, $dailyAllTwoDays['rows'][0]['orders']);
        $this->assertSame(1, $dailyAllTwoDays['rows'][1]['orders']);
    }

    public function test_waiter_can_delete_an_unpaid_order_with_the_password(): void
    {
        $del = app(DeletionService::class);
        $del->setPassword('rahasia1');
        $o = $this->orders->create(['uuid' => (string) Str::uuid()], [['type' => 'menu', 'id' => $this->menu->id, 'qty' => 1]], $this->waiter);

        $del->deleteOrder($o, 'Salah catat', $this->waiter, 'rahasia1');

        $this->assertSoftDeleted('orders', ['id' => $o->id]);
        $this->assertFalse($del->canDeleteOrder($this->waiter, $this->orders->pay($this->order(now()->toDateTimeString()), 'qris', null, $this->cashier->id)));
    }
}
