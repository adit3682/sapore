<?php

namespace Tests\Feature;

use App\Filament\Pages\PosPage;
use App\Filament\Resources\PaymentAccountResource\Pages\ManagePaymentAccounts;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Support\Access;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** Rekening & QRIS: tujuan pembayaran non-tunai di kasir (web dan aplikasi). */
class PaymentAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        User::query()->update(['must_change_password' => false]);
        $this->cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();
    }

    private function account(array $v): PaymentAccount
    {
        return PaymentAccount::create($v + ['label' => 'X', 'is_active' => true, 'sort' => 0]);
    }

    public function test_for_branch_returns_active_global_and_branch_accounts_in_order(): void
    {
        $b = $this->cashier->branch_id;
        $this->account(['method' => 'qris', 'label' => 'QRIS Semua', 'image_path' => 'payment-images/q.png', 'sort' => 2]);
        $this->account(['method' => 'transfer', 'label' => 'BCA Cabang', 'account_number' => '1234567890', 'account_name' => 'PT Sapore', 'branch_id' => $b, 'sort' => 1]);
        $this->account(['method' => 'transfer', 'label' => 'Mandiri Mati', 'account_number' => '999', 'is_active' => false]);

        $labels = PaymentAccount::forBranch($b)->pluck('label')->all();
        $this->assertSame(['BCA Cabang', 'QRIS Semua'], $labels);
        $this->assertSame(['QRIS Semua'], PaymentAccount::forBranch(null)->pluck('label')->all(), 'tanpa cabang: hanya yang untuk semua cabang');
    }

    public function test_api_lists_payment_accounts_with_absolute_image_url(): void
    {
        $this->account(['method' => 'qris', 'label' => 'QRIS Toko', 'image_path' => 'payment-images/q.png', 'note' => 'Scan lalu tunjukkan bukti']);
        $this->account(['method' => 'transfer', 'label' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'PT Sapore']);
        Sanctum::actingAs($this->cashier);

        $res = $this->getJson('/api/v1/payment-accounts')->assertOk();
        $rows = collect($res->json('data'));
        $this->assertCount(2, $rows);
        $qris = $rows->firstWhere('method', 'qris');
        $this->assertMatchesRegularExpression('#^https?://[^/]+/storage/payment-images/q\.png$#', $qris['image_url']);
        $this->assertSame('Scan lalu tunjukkan bukti', $qris['note']);
        $bank = $rows->firstWhere('method', 'transfer');
        $this->assertSame('1234567890', $bank['account_number']);
        $this->assertSame('PT Sapore', $bank['account_name']);
        $this->assertNull($bank['image_url']);
    }

    public function test_api_requires_a_sales_role(): void
    {
        Sanctum::actingAs(User::where('email', 'chef@sapore.test')->firstOrFail());
        $this->getJson('/api/v1/payment-accounts')->assertForbidden();
    }

    public function test_qris_images_are_served_without_storage_link(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('payment-images/q.png', 'isi-qr');

        $this->get('/storage/payment-images/q.png')->assertOk();
    }

    public function test_access_matrix(): void
    {
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        $manager = User::where('email', 'manager@sapore.test')->firstOrFail();
        $this->assertTrue(Access::can($owner, 'payment_accounts', 'delete'));
        $this->assertTrue(Access::can($manager, 'payment_accounts', 'update'));
        $this->assertFalse(Access::can($manager, 'payment_accounts', 'delete'));
        $this->assertTrue(Access::can($this->cashier, 'payment_accounts', 'view'));
        $this->assertFalse(Access::can($this->cashier, 'payment_accounts', 'create'));
    }

    public function test_admin_page_lists_accounts(): void
    {
        $a = $this->account(['method' => 'qris', 'label' => 'QRIS Toko', 'image_path' => 'payment-images/q.png']);
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();

        Livewire::actingAs($owner)->test(ManagePaymentAccounts::class)->assertSuccessful()->assertCanSeeTableRecords([$a]);
    }

    public function test_web_cashier_shows_instructions_only_for_non_cash_methods(): void
    {
        $this->account(['method' => 'qris', 'label' => 'QRIS Toko Utama', 'image_path' => 'payment-images/q.png']);
        $this->account(['method' => 'transfer', 'label' => 'BCA Utama', 'account_number' => '1234567890', 'account_name' => 'PT Sapore']);
        $page = Livewire::actingAs($this->cashier)->test(PosPage::class);

        $page->set('paymentMethod', 'qris')->assertSee('QRIS Toko Utama')->assertDontSee('BCA Utama');
        $page->set('paymentMethod', 'transfer')->assertSee('BCA Utama')->assertSee('1234567890')->assertSee('PT Sapore');
        $page->set('paymentMethod', 'cash')->assertDontSee('QRIS Toko Utama')->assertDontSee('1234567890');
    }
}
