<?php

namespace App\Filament\Pages;

use App\Models\Branch;
use App\Services\OperatingHours;
use App\Support\Access;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Pengaturan jam operasional khusus Manager (terkunci ke cabang sendiri). */
class OperatingHoursPage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Jam Operasional';

    protected static ?string $title = 'Jam Operasional Cabang';

    protected static ?string $slug = 'jam-operasional';

    protected static ?int $navigationSort = 6;

    protected static string $view = 'filament.pages.operating-hours';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return Access::can($user, 'operating_hours', 'view') && (Access::branchScope($user) ?? 0) > 0;
    }

    public function mount(): void
    {
        $branchId = Access::branchScope(auth()->user());
        abort_unless($branchId !== null && $branchId > 0, 403);

        $this->form->fill([
            'hours' => app(OperatingHours::class)->all($branchId),
        ]);
    }

    public function branchName(): string
    {
        $branchId = Access::branchScope(auth()->user());

        return $branchId !== null && $branchId > 0 ? (Branch::find($branchId)?->name ?? '-') : '-';
    }

    /** @return array<int, array{at: string, by: string, changes: string}> */
    public function history(): array
    {
        $branchId = Access::branchScope(auth()->user());

        return $branchId !== null && $branchId > 0 ? app(OperatingHours::class)->history($branchId) : [];
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Jam operasional '.$this->branchName())
                ->description('Hari operasional dimulai saat buka dan berakhir saat buka berikutnya, sehingga order setelah tengah malam tetap masuk hari yang sama di Rekap Harian dan filter Riwayat Order. Biarkan 00:00 bila ingin hari kalender biasa. Hindari mengubah jam saat shift masih berjalan karena rentang Rekap Harian ikut menyesuaikan.')
                ->schema(collect(OperatingHours::DAYS)->map(fn ($label, $key) => Forms\Components\Grid::make(3)->schema([
                    Forms\Components\Placeholder::make("lbl_{$key}")->label('')->content($label),
                    Forms\Components\TimePicker::make("hours.{$key}.open")->label('Buka')->seconds(false)->format('H:i'),
                    Forms\Components\TimePicker::make("hours.{$key}.close")->label('Tutup')->seconds(false)->format('H:i'),
                ]))->values()->all()),
        ])->statePath('data');
    }

    public function save(): void
    {
        $user = auth()->user();
        $branchId = Access::branchScope($user);
        abort_unless(Access::can($user, 'operating_hours', 'update') && $branchId !== null && $branchId > 0, 403);

        $d = $this->form->getState();
        app(OperatingHours::class)->save($d['hours'] ?? [], $branchId, $user);

        Notification::make()->success()->title('Jam operasional disimpan')
            ->body('Berlaku untuk Rekap Harian dan filter Riwayat Order cabang ini.')->send();
    }
}
