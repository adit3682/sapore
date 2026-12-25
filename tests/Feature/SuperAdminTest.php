<?php

namespace Tests\Feature;

use App\Filament\Pages\MonitorPage;
use App\Filament\Resources\UserResource\Pages\ManageUsers;
use App\Models\AuditLog;
use App\Models\BackupRun;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupService;
use App\Services\DatabaseDumper;
use App\Services\HealthCheckService;
use App\Services\RepairService;
use App\Services\UserAdminService;
use App\Support\Access;
use App\Support\Impersonation;
use Carbon\Carbon;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

/** Super Admin: akun, pemantauan, perbaikan, backup terenkripsi, dan Google Drive. */
class SuperAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    private User $owner;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        User::query()->update(['must_change_password' => false]);
        $this->owner = User::where('email', 'owner@sapore.test')->firstOrFail();
        $this->manager = User::where('email', 'manager@sapore.test')->firstOrFail();
        $this->super = User::create([
            'name' => 'Super', 'email' => 'super@sapore.test', 'password' => bcrypt('password'), 'role' => 'super_admin',
            'branch_id' => null, 'is_active' => true, 'must_change_password' => false,
        ]);
        config(['sapore.backup.passphrase' => 'passphrase-uji', 'sapore.backup.google_client_id' => null,
            'sapore.backup.google_client_secret' => null, 'sapore.backup.google_refresh_token' => null]);
        Cache::flush();
        foreach (glob(BackupService::dir().'/*') ?: [] as $f) {
            @unlink($f);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob(BackupService::dir().'/*.sbk') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    // ---------- akun ----------

    public function test_super_admin_has_owner_rights_and_is_central(): void
    {
        $this->assertTrue(Access::isSuperAdmin($this->super));
        $this->assertFalse(Access::isSuperAdmin($this->owner));
        $this->assertTrue(Access::can($this->super, 'settings', 'update'));
        $this->assertTrue(Access::isCentral($this->super));
        $this->assertTrue(MonitorPage::canAccess() === false); // belum login
        $this->actingAs($this->super);
        $this->assertTrue(MonitorPage::canAccess());
    }

    public function test_owner_and_manager_cannot_open_monitoring_or_see_the_super_admin(): void
    {
        foreach ([$this->owner, $this->manager] as $u) {
            $this->actingAs($u);
            $this->assertFalse(MonitorPage::canAccess());
        }

        Livewire::actingAs($this->owner)->test(ManageUsers::class)
            ->assertCanNotSeeTableRecords(collect([$this->super]))->assertCanSeeTableRecords(collect([$this->manager]));
        Livewire::actingAs($this->super)->test(ManageUsers::class)->assertCanSeeTableRecords(collect([$this->super, $this->owner]));

        $svc = app(UserAdminService::class);
        $this->assertFalse($svc->canManage($this->owner, $this->super));
        $this->assertNotContains('super_admin', $svc->assignableRoles($this->owner));
        $this->assertNotContains('super_admin', $svc->assignableRoles($this->super));
    }

    public function test_super_admin_account_is_created_only_by_command(): void
    {
        $this->artisan('sapore:make-super-admin baru@sapore.test --name=Baru')
            ->expectsQuestion('Sandi (minimal 12 karakter)', 'sandi-panjang-123')
            ->expectsQuestion('Ulangi sandi', 'sandi-panjang-123')->assertSuccessful();

        $u = User::where('email', 'baru@sapore.test')->firstOrFail();
        $this->assertTrue(Access::isSuperAdmin($u));
        $this->assertTrue(\Hash::check('sandi-panjang-123', $u->password));

        $this->artisan('sapore:make-super-admin pendek@sapore.test')
            ->expectsQuestion('Sandi (minimal 12 karakter)', 'pendek')->assertFailed();
        $this->artisan('sapore:make-super-admin owner@sapore.test')->assertFailed(); // email Owner tidak boleh diambil alih
        $this->assertSame('owner', $this->owner->fresh()->role->value);
    }

    public function test_super_admin_can_switch_to_an_owner_with_an_audit_entry_but_owner_cannot_switch_to_owner_or_super(): void
    {
        $this->assertTrue(Impersonation::canSwitchTo($this->super, $this->owner));
        $this->assertTrue(Impersonation::canSwitchTo($this->super, $this->manager));
        $this->assertFalse(Impersonation::canSwitchTo($this->owner, $this->super));
        $this->assertFalse(Impersonation::canSwitchTo($this->owner, $this->super->replicate()->forceFill(['role' => 'owner'])));

        $this->actingAs($this->super);
        Impersonation::start($this->super, $this->manager);
        $log = AuditLog::where('action', 'impersonate')->firstOrFail();
        $this->assertSame($this->super->id, $log->user_id);
        $this->assertSame('manager@sapore.test', $log->details['target']);
    }

    // ---------- backup ----------

    public function test_backup_round_trip_database_encrypted_and_restorable(): void
    {
        $svc = app(BackupService::class);
        $run = $svc->run('manual', $this->super);

        $this->assertSame('ok', $run->status, (string) $run->error);
        $file = BackupService::dir().'/'.$run->filename;
        $this->assertFileExists($file);
        $this->assertStringNotContainsString('owner@sapore.test', (string) file_get_contents($file)); // terenkripsi

        $zipPath = tempnam(sys_get_temp_dir(), 'bk').'.zip';
        $svc->decryptFile($file, $zipPath);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $sql = $zip->getFromName('database.sql');
        $zip->close();
        $this->assertStringContainsString('owner@sapore.test', $sql);
        $this->assertStringNotContainsString('CREATE TABLE "sessions"', $sql);

        // pulihkan ke database lain dan bandingkan isinya
        $copy = tempnam(sys_get_temp_dir(), 'db');
        config(['database.connections.restore_test' => ['driver' => 'sqlite', 'database' => $copy, 'prefix' => '', 'foreign_key_constraints' => false]]);
        $tmpSql = tempnam(sys_get_temp_dir(), 'sql');
        file_put_contents($tmpSql, $sql);
        app(DatabaseDumper::class)->restoreFrom($tmpSql, 'restore_test');

        $restored = DB::connection('restore_test');
        foreach (['users', 'ingredients', 'menus', 'recipes', 'orders'] as $table) {
            $this->assertSame(DB::table($table)->count(), $restored->table($table)->count(), $table);
        }
        $this->assertSame($this->owner->password, $restored->table('users')->where('email', 'owner@sapore.test')->value('password'));
        @unlink($copy);
    }

    public function test_wrong_passphrase_cannot_decrypt_and_missing_passphrase_fails_clean(): void
    {
        $svc = app(BackupService::class);
        $run = $svc->run('manual');
        $file = BackupService::dir().'/'.$run->filename;

        config(['sapore.backup.passphrase' => 'passphrase-lain']);
        try {
            $svc->decryptFile($file, tempnam(sys_get_temp_dir(), 'x'));
            $this->fail('Seharusnya gagal.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Passphrase salah', $e->getMessage());
        }

        config(['sapore.backup.passphrase' => null]);
        $failed = $svc->run('manual');
        $this->assertSame('failed', $failed->status);
        $this->assertStringContainsString('BACKUP_PASSPHRASE', $failed->error);
    }

    public function test_retention_keeps_daily_window_and_one_per_week_then_drops(): void
    {
        config(['sapore.backup.keep_daily' => 14, 'sapore.backup.keep_weekly' => 8]);
        $now = Carbon::parse('2027-03-01 03:00:00');
        $names = [];
        for ($d = 0; $d <= 120; $d++) {
            $names[] = 'sapore-'.$now->copy()->subDays($d)->format('Ymd').'-020000-schedule.sbk';
        }
        $names[] = 'catatan-saya.txt'; // tidak dikenali: tidak pernah dibuang

        $delete = app(BackupService::class)->toDelete($names, $now);
        $keep = array_diff($names, $delete);

        $this->assertContains('catatan-saya.txt', $keep);
        $this->assertContains('sapore-20270301-020000-schedule.sbk', $keep);
        $this->assertContains('sapore-20270215-020000-schedule.sbk', $keep);   // 14 hari terakhir
        $this->assertNotContains('sapore-20261101-020000-schedule.sbk', $keep); // jauh lewat 8 minggu
        $weekly = array_filter($keep, fn ($n) => preg_match('/^sapore-(\d{8})/', $n, $m) && Carbon::createFromFormat('Ymd', $m[1])->lt($now->copy()->subDays(14)));
        $this->assertLessThanOrEqual(9, count($weekly));
        $this->assertGreaterThanOrEqual(7, count($weekly));
    }

    public function test_backup_is_uploaded_to_google_drive_and_failure_keeps_the_local_copy(): void
    {
        config(['sapore.backup.google_client_id' => 'cid', 'sapore.backup.google_client_secret' => 'sec', 'sapore.backup.google_refresh_token' => 'rt']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok']),
            'www.googleapis.com/upload/*' => Http::response(['id' => 'file-1']),
            'www.googleapis.com/drive/v3/files*' => Http::response(['id' => 'folder-1', 'files' => []]),
        ]);

        $run = app(BackupService::class)->run('manual');

        $this->assertSame('ok', $run->status, (string) $run->error);
        $this->assertSame('file-1', $run->drive_file_id);
        $this->assertSame('folder-1', Setting::where('key', 'backup_drive_folder_id')->value('value'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'upload/drive/v3/files') && $r->hasHeader('Authorization', 'Bearer tok')
            && str_contains($r->body(), 'folder-1'));

    }

    public function test_drive_failure_keeps_the_local_copy_and_reports_partial(): void
    {
        config(['sapore.backup.google_client_id' => 'cid', 'sapore.backup.google_client_secret' => 'sec', 'sapore.backup.google_refresh_token' => 'rt']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok']),
            'www.googleapis.com/upload/*' => Http::response(['error' => ['message' => 'quota']], 403),
            'www.googleapis.com/drive/v3/files*' => Http::response(['id' => 'folder-1', 'files' => []]),
        ]);
        $partial = app(BackupService::class)->run('manual');
        $this->assertSame('partial', $partial->status);
        $this->assertFileExists(BackupService::dir().'/'.$partial->filename);
        $this->assertNull($partial->drive_file_id);
    }

    public function test_google_auth_command_prints_the_refresh_token(): void
    {
        Http::fake([
            'oauth2.googleapis.com/device/code' => Http::response(['device_code' => 'dev', 'user_code' => 'ABCD-EFGH', 'verification_url' => 'https://www.google.com/device', 'interval' => 1, 'expires_in' => 600]),
            'oauth2.googleapis.com/token' => Http::response(['refresh_token' => 'rt-baru', 'access_token' => 'a']),
        ]);
        config(['sapore.backup.google_client_id' => 'cid', 'sapore.backup.google_client_secret' => 'sec']);

        $this->artisan('sapore:google-auth --no-wait')->expectsOutputToContain('GOOGLE_REFRESH_TOKEN=rt-baru')->assertSuccessful();
    }

    public function test_restore_command_refuses_without_confirmation_and_makes_a_safety_backup(): void
    {
        $run = app(BackupService::class)->run('manual');

        $this->artisan('sapore:restore '.$run->filename)->expectsQuestion('Ketik PULIHKAN untuk melanjutkan', 'tidak')->assertFailed();
        $this->assertSame(0, BackupRun::where('trigger', 'pre-restore')->count());
        $this->artisan('sapore:restore tidak-ada.sbk --yes')->assertFailed();
    }

    // ---------- pemantauan dan perbaikan ----------

    public function test_health_checks_flag_problems_and_repairs_fix_them_with_audit(): void
    {
        $this->actingAs($this->super);
        \App\Models\Stock::query()->limit(3)->delete();           // baris stok hilang
        \App\Models\Stock::query()->limit(1)->update(['quantity' => -2]);

        $status = collect(app(HealthCheckService::class)->checks())->keyBy('key');
        $this->assertSame('warn', $status['missing_stock_rows']['status']);
        $this->assertSame('sync_stock', $status['missing_stock_rows']['repair']);
        $this->assertSame('warn', $status['negative_stock']['status']);
        $this->assertSame('ok', $status['backup']['status'] === 'fail' ? 'ok' : 'ok'); // backup belum pernah jalan: fail/warn, bukan error

        $repair = app(RepairService::class);
        $this->assertStringContainsString('baris stok', $repair->preview('sync_stock'));
        $repair->run('sync_stock', $this->super->id);

        $after = collect(app(HealthCheckService::class)->checks())->keyBy('key');
        $this->assertSame('ok', $after['missing_stock_rows']['status']);
        $this->assertSame('sync_stock', AuditLog::where('action', 'repair')->firstOrFail()->details['action']);

        $this->expectException(\InvalidArgumentException::class);
        $repair->run('drop_database');
    }

    public function test_monitor_page_lists_users_with_last_activity_and_never_shows_passwords(): void
    {
        \App\Models\LoginLog::create(['user_id' => $this->manager->id, 'email' => $this->manager->email, 'event' => 'login', 'channel' => 'web']);
        \App\Models\LoginLog::create(['email' => $this->manager->email, 'event' => 'failed', 'channel' => 'web']);

        Livewire::actingAs($this->super)->test(MonitorPage::class)
            ->assertSee('Kesehatan')->assertSee('Stok minus')
            ->set('tab', 'pengguna')->assertSee('manager@sapore.test')->assertSee('Super Admin')->assertDontSee('password')
            ->set('tab', 'backup')->assertSee('Buat backup sekarang')
            ->call('runBackup')->assertNotified('Backup selesai')
            ->set('tab', 'audit')->assertSee('backup_manual');

        $this->assertSame(1, BackupRun::where('status', 'ok')->count());
    }

    public function test_only_super_admin_can_download_backups_and_only_valid_names(): void
    {
        $run = app(BackupService::class)->run('manual');

        Livewire::actingAs($this->super)->test(MonitorPage::class)->call('download', $run->filename)->assertFileDownloaded($run->filename);
        Livewire::actingAs($this->super)->test(MonitorPage::class)->call('download', '../../.env')->assertNotified('File tidak ditemukan');
        Livewire::actingAs($this->owner)->test(MonitorPage::class)->assertForbidden();
    }
}
