<?php

namespace App\Filament\Pages;

use App\Models\Branch;
use App\Services\SettingsService;
use App\Support\Access;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Pengaturan Cetak Dapur (Owner): umum atau khusus per cabang. Daftar printer ada di Pengaturan > Printer. */
class PrintSettings extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-printer';
    protected static ?string $navigationGroup = 'Pengaturan';
    protected static ?string $navigationLabel = 'Cetak Dapur';
    protected static ?string $title = 'Cetak Dapur';
    protected static ?string $slug = 'cetak-dapur';
    protected static ?int $navigationSort = 7;
    protected static string $view = 'filament.pages.print-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'settings', 'view');
    }

    public function mount(): void
    {
        $this->loadScope('global');
    }

    public function form(Form $form): Form
    {
        $usesGlobal = fn (Get $get): bool => ($get('scope') ?? 'global') !== 'global' && empty($get('use_custom'));

        return $form->schema([
            Forms\Components\Section::make('Cakupan pengaturan')
                ->description('Atur perilaku bawaan untuk semua cabang, atau pilih cabang tertentu bila butuh pengaturan cetak dapur yang berbeda.')
                ->schema([
                    Forms\Components\Select::make('scope')->label('Berlaku untuk')->native(false)->selectablePlaceholder(false)
                        ->options(fn () => $this->scopeOptions())
                        ->default('global')
                        ->live()
                        ->afterStateUpdated(fn (?string $state) => $this->loadScope($state ?: 'global')),
                    Forms\Components\Toggle::make('use_custom')->label('Gunakan pengaturan khusus cabang ini')
                        ->helperText('Jika dimatikan, cabang ini otomatis mengikuti pengaturan umum.')
                        ->visible(fn (Get $get) => ($get('scope') ?? 'global') !== 'global')
                        ->live(),
                ])->columns(1),
            Forms\Components\Section::make('Struk dapur')
                ->description('Struk pesanan untuk dapur/bar, dicetak otomatis ke printer jaringan. Printer didaftarkan di Pengaturan > Printer.')
                ->schema([
                    Forms\Components\Toggle::make('kitchen_print')->label('Aktifkan cetak struk dapur')->live()->disabled($usesGlobal),
                    Forms\Components\Select::make('kitchen_mode')->label('Bentuk struk')->native(false)->disabled($usesGlobal)
                        ->options([
                            'combined' => 'Satu struk gabungan (makanan dan minuman)',
                            'split' => 'Dipisah: makanan ke printer makanan, minuman ke printer minuman',
                        ])
                        ->helperText('Makanan atau minuman ditentukan dari "Stasiun dapur" pada Kategori menu. Mode dipisah memakai printer berperan Dapur: makanan dan Dapur: minuman; bila hanya ada printer gabungan, keduanya ke printer itu.'),
                    Forms\Components\Select::make('kitchen_trigger')->label('Kapan dicetak ke dapur')->native(false)->disabled($usesGlobal)
                        ->options([
                            'with_receipt' => 'Ikut tercetak saat kasir mencetak struk (atau saat order dibayar lalu struk dicetak)',
                            'on_order' => 'Langsung saat order dibuat; tambahan pesanan dicetak sebagai TAMBAHAN',
                            'manual' => 'Hanya lewat tombol "Cetak ke Dapur"',
                        ]),
                    Forms\Components\Select::make('kitchen_copies')->label('Jumlah salinan per struk')->native(false)->disabled($usesGlobal)
                        ->options(['1' => '1', '2' => '2', '3' => '3']),
                    Forms\Components\Toggle::make('kitchen_notes')->label('Cantumkan catatan order di struk dapur')->disabled($usesGlobal),
                ])->columns(1),
        ])->statePath('data');
    }

    public function save(): void
    {
        abort_unless(Access::can(auth()->user(), 'settings', 'update'), 403);
        $d = $this->form->getState();
        $scope = (string) ($d['scope'] ?? 'global');
        $branchId = $this->branchIdFromScope($scope);
        $s = app(SettingsService::class);

        if ($branchId !== null && empty($d['use_custom'])) {
            $s->clearBranchKitchen($branchId);
            $this->loadScope($scope);
            Notification::make()->success()->title('Cabang dikembalikan ke pengaturan umum')->send();

            return;
        }

        $payload = [
            'kitchen_print' => ! empty($d['kitchen_print']) ? '1' : '0',
            'kitchen_mode' => ($d['kitchen_mode'] ?? 'combined') === 'split' ? 'split' : 'combined',
            'kitchen_trigger' => in_array($d['kitchen_trigger'] ?? null, ['with_receipt', 'on_order', 'manual'], true) ? $d['kitchen_trigger'] : 'with_receipt',
            'kitchen_copies' => (string) max(1, min(3, (int) ($d['kitchen_copies'] ?? 1))),
            'kitchen_notes' => ! empty($d['kitchen_notes']) ? '1' : '0',
        ];

        if ($branchId !== null) {
            $s->setBranchKitchen($branchId, $payload);
            Notification::make()->success()->title('Pengaturan cetak dapur khusus cabang disimpan')->send();

            return;
        }

        $s->setMany($payload);
        Notification::make()->success()->title('Pengaturan cetak dapur umum disimpan')->send();
    }

    /** @return array<string, string> */
    private function scopeOptions(): array
    {
        $options = ['global' => 'Umum (semua cabang tanpa pengaturan khusus)'];
        foreach (Branch::orderBy('name')->pluck('name', 'id') as $id => $name) {
            $options["branch:{$id}"] = "Cabang: {$name}";
        }

        return $options;
    }

    private function loadScope(string $scope): void
    {
        $s = app(SettingsService::class);
        $branchId = $this->branchIdFromScope($scope);
        $effectiveId = $branchId;

        $this->form->fill([
            'scope' => $branchId ? "branch:{$branchId}" : 'global',
            'use_custom' => $branchId ? $s->hasKitchenOverride($branchId) : false,
            'kitchen_print' => $s->kitchenEnabled($effectiveId),
            'kitchen_mode' => $s->kitchenMode($effectiveId),
            'kitchen_trigger' => $s->kitchenTrigger($effectiveId),
            'kitchen_copies' => (string) $s->kitchenCopies($effectiveId),
            'kitchen_notes' => $s->kitchenShowNotes($effectiveId),
        ]);
    }

    private function branchIdFromScope(string $scope): ?int
    {
        if ($scope === '' || $scope === 'global') {
            return null;
        }
        abort_unless(preg_match('/^branch:([1-9]\d*)$/', $scope, $m) === 1, 422, 'Cakupan cabang tidak valid.');
        $branchId = (int) $m[1];
        abort_unless(Branch::whereKey($branchId)->exists(), 422, 'Cabang tidak ditemukan.');

        return $branchId;
    }
}