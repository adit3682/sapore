<?php

namespace Tests\Feature;

use App\Filament\Pages\PrintSettings;
use App\Filament\Resources\PrinterResource\Pages\ManagePrinters;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Menu;
use App\Models\PrintJob;
use App\Models\Printer;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PrintService;
use App\Services\SettingsService;
use App\Support\PrinterAddressGuard;
use App\Support\TcpPrinterTransport;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class PrinterSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $manager;
    private Branch $branchA;
    private Branch $branchB;
    private Menu $food;
    private Menu $drink;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        User::query()->update(['must_change_password' => false]);

        $this->owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        $this->manager = User::where('email', 'manager@sapore.test')->firstOrFail();
        $this->branchA = Branch::findOrFail($this->manager->branch_id);
        $this->branchB = Branch::create(['name' => 'Cabang Kedua', 'is_active' => true]);

        $this->food = Menu::where('code', 'MN-042')->firstOrFail();
        $drinks = Category::create(['name' => 'Minuman Uji 2', 'type' => 'menu', 'station' => 'drink']);
        $this->drink = Menu::create([
            'code' => 'MN-PS1', 'name' => 'Kopi Uji', 'category_id' => $drinks->id,
            'recipe_id' => $this->food->recipe_id, 'selling_price' => 12000, 'is_active' => true,
        ]);
    }

    public function test_guard_allows_only_private_ipv4_and_configured_ports(): void
    {
        config(['sapore.printer.allowed_ports' => range(9100, 9109), 'sapore.printer.allow_cgnat' => false]);

        foreach (['10.0.0.5', '172.16.0.1', '172.31.255.254', '192.168.1.50'] as $okIp) {
            $this->assertTrue(PrinterAddressGuard::isAllowedIp($okIp), $okIp);
            $this->assertNull(PrinterAddressGuard::validateHostInput($okIp), $okIp);
        }

        foreach (['127.0.0.1', '169.254.169.254', '0.0.0.0', '8.8.8.8', '172.15.255.255', '172.32.0.1', '224.0.0.1', '100.64.0.1'] as $badIp) {
            $this->assertFalse(PrinterAddressGuard::isAllowedIp($badIp), $badIp);
            $this->assertNotNull(PrinterAddressGuard::validateHostInput($badIp), $badIp);
        }

        foreach (['localhost', 'api.localhost', '0177.0.0.1', '127.1', '2130706433', '0x7f000001'] as $badHost) {
            $this->assertNotNull(PrinterAddressGuard::validateHostInput($badHost), $badHost);
        }

        config(['sapore.printer.allow_cgnat' => true]);
        $this->assertTrue(PrinterAddressGuard::isAllowedIp('100.64.0.1'));
        $this->assertFalse(PrinterAddressGuard::isAllowedIp('100.128.0.1'));

        $this->assertTrue(PrinterAddressGuard::isAllowedPort(9100));
        $this->assertTrue(PrinterAddressGuard::isAllowedPort(9109));
        foreach ([22, 80, 443, 3306, 6379, 9110] as $badPort) {
            $this->assertFalse(PrinterAddressGuard::isAllowedPort($badPort), "port {$badPort}");
        }
    }

    public function test_guard_blocks_dns_rebinding_mixed_records_and_unresolvable_hosts(): void
    {
        config(['sapore.printer.allowed_ports' => range(9100, 9109), 'sapore.printer.allow_cgnat' => false]);

        $ip = PrinterAddressGuard::resolveAndAssertAllowed('printer-dapur.lan', 9100, fn () => ['192.168.1.50']);
        $this->assertSame('192.168.1.50', $ip);

        try {
            PrinterAddressGuard::resolveAndAssertAllowed('mixed.lan', 9100, fn () => ['192.168.1.50', '8.8.8.8']);
            $this->fail('Mixed DNS record seharusnya ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('8.8.8.8', $e->getMessage());
        }

        $this->assertNotNull(PrinterAddressGuard::validateHostInput('evil.lan', fn () => ['169.254.169.254']));

        try {
            PrinterAddressGuard::resolveAndAssertAllowed('offline.lan', 9100, fn () => []);
            $this->fail('Hostname tanpa DNS seharusnya gagal saat kirim');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak dapat di-resolve', $e->getMessage());
        }

        try {
            PrinterAddressGuard::resolveAndAssertAllowed('192.168.1.50', 22);
            $this->fail('Port SSH seharusnya ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak diizinkan', $e->getMessage());
        }
    }

    public function test_printer_form_validates_host_port_and_manager_branch_scope(): void
    {
        Livewire::actingAs($this->owner)->test(ManagePrinters::class)
            ->callAction('create', data: [
                'branch_id' => $this->branchA->id,
                'name' => 'Metadata Probe',
                'role' => 'cashier',
                'host' => '169.254.169.254',
                'port' => '9100',
                'paper' => 80,
                'is_active' => true,
            ])
            ->assertHasActionErrors(['host']);

        Livewire::actingAs($this->owner)->test(ManagePrinters::class)
            ->callAction('create', data: [
                'branch_id' => $this->branchA->id,
                'name' => 'SSH Probe',
                'role' => 'cashier',
                'host' => '192.168.1.50',
                'port' => '22',
                'paper' => 80,
                'is_active' => true,
            ])
            ->assertHasActionErrors(['port']);

        Livewire::actingAs($this->manager)->test(ManagePrinters::class)
            ->callAction('create', data: [
                'branch_id' => $this->branchB->id,
                'name' => 'Printer Cabang Lain',
                'role' => 'cashier',
                'host' => '192.168.1.77',
                'port' => '9100',
                'paper' => 80,
                'is_active' => true,
            ])
            ->assertHasActionErrors(['branch_id']);

        Livewire::actingAs($this->owner)->test(ManagePrinters::class)
            ->callAction('create', data: [
                'branch_id' => $this->branchA->id,
                'name' => 'Printer Valid',
                'role' => 'cashier',
                'host' => '192.168.1.88',
                'port' => '9105',
                'paper' => 80,
                'is_active' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('printers', ['name' => 'Printer Valid', 'host' => '192.168.1.88', 'port' => 9105]);
    }

    public function test_send_refuses_printer_from_another_branch(): void
    {
        $spy = new class extends TcpPrinterTransport {
            public int $calls = 0;

            public function send(string $host, int $port, string $bytes, int $timeout = 3): void
            {
                $this->calls++;
            }
        };
        $this->app->instance(TcpPrinterTransport::class, $spy);

        $printerB = Printer::create([
            'branch_id' => $this->branchB->id, 'name' => 'Kasir B', 'role' => 'cashier',
            'host' => '192.168.2.50', 'port' => 9100, 'paper' => 80, 'is_active' => true,
        ]);
        $job = PrintJob::create([
            'branch_id' => $this->branchA->id, 'printer_id' => $printerB->id, 'role' => 'cashier',
            'kind' => 'test', 'title' => 'Cross branch', 'content' => 'isi', 'payload' => base64_encode('x'),
            'status' => 'pending',
        ]);

        $result = app(PrintService::class)->send($job);
        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('tidak sesuai dengan cabang', (string) $result->last_error);
        $this->assertSame(0, $spy->calls);
    }

    public function test_kitchen_print_settings_can_override_per_branch_and_reset_to_global(): void
    {
        $spy = new class extends TcpPrinterTransport {
            /** @var string[] */
            public array $hosts = [];

            public function send(string $host, int $port, string $bytes, int $timeout = 3): void
            {
                $this->hosts[] = $host;
            }
        };
        $this->app->instance(TcpPrinterTransport::class, $spy);

        $s = app(SettingsService::class);
        $s->setMany([
            'kitchen_print' => '1',
            'kitchen_mode' => 'combined',
            'kitchen_trigger' => 'with_receipt',
            'kitchen_copies' => '1',
            'kitchen_notes' => '1',
        ]);

        Livewire::actingAs($this->owner)->test(PrintSettings::class)
            ->set('data.scope', 'branch:'.$this->branchB->id)
            ->set('data.use_custom', true)
            ->set('data.kitchen_print', true)
            ->set('data.kitchen_mode', 'split')
            ->set('data.kitchen_trigger', 'on_order')
            ->set('data.kitchen_copies', '2')
            ->set('data.kitchen_notes', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('combined', $s->kitchenMode($this->branchA->id));
        $this->assertSame('with_receipt', $s->kitchenTrigger($this->branchA->id));
        $this->assertSame(1, $s->kitchenCopies($this->branchA->id));
        $this->assertTrue($s->kitchenShowNotes($this->branchA->id));

        $this->assertTrue($s->hasKitchenOverride($this->branchB->id));
        $this->assertSame('split', $s->kitchenMode($this->branchB->id));
        $this->assertSame('on_order', $s->kitchenTrigger($this->branchB->id));
        $this->assertSame(2, $s->kitchenCopies($this->branchB->id));
        $this->assertFalse($s->kitchenShowNotes($this->branchB->id));

        Printer::create(['branch_id' => $this->branchA->id, 'name' => 'All A', 'role' => 'kitchen_all', 'host' => '192.168.1.50', 'port' => 9100, 'paper' => 80, 'is_active' => true]);
        Printer::create(['branch_id' => $this->branchB->id, 'name' => 'Food B', 'role' => 'kitchen_food', 'host' => '192.168.2.51', 'port' => 9100, 'paper' => 80, 'is_active' => true]);
        Printer::create(['branch_id' => $this->branchB->id, 'name' => 'Drink B', 'role' => 'kitchen_drink', 'host' => '192.168.2.52', 'port' => 9100, 'paper' => 80, 'is_active' => true]);

        $orderA = app(OrderService::class)->create(
            ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branchA->id, 'table_label' => 'Meja 1'],
            [['type' => 'menu', 'id' => $this->food->id, 'qty' => 1], ['type' => 'menu', 'id' => $this->drink->id, 'qty' => 1]],
            $this->owner
        );
        $this->assertSame(0, PrintJob::where('order_id', $orderA->id)->count());

        $orderB = app(OrderService::class)->create(
            ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branchB->id, 'table_label' => 'Meja 2'],
            [['type' => 'menu', 'id' => $this->food->id, 'qty' => 1], ['type' => 'menu', 'id' => $this->drink->id, 'qty' => 1]],
            $this->owner
        );
        $this->assertSame(2, PrintJob::where('order_id', $orderB->id)->count());
        $this->assertSame(['192.168.2.51', '192.168.2.52'], $spy->hosts);

        // Matikan custom cabang B -> kembali mengikuti pengaturan umum
        Livewire::actingAs($this->owner)->test(PrintSettings::class)
            ->set('data.scope', 'branch:'.$this->branchB->id)
            ->set('data.use_custom', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($s->hasKitchenOverride($this->branchB->id));
        $this->assertSame('combined', $s->kitchenMode($this->branchB->id));
        $this->assertSame('with_receipt', $s->kitchenTrigger($this->branchB->id));
    }
}