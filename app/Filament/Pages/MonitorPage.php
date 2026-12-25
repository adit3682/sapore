<?php

namespace App\Filament\Pages;

use App\Models\AuditLog;
use App\Models\BackupRun;
use App\Models\LoginLog;
use App\Models\Order;
use App\Models\User;
use App\Services\BackupService;
use App\Services\HealthCheckService;
use App\Services\RepairService;
use App\Support\Access;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Pemantauan Super Admin: pengguna, kesehatan sistem dan perbaikan, backup, serta catatan audit. */
class MonitorPage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-eye';

    protected static ?string $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Pemantauan';

    protected static ?string $title = 'Pemantauan';

    protected static ?string $slug = 'pemantauan';

    protected static ?int $navigationSort = 80;

    protected static string $view = 'filament.pages.monitor';

    public string $tab = 'kesehatan';

    /** @var array<string, string> */
    public array $previews = [];

    public static function canAccess(): bool
    {
        return Access::isSuperAdmin(auth()->user());
    }

    private function guard(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function users(): Collection
    {
        $lastLogin = LoginLog::where('event', 'login')->selectRaw('user_id, max(created_at) as at')->groupBy('user_id')->pluck('at', 'user_id');
        $failed = LoginLog::where('event', 'failed')->where('created_at', '>=', now()->subDay())->selectRaw('email, count(*) as c')->groupBy('email')->pluck('c', 'email');
        $sessions = Schema::hasTable('sessions')
            ? DB::table('sessions')->whereNotNull('user_id')->selectRaw('user_id, max(last_activity) as at')->groupBy('user_id')->pluck('at', 'user_id')
            : collect();
        $tokens = DB::table('personal_access_tokens')->where('tokenable_type', User::class)
            ->selectRaw('tokenable_id, max(last_used_at) as at')->groupBy('tokenable_id')->pluck('at', 'tokenable_id');
        $lastOrder = Order::withTrashed()->selectRaw('cashier_id, max(created_at) as at')->groupBy('cashier_id')->pluck('at', 'cashier_id');

        return User::with('branch')->orderBy('role')->orderBy('name')->get()->map(function (User $u) use ($lastLogin, $failed, $sessions, $tokens, $lastOrder) {
            $seen = max((int) ($sessions[$u->id] ?? 0), $tokens[$u->id] ?? null ? strtotime((string) $tokens[$u->id]) : 0);

            return [
                'name' => $u->name, 'email' => $u->email,
                'role' => $u->role instanceof \BackedEnum ? $u->role->value : (string) $u->role,
                'branch' => $u->branch?->name ?? 'Pusat', 'active' => (bool) $u->is_active,
                'last_login' => $lastLogin[$u->id] ?? null,
                'last_seen' => $seen ?: null, 'online' => $seen && (time() - $seen) < 300,
                'failed_24h' => (int) ($failed[$u->email] ?? 0),
                'last_order' => $lastOrder[$u->id] ?? null,
            ];
        });
    }

    public function checks(): array
    {
        return app(HealthCheckService::class)->checks();
    }

    public function repairActions(): array
    {
        return RepairService::ACTIONS;
    }

    public function backupRuns(): Collection
    {
        return BackupRun::latest('id')->limit(15)->get();
    }

    public function localFiles(): array
    {
        return app(BackupService::class)->localFiles();
    }

    public function audit(): Collection
    {
        return AuditLog::with('user')->latest('id')->limit(20)->get();
    }

    public function runBackup(): void
    {
        $this->guard();
        $run = app(BackupService::class)->run('manual', auth()->user());
        AuditLog::record('backup_manual', ['status' => $run->status, 'file' => $run->filename]);

        $n = Notification::make()->title(match ($run->status) {
            'ok' => 'Backup selesai', 'partial' => 'Backup tersimpan di server, gagal ke Google Drive', default => 'Backup gagal',
        });
        ($run->status === 'ok' ? $n->success() : ($run->status === 'partial' ? $n->warning() : $n->danger()))
            ->body($run->error)->send();
    }

    public function previewRepair(string $key): void
    {
        $this->guard();
        $this->previews[$key] = app(RepairService::class)->preview($key);
    }

    public function runRepair(string $key): void
    {
        $this->guard();
        $result = app(RepairService::class)->run($key, auth()->id());
        unset($this->previews[$key]);
        Notification::make()->success()->title(RepairService::ACTIONS[$key])->body($result)->send();
    }

    public function download(string $name): ?BinaryFileResponse
    {
        $this->guard();
        $path = BackupService::dir().'/'.basename($name);
        if (! preg_match('/^sapore-\d{8}-\d{6}-[a-z-]+\.sbk$/', basename($name)) || ! is_file($path)) {
            Notification::make()->danger()->title('File tidak ditemukan')->send();

            return null;
        }
        AuditLog::record('backup_download', ['file' => basename($name)]);

        return response()->download($path);
    }
}
