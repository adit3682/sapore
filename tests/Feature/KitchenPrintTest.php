<?php

namespace Tests\Feature;

use App\Filament\Pages\PrintSettings;
use App\Filament\Pages\RecapPage;
use App\Filament\Resources\PrinterResource\Pages\ManagePrinters;
use App\Filament\Resources\PrintJobResource\Pages\ListPrintJobs;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\PrintJob;
use App\Models\Printer;
use App\Models\User;
use App\Services\OrderReturnService;
use App\Services\OrderService;
use App\Services\PrintService;
use App\Services\RecapService;
use App\Services\SettingsService;
use App\Support\Access;
use App\Support\EscPos;
use App\Support\ReceiptText;
use App\Support\TcpPrinterTransport;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class KitchenPrintTest extends TestCase
{
    use RefreshDatabase;

    private FakePrintTransport $fake;
    private User $cashier;
    private User $manager;
    private User $owner;
    private Menu $food;
    private Menu $drink;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        config(['sapore.tax_rate' => 10, 'sapore.service_rate' => 5]);
        User::query()->update(['must_change_password' => false]);
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
        $this->manager = User::where('email', 'manager@sapore.test')->firstOrFail();
        $this->owner = User::where('email', 'owner@sapore.test')->firstOrFail();

        $this->fake = new FakePrintTransport();
        $this->app->instance(TcpPrinterTransport::class, $this->fake);

        $this->food = Menu::where('code', 'MN-042')->firstOrFail();
        // seeder contoh hanya membuat satu menu (makanan); menu minuman dibuat di sini, dengan resep yang sama agar BOM valid
        $drinks = Category::create(['name' => 'Minuman Uji', 'type' => 'menu', 'station' => 'drink']);
        $this->drink = Menu::create([
            'code' => 'MN-T01', 'name' => 'Es Teh Uji', 'category_id' => $drinks->id,
            'recipe_id' => $this->food->recipe_id, 'selling_price' => 8000, 'is_active' => true,
        ]);

        app(SettingsService::class)->setMany(['kitchen_print' => '1', 'kitchen_mode' => 'combined', 'kitchen_trigger' => 'with_receipt']);
    }

    private function printer(string $role, string $host, int $paper = 80, bool $active = true): Printer
    {
        return Printer::create(['branch_id' => $this->cashier->branch_id, 'name' => "P {$role}", 'role' => $role,
            'host' => $host, 'port' => 9100, 'paper' => $paper, 'is_active' => $active]);
    }

    private function order(array $lines = null, array $header = []): Order
    {
        return app(OrderService::class)->create($header + ['uuid' => (string) Str::uuid(), 'table_label' => 'Meja 7'],
            $lines ?? [['type' => 'menu', 'id' => $this->food->id, 'qty' => 2], ['type' => 'menu', 'id' => $this->drink->id, 'qty' => 1]],
            $this->cashier);
    }

    private function setting(array $v): void
    {
        app(SettingsService::class)->setMany($v);
    }

    public function test_escpos_builder_is_ascii_and_fits_the_paper(): void
    {
        $e = (new EscPos(32))->init()->align('center')->bold(true)->line('SAPORÉ — Dapur')->bold(false)->lr('Total', '10.000')->feed(2)->cut();

        $this->assertStringStartsWith("\x1B\x40", $e->bytes());
        $this->assertStringEndsWith("\x1D\x56\x42\x00", $e->bytes());
        $this->assertDoesNotMatchRegularExpression('/[\x80-\xFF]/', $e->bytes());
        $this->assertStringContainsString('SAPORE - Dapur', $e->plain());
        foreach (explode("\n", rtrim($e->plain())) as $line) {
            $this->assertLessThanOrEqual(32, strlen($line));
        }
    }

    public function test_receipt_text_fits_both_paper_widths(): void
    {
        foreach ([58 => 32, 80 => 48] as $paper => $width) {
            $text = ReceiptText::format([
                'kind' => 'order', 'business' => 'SAPORÉ', 'branch' => 'Cabang Sudirman', 'address' => 'Jl. Jenderal Sudirman No. 1 Bandung', 'footer' => 'Terima kasih atas kunjungan Anda',
                'paper' => $paper, 'number' => 'ORD-1', 'date' => '20/11/2026 10:15', 'cashier' => 'Rina', 'table' => '07', 'order_type' => 'Dine In',
                'lines' => [['name' => 'Nasi Goreng Special Dengan Telur Mata Sapi Ekstra Pedas', 'qty' => '3', 'unit_price' => '40000.00', 'line_total' => '120000.00']],
                'subtotal' => '120000.00', 'tax_rate' => '10', 'tax' => '12000.00', 'service_rate' => '5', 'service' => '6000.00', 'total' => '138000.00',
                'payment_method' => 'Tunai', 'amount_paid' => '150000.00', 'change' => '12000.00', 'refunded_total' => '0',
            ]);
            foreach (explode("\n", $text) as $line) {
                $this->assertLessThanOrEqual($width, strlen($line), "\"{$line}\" ({$paper} mm)");
            }
            $this->assertStringContainsString('138.000', $text);
        }
    }

    public function test_combined_mode_prints_one_ticket_with_everything(): void
    {
        $this->printer('kitchen_all', '192.168.1.50');
        $order = $this->order();

        $jobs = app(PrintService::class)->kitchen($order, 'receipt', $this->manager);

        $this->assertCount(1, $jobs);
        $job = $jobs->first()->fresh();
        $this->assertSame('done', $job->status);
        $this->assertStringContainsString("2x {$this->food->name}", $job->content);
        $this->assertStringContainsString("1x {$this->drink->name}", $job->content);
        $this->assertStringContainsString($order->number, $job->content);
        $this->assertStringContainsString('MEJA 7', $job->content);
        $this->assertSame(['192.168.1.50'], array_column($this->fake->sent, 'host'));
    }

    public function test_split_mode_sends_food_and_drinks_to_their_own_printers(): void
    {
        $this->setting(['kitchen_mode' => 'split']);
        $this->printer('kitchen_food', '192.168.1.51');
        $this->printer('kitchen_drink', '192.168.1.52');

        $jobs = app(PrintService::class)->kitchen($this->order(), 'receipt');

        $this->assertCount(2, $jobs);
        $food = $jobs->first(fn ($j) => str_starts_with($j->title, 'DAPUR'))->fresh();
        $drink = $jobs->first(fn ($j) => str_starts_with($j->title, 'MINUMAN'))->fresh();
        $this->assertStringContainsString($this->food->name, $food->content);
        $this->assertStringNotContainsString($this->drink->name, $food->content);
        $this->assertStringContainsString($this->drink->name, $drink->content);
        $this->assertSame(['192.168.1.51', '192.168.1.52'], array_column($this->fake->sent, 'host'));
    }

    public function test_split_mode_falls_back_to_the_combined_printer(): void
    {
        $this->setting(['kitchen_mode' => 'split']);
        $this->printer('kitchen_all', '192.168.1.50');

        $jobs = app(PrintService::class)->kitchen($this->order(), 'receipt');

        $this->assertCount(2, $jobs);
        $this->assertSame(['192.168.1.50', '192.168.1.50'], array_column($this->fake->sent, 'host'));
    }

    public function test_package_components_follow_their_category_station(): void
    {
        $this->setting(['kitchen_mode' => 'split']);
        $this->printer('kitchen_food', '192.168.1.51');
        $this->printer('kitchen_drink', '192.168.1.52');
        $package = Package::create(['code' => 'PK-T9', 'name' => 'Paket Uji', 'selling_price' => 90000, 'is_active' => true]);
        PackageItem::create(['package_id' => $package->id, 'menu_id' => $this->food->id, 'qty' => 2]);
        PackageItem::create(['package_id' => $package->id, 'menu_id' => $this->drink->id, 'qty' => 1]);
        $order = $this->order([['type' => 'package', 'id' => $package->id, 'qty' => 3]]);

        $jobs = app(PrintService::class)->kitchen($order, 'receipt');

        $food = $jobs->first(fn ($j) => str_starts_with($j->title, 'DAPUR'));
        $drink = $jobs->first(fn ($j) => str_starts_with($j->title, 'MINUMAN'));
        $this->assertStringContainsString('PAKET 3x Paket Uji', $food->content);
        $this->assertStringContainsString("6x {$this->food->name}", $food->content);
        $this->assertStringContainsString("3x {$this->drink->name}", $drink->content);
    }

    public function test_triggers_gate_printing_and_manual_is_marked_as_reprint(): void
    {
        $this->printer('kitchen_all', '192.168.1.50');
        $order = $this->order();
        $print = app(PrintService::class);

        $this->assertCount(0, $print->kitchen($order, 'order'), 'mode with_receipt: tidak saat order dibuat');
        $this->assertCount(1, $print->kitchen($order, 'receipt'));
        $this->assertCount(0, $print->kitchen($order, 'receipt'), 'cetak ulang struk kasir tidak mengulang dapur');
        $again = $print->kitchen($order, 'manual');
        $this->assertCount(1, $again);
        $this->assertStringContainsString('CETAK ULANG', $again->first()->content);

        $this->setting(['kitchen_print' => '0']);
        $this->assertCount(0, $print->kitchen($order, 'manual'));
    }

    public function test_on_order_trigger_prints_at_creation_and_only_additions_later(): void
    {
        $this->setting(['kitchen_trigger' => 'on_order']);
        $this->printer('kitchen_all', '192.168.1.50');
        $service = app(OrderService::class);

        $order = $this->order([['type' => 'menu', 'id' => $this->food->id, 'qty' => 1]]);
        $this->assertSame(1, PrintJob::where('order_id', $order->id)->count());
        $this->assertSame('done', PrintJob::first()->status);

        $service->replaceItems($order, [
            ['type' => 'menu', 'id' => $this->food->id, 'qty' => 3],
            ['type' => 'menu', 'id' => $this->drink->id, 'qty' => 1],
        ]);

        $extra = PrintJob::where('order_id', $order->id)->latest('id')->first();
        $this->assertStringContainsString('TAMBAHAN', $extra->content);
        $this->assertStringContainsString("2x {$this->food->name}", $extra->content);
        $this->assertStringContainsString("1x {$this->drink->name}", $extra->content);
        $this->assertStringNotContainsString("3x {$this->food->name}", $extra->content);
        $this->assertSame(2, PrintJob::where('order_id', $order->id)->count());
    }

    public function test_on_order_trigger_prints_reduction_and_void_tickets(): void
    {
        $this->setting(['kitchen_trigger' => 'on_order']);
        $this->printer('kitchen_all', '192.168.1.50');
        $service = app(OrderService::class);

        $order = $this->order([
            ['type' => 'menu', 'id' => $this->food->id, 'qty' => 3],
            ['type' => 'menu', 'id' => $this->drink->id, 'qty' => 2],
        ]);
        $service->replaceItems($order, [
            ['type' => 'menu', 'id' => $this->food->id, 'qty' => 1],
        ], [], reductionMode: 'waste', reductionReason: 'Sudah dimasak');

        $reduction = PrintJob::where('order_id', $order->id)->latest('id')->first();
        $this->assertStringContainsString('BATAL (WASTE)', $reduction->content);
        $this->assertStringContainsString("2x {$this->food->name}", $reduction->content);
        $this->assertStringContainsString("2x {$this->drink->name}", $reduction->content);

        $service->void($order->fresh(), reason: 'Tamu batal', mode: 'restock');
        $cancel = PrintJob::where('order_id', $order->id)->latest('id')->first();
        $this->assertStringContainsString('BATAL ORDER', $cancel->content);
        $this->assertStringContainsString("1x {$this->food->name}", $cancel->content);
    }

    public function test_failed_job_is_recorded_and_can_be_retried(): void
    {
        $printer = $this->printer('kitchen_all', '192.168.1.50');
        $this->fake->failWith = 'Tidak bisa terhubung (putus)';
        $job = app(PrintService::class)->kitchen($this->order(), 'receipt')->first()->fresh();

        $this->assertSame('failed', $job->status);
        $this->assertStringContainsString('putus', $job->last_error);
        $this->assertSame(1, $job->attempts);

        $this->fake->failWith = null;
        $job = app(PrintService::class)->send($job);
        $this->assertSame('done', $job->status);
        $this->assertSame(2, $job->attempts);
        $this->assertNull($job->last_error);
        $this->assertSame($printer->id, $job->printer_id);
        $this->assertSame('done', app(PrintService::class)->send($job)->status);
        $this->assertCount(1, $this->fake->sent, 'job yang sudah tercetak tidak dikirim lagi');
    }

    public function test_missing_printer_never_breaks_order_creation(): void
    {
        $this->setting(['kitchen_trigger' => 'on_order']); // tanpa printer sama sekali
        $order = $this->order();

        $this->assertSame('open', $order->status->value);
        $job = PrintJob::firstOrFail();
        $this->assertSame('failed', $job->status);
        $this->assertStringContainsString('Belum ada printer', $job->last_error);

        $this->printer('kitchen_all', '192.168.1.50'); // printer menyusul: kirim ulang menemukannya lewat peran
        $this->assertSame('done', app(PrintService::class)->send($job)->status);
    }

    public function test_api_print_kitchen_endpoint(): void
    {
        $this->printer('kitchen_all', '192.168.1.50');
        Sanctum::actingAs($this->cashier);
        $uuid = (string) Str::uuid();
        $this->postJson('/api/v1/orders', ['uuid' => $uuid, 'items' => [['type' => 'menu', 'id' => $this->food->id, 'qty' => 1]]])->assertCreated();

        $this->postJson("/api/v1/orders/{$uuid}/print-kitchen?trigger=receipt")->assertOk()->assertJsonPath('printed', true);
        $this->postJson("/api/v1/orders/{$uuid}/print-kitchen?trigger=receipt")->assertOk()->assertJsonPath('printed', false);
        $this->postJson("/api/v1/orders/{$uuid}/print-kitchen")->assertOk()->assertJsonPath('printed', true);

        $this->setting(['kitchen_trigger' => 'manual']);
        $other = (string) Str::uuid();
        $this->postJson('/api/v1/orders', ['uuid' => $other, 'items' => [['type' => 'menu', 'id' => $this->food->id, 'qty' => 1]]])->assertCreated();
        $this->postJson("/api/v1/orders/{$other}/print-kitchen?trigger=receipt")->assertOk()->assertJsonPath('printed', false);
    }

    public function test_receipt_goes_to_the_cashier_printer(): void
    {
        $order = app(OrderService::class)->pay($this->order(), 'cash', '9999999', $this->cashier->id);
        $this->assertNull(app(PrintService::class)->receipt($order), 'tanpa printer kasir');

        $this->printer('cashier', '192.168.1.60', 58);
        $job = app(PrintService::class)->receipt($order)->fresh();

        $this->assertSame('receipt', $job->kind);
        $this->assertSame('done', $job->status);
        $this->assertStringContainsString('TOTAL', $job->content);
        foreach (explode("\n", $job->content) as $line) {
            $this->assertLessThanOrEqual(32, strlen($line), 'mengikuti lebar kertas printer kasir (58 mm)');
        }
        $this->assertSame('192.168.1.60', $this->fake->sent[0]['host']);
    }

    public function test_daily_recap_numbers_and_text(): void
    {
        $service = app(OrderService::class);
        $cashOrder = $service->pay($this->order([['type' => 'menu', 'id' => $this->food->id, 'qty' => 2]]), 'cash', '9999999', $this->cashier->id);
        $service->pay($this->order([['type' => 'menu', 'id' => $this->food->id, 'qty' => 1]]), 'qris', null, $this->cashier->id);
        $item = $cashOrder->items->first();
        app(OrderReturnService::class)->create($cashOrder, [
            'uuid' => (string) Str::uuid(), 'items' => [['order_item_id' => $item->id, 'qty' => 1]], 'mode' => 'waste', 'reason' => 'Salah pesan',
        ], $this->manager);
        $this->order(); // masih Open: dihitung di "belum dibayar"

        $r = app(RecapService::class)->daily($this->cashier->branch_id, today()->toDateString());

        $this->assertSame(2, $r['orders']);
        $this->assertEqualsWithDelta(138000, $r['gross'], 0.5);
        $this->assertEqualsWithDelta(46000, $r['returns_total'], 0.5);
        $this->assertEqualsWithDelta(92000, $r['net'], 0.5);
        $this->assertEqualsWithDelta(46000, $r['cash_expected'], 0.5);
        $this->assertCount(2, $r['by_method']);
        $this->assertSame(1, $r['open']);
        $this->assertSame($this->food->name, $r['items'][0]['name']);

        foreach ([32, 48] as $width) {
            $text = app(RecapService::class)->text($r, $width);
            $this->assertStringContainsString('TOTAL BERSIH', $text);
            foreach (explode("\n", $text) as $line) {
                $this->assertLessThanOrEqual($width, strlen($line), $line);
            }
        }

        $this->assertNull(app(PrintService::class)->recap($this->cashier->branch_id, today()->toDateString()));
        $this->printer('cashier', '192.168.1.60');
        $this->assertSame('done', app(PrintService::class)->recap($this->cashier->branch_id, today()->toDateString())->fresh()->status);
    }

    public function test_admin_pages_and_access(): void
    {
        $this->assertTrue(Access::can($this->cashier, 'print_jobs', 'update'));
        $this->assertFalse(Access::can($this->cashier, 'printers', 'create'));
        $this->assertTrue(Access::can($this->manager, 'printers', 'update'));
        $this->assertFalse(Access::can($this->manager, 'printers', 'delete'));
        $this->assertTrue(Access::can($this->cashier, 'recap', 'view'));

        Livewire::actingAs($this->owner)->test(PrintSettings::class)
            ->set('data.kitchen_print', true)->set('data.kitchen_mode', 'split')
            ->set('data.kitchen_trigger', 'manual')->set('data.kitchen_copies', '2')->set('data.kitchen_notes', false)
            ->call('save')->assertHasNoErrors();
        $s = app(SettingsService::class);
        $this->assertSame('split', $s->kitchenMode());
        $this->assertSame('manual', $s->kitchenTrigger());
        $this->assertSame(2, $s->kitchenCopies());
        $this->assertFalse($s->kitchenShowNotes());

        $printer = $this->printer('cashier', '192.168.1.60');
        Livewire::actingAs($this->owner)->test(ManagePrinters::class)
            ->assertCanSeeTableRecords([$printer])->callTableAction('test', $printer);
        $this->assertCount(1, $this->fake->sent);

        $failed = PrintJob::create(['branch_id' => $this->cashier->branch_id, 'role' => 'cashier', 'kind' => 'receipt', 'title' => 'Struk X',
            'content' => 'isi', 'payload' => base64_encode('x'), 'status' => 'failed', 'last_error' => 'putus']);
        Livewire::actingAs($this->cashier)->test(ListPrintJobs::class)
            ->assertCanSeeTableRecords([$failed])->callTableAction('retry', $failed);
        $this->assertSame('done', $failed->fresh()->status);

        Livewire::actingAs($this->owner)->test(RecapPage::class)->assertSuccessful();
    }
}

/** Pengganti soket: mencatat byte yang akan dikirim, atau gagal sesuai perintah test. */
class FakePrintTransport extends TcpPrinterTransport
{
    /** @var array<int, array{host: string, port: int, bytes: string}> */
    public array $sent = [];
    public ?string $failWith = null;

    public function send(string $host, int $port, string $bytes, int $timeout = 3): void
    {
        if ($this->failWith !== null) {
            throw new RuntimeException($this->failWith);
        }
        $this->sent[] = ['host' => $host, 'port' => $port, 'bytes' => $bytes];
    }
}
