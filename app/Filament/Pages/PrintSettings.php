<?php

namespace App\Filament\Pages;

use App\Services\SettingsService;
use App\Support\Access;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Pengaturan Cetak Dapur (Owner): mode struk dapur, kapan tercetak, jumlah salinan. Daftar printer ada di Pengaturan > Printer. */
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
        $s = app(SettingsService::class);
        $this->form->fill([
            'kitchen_print' => $s->kitchenEnabled(),
            'kitchen_mode' => $s->kitchenMode(),
            'kitchen_trigger' => $s->kitchenTrigger(),
            'kitchen_copies' => (string) $s->kitchenCopies(),
            'kitchen_notes' => $s->kitchenShowNotes(),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Struk dapur')
                ->description('Struk pesanan untuk dapur/bar, dicetak otomatis ke printer jaringan. Printer didaftarkan di Pengaturan > Printer.')
                ->schema([
                    Forms\Components\Toggle::make('kitchen_print')->label('Aktifkan cetak struk dapur')->live(),
                    Forms\Components\Select::make('kitchen_mode')->label('Bentuk struk')->native(false)
                        ->options([
                            'combined' => 'Satu struk gabungan (makanan dan minuman)',
                            'split' => 'Dipisah: makanan ke printer makanan, minuman ke printer minuman',
                        ])
                        ->helperText('Makanan atau minuman ditentukan dari "Stasiun dapur" pada Kategori menu. Mode dipisah memakai printer berperan Dapur: makanan dan Dapur: minuman; bila hanya ada printer gabungan, keduanya ke printer itu.'),
                    Forms\Components\Select::make('kitchen_trigger')->label('Kapan dicetak ke dapur')->native(false)
                        ->options([
                            'with_receipt' => 'Ikut tercetak saat kasir mencetak struk (atau saat order dibayar lalu struk dicetak)',
                            'on_order' => 'Langsung saat order dibuat; tambahan pesanan dicetak sebagai TAMBAHAN',
                            'manual' => 'Hanya lewat tombol "Cetak ke Dapur"',
                        ]),
                    Forms\Components\Select::make('kitchen_copies')->label('Jumlah salinan per struk')->native(false)
                        ->options(['1' => '1', '2' => '2', '3' => '3']),
                    Forms\Components\Toggle::make('kitchen_notes')->label('Cantumkan catatan order di struk dapur'),
                ])->columns(1),
        ])->statePath('data');
    }

    public function save(): void
    {
        abort_unless(Access::can(auth()->user(), 'settings', 'update'), 403);
        $d = $this->form->getState();

        app(SettingsService::class)->setMany([
            'kitchen_print' => ! empty($d['kitchen_print']) ? '1' : '0',
            'kitchen_mode' => $d['kitchen_mode'] === 'split' ? 'split' : 'combined',
            'kitchen_trigger' => in_array($d['kitchen_trigger'], ['with_receipt', 'on_order', 'manual'], true) ? $d['kitchen_trigger'] : 'with_receipt',
            'kitchen_copies' => (string) max(1, min(3, (int) ($d['kitchen_copies'] ?? 1))),
            'kitchen_notes' => ! empty($d['kitchen_notes']) ? '1' : '0',
        ]);

        Notification::make()->success()->title('Pengaturan cetak dapur disimpan')->send();
    }
}
