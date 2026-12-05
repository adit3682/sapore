<?php

namespace Tests\Feature;

use App\Filament\Pages\LoginActivityPage;
use App\Models\LoginLog;
use App\Models\User;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\TestCase;

class LoginLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        User::query()->update(['must_change_password' => false]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_api_login_is_logged_and_updates_last_login(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'kasir@sapore.test', 'password' => 'password', 'device_name' => 'tablet-1'])->assertOk();

        $u = $this->user('kasir@sapore.test');
        $this->assertNotNull($u->last_login_at);
        $this->assertSame('api', $u->last_login_channel);
        $log = LoginLog::where('user_id', $u->id)->firstOrFail();
        $this->assertSame('login', $log->event);
        $this->assertSame('api', $log->channel);
        $this->assertSame('tablet-1', $log->device_name);
    }

    public function test_api_failed_login_is_logged_without_touching_last_login(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'kasir@sapore.test', 'password' => 'salah', 'device_name' => 'tablet-1'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'tidakada@contoh.test', 'password' => 'x', 'device_name' => 'tablet-1'])->assertStatus(422);

        $this->assertNull($this->user('kasir@sapore.test')->last_login_at);
        $this->assertSame(2, LoginLog::where('event', 'failed')->count());
        $this->assertNull(LoginLog::where('email', 'tidakada@contoh.test')->firstOrFail()->user_id);
    }

    public function test_inactive_account_attempt_is_logged_with_note(): void
    {
        $this->user('kasir@sapore.test')->update(['is_active' => false]);
        $this->postJson('/api/v1/auth/login', ['email' => 'kasir@sapore.test', 'password' => 'password', 'device_name' => 'hp'])->assertStatus(422);

        $this->assertSame('akun nonaktif', LoginLog::where('event', 'failed')->firstOrFail()->note);
    }

    public function test_web_login_and_failure_are_logged(): void
    {
        $this->assertFalse(Auth::guard('web')->attempt(['email' => 'owner@sapore.test', 'password' => 'salah']));
        $this->assertTrue(Auth::guard('web')->attempt(['email' => 'owner@sapore.test', 'password' => 'password']));

        $owner = $this->user('owner@sapore.test');
        $this->assertSame('web', $owner->last_login_channel);
        $this->assertSame(1, LoginLog::where('event', 'failed')->where('channel', 'web')->count());
        $this->assertSame(1, LoginLog::where('event', 'login')->where('user_id', $owner->id)->count());
    }

    public function test_only_owner_can_open_the_page(): void
    {
        foreach (['manager@sapore.test', 'chef@sapore.test', 'kasir@sapore.test'] as $email) {
            $this->actingAs($this->user($email));
            $this->assertFalse(LoginActivityPage::canAccess(), $email);
        }
        $this->actingAs($this->user('owner@sapore.test'));
        $this->assertTrue(LoginActivityPage::canAccess());
    }

    public function test_page_lists_all_users(): void
    {
        $this->actingAs($this->user('owner@sapore.test'));

        Livewire::test(LoginActivityPage::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords(User::all());
    }
}
