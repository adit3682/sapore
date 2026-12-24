<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Support\Access;
use Filament\Pages\Dashboard as BaseDashboard;

/** Dashboard dengan judul dan subjudul seperti mockup Visual Brief. */
class Dashboard extends BaseDashboard
{
    protected static ?string $navigationIcon = 'heroicon-o-home';

    /** Dapur dan Bar langsung ke layarnya, Waiters langsung ke halaman pesanan. */
    public static function landingUrl(): ?string
    {
        return match (Access::roleOf(auth()->user())) {
            Role::Kitchen, Role::Bar => KitchenScreen::getUrl(),
            Role::Waiter => PosPage::getUrl(),
            default => null,
        };
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::landingUrl() === null;
    }

    public function mount(): void
    {
        if ($url = self::landingUrl()) {
            $this->redirect($url);
        }
    }

    public function getHeading(): string
    {
        return 'Dashboard';
    }

    public function getSubheading(): ?string
    {
        $branch = auth()->user()?->branch?->name;

        return 'Ringkasan operasional hari ini • '.now()->format('d M Y').($branch ? " • {$branch}" : '');
    }
}
