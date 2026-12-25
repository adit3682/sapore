<?php

namespace App\Filament\Widgets;

use App\Enums\Role;
use App\Models\User;
use App\Support\Access;
use App\Support\Impersonation;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/** Halaman awal Owner: pilih akun staf (Kasir, Chef, Inventory, Manager) untuk langsung masuk. */
class OwnerSwitchAccountWidget extends Widget
{
    protected static string $view = 'filament.widgets.owner-switch-account';

    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    public string $roleFilter = 'all';

    public string $search = '';

    public static function canView(): bool
    {
        return Access::roleOf(auth()->user()) === Role::Owner && ! Impersonation::isImpersonating();
    }

    /** @return array<string, string> */
    public function roleTabs(): array
    {
        return [
            'all' => 'Semua Peran',
            ...(Access::isSuperAdmin(auth()->user()) ? [Role::Owner->value => 'Owner'] : []),
            Role::Cashier->value => 'Kasir',
            Role::Chef->value => 'Chef',
            Role::Inventory->value => 'Inventory',
            Role::Manager->value => 'Manager',
        ];
    }

    /** @return Collection<int, User> */
    public function accounts(): Collection
    {
        $needle = trim($this->search);

        return User::query()
            ->with(['branch', 'latestLoginLog'])
            ->where('is_active', true)
            ->where('id', '!=', auth()->id())
            ->when(! Access::isSuperAdmin(auth()->user()), fn ($q) => $q->where('role', '!=', Role::Owner->value))
            ->where('role', '!=', 'super_admin')
            ->when($this->roleFilter !== 'all', fn ($q) => $q->where('role', $this->roleFilter))
            ->when($needle !== '', function ($q) use ($needle) {
                $q->where(function ($sub) use ($needle) {
                    $sub->where('name', 'like', "%{$needle}%")
                        ->orWhere('email', 'like', "%{$needle}%")
                        ->orWhereHas('branch', fn ($b) => $b->where('name', 'like', "%{$needle}%"));
                });
            })
            ->orderBy('role')
            ->orderBy('name')
            ->get();
    }
}