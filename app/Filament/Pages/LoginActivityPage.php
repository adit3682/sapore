<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Models\LoginLog;
use App\Models\User;
use App\Support\Access;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Log Login (Owner): login terakhir semua user, jalur (panel web / aplikasi kasir), dan percobaan gagal. */
class LoginActivityPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-finger-print';
    protected static ?string $navigationGroup = 'Pengaturan';
    protected static ?string $navigationLabel = 'Log Login';
    protected static ?string $title = 'Log Login';
    protected static ?string $slug = 'log-login';
    protected static ?int $navigationSort = 6;
    protected static string $view = 'filament.pages.login-activity';

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'login_logs', 'view');
    }

    /** @return array{login_today: int, users_today: int, failed_24h: int, never: int} */
    public function summary(): array
    {
        $today = LoginLog::where('event', 'login')->whereDate('created_at', today());

        return [
            'login_today' => (clone $today)->count(),
            'users_today' => (clone $today)->distinct()->count('user_id'),
            'failed_24h' => LoginLog::where('event', 'failed')->where('created_at', '>=', now()->subDay())->count(),
            'never' => User::where('is_active', true)->whereNull('last_login_at')->count(),
        ];
    }

    /** Percobaan gagal 24 jam terakhir, termasuk email yang tidak dikenal. */
    public function recentFailed(): Collection
    {
        return LoginLog::where('event', 'failed')->where('created_at', '>=', now()->subDay())
            ->latest('created_at')->limit(10)->get();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                User::query()->with(['branch', 'latestLoginLog'])
                    ->when(! \App\Support\Access::isSuperAdmin(auth()->user()), fn ($q) => $q->where('role', '!=', 'super_admin'))
                    ->withCount([
                    'loginLogs as failed_24h' => fn (Builder $q) => $q->where('event', 'failed')->where('created_at', '>=', now()->subDay()),
                ])
            )
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('email')->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('latestLoginLog.password')->label('Sandi terakhir')
                    ->placeholder('-')->copyable(),
                Tables\Columns\TextColumn::make('role')->label('Peran')->badge()
                    ->formatStateUsing(fn ($state) => ucfirst($state instanceof \BackedEnum ? $state->value : (string) $state)),
                Tables\Columns\TextColumn::make('branch.name')->label('Cabang')->placeholder('Pusat'),
                Tables\Columns\TextColumn::make('last_login_at')->label('Login terakhir')
                    ->dateTime('d M Y H:i')->sortable()->placeholder('Belum pernah login')
                    ->description(fn (User $r) => $r->last_login_at?->diffForHumans()),
                Tables\Columns\TextColumn::make('last_login_channel')->label('Lewat')->badge()
                    ->formatStateUsing(fn (?string $state) => match ($state) {
                        'web' => 'Panel web', 'api' => 'Aplikasi kasir', default => '-',
                    })
                    ->color(fn (?string $state) => $state === 'api' ? 'info' : 'gray'),
                Tables\Columns\TextColumn::make('last_login_ip')->label('IP')->placeholder('-')->toggleable(),
                Tables\Columns\TextColumn::make('failed_24h')->label('Gagal 24 jam')->badge()
                    ->color(fn ($state) => (int) $state > 0 ? 'danger' : 'gray'),
                Tables\Columns\IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->defaultSort('last_login_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('role')->label('Peran')
                    ->options(collect(Role::cases())->mapWithKeys(fn (Role $r) => [$r->value => ucfirst($r->value)])->all()),
                Tables\Filters\TernaryFilter::make('login_state')->label('Pernah login')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('last_login_at'),
                        false: fn (Builder $q) => $q->whereNull('last_login_at'),
                        blank: fn (Builder $q) => $q,
                    ),
            ])
            ->actions([
                Tables\Actions\Action::make('riwayat')->label('Riwayat')->icon('heroicon-o-clock')
                    ->modalHeading(fn (User $r) => 'Riwayat login: '.$r->name)
                    ->modalContent(fn (User $r) => view('filament.pages.login-history', [
                        'logs' => LoginLog::where('user_id', $r->id)->latest('created_at')->limit(30)->get(),
                    ]))
                    ->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
            ])
            ->paginated([25, 50, 100]);
    }
}