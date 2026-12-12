<?php

namespace Tests\Feature;

use App\Filament\Widgets\OwnerSwitchAccountWidget;
use App\Models\LoginLog;
use App\Models\User;
use App\Support\Impersonation;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerImpersonationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        User::query()->update(['must_change_password' => false]);
    }

    public function test_owner_can_switch_to_staff_and_return_while_detected_as_owner(): void
    {
        $owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        $chef = User::where('email', 'chef@sapore.test')->firstOrFail();

        $this->actingAs($owner)
            ->post(route('impersonate.start', $chef))
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($chef);
        $this->assertTrue(Impersonation::isImpersonating());
        $this->assertSame($owner->id, Impersonation::owner()?->id);
        $this->assertFalse(OwnerSwitchAccountWidget::canView());

        $log = LoginLog::where('user_id', $chef->id)->latest('id')->firstOrFail();
        $this->assertSame('Alih akun oleh Owner: '.$owner->name, $log->note);

        $this->post(route('impersonate.leave'))
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($owner);
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertTrue(OwnerSwitchAccountWidget::canView());
    }

    public function test_non_owner_cannot_impersonate(): void
    {
        $manager = User::where('email', 'manager@sapore.test')->firstOrFail();
        $cashier = User::where('email', 'kasir@sapore.test')->firstOrFail();

        $this->actingAs($manager);
        $this->assertFalse(OwnerSwitchAccountWidget::canView());

        $this->post(route('impersonate.start', $cashier))
            ->assertForbidden();
    }
}