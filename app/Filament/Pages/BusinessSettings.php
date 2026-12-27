<?php

namespace App\Filament\Pages;

use App\Models\Branch;
use App\Services\SettingsService;
use App\Support\Access;
use App\Support\NumberInput;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Pengaturan Usaha (Owner): pajak, service charge, target food cost, dan tampilan struk. */
class BusinessSettings extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Pengaturan Usaha';

    protected static ?string $title = 'Pengaturan Usaha';

    protected static ?string $slug = 'pengaturan-usaha';

    protected static ?int $navigationSort = 5;

    protected static string $view = 'filament.pages.business-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'settings', 'view');
    }

    public function mount(): void
    {
        $s = app(SettingsService::class);
        $receipt = $s->receipt();

        $this->form->fill([
            'tax_rate' => NumberInput::formatPlain($s->taxRate()),
            'service_rate' => NumberInput::formatPlain($s->serviceRate()),
            'food_cost_target' => NumberInput::formatPlain($s->foodCostTarget()),
            'receipt_name' => $receipt['name'],
            'receipt_footer' => $receipt['footer'],
            'receipt_paper' => $receipt['paper'],
            'table_management' => $s->tablesEnabled(),
            'table_required' => $s->tableRequired(),
            'table_release' => $s->tableRelease(),
            'table_release_minutes' => $s->tableReleaseMinutes(),
            'hours' => app(\App\Services\OperatingHours::class)->all(),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Pajak dan service charge')
                ->description('Persen dari subtotal, berlaku untuk order baru di semua cabang kecuali cabang yang punya tarif sendiri (Pengaturan > Cabang). Order yang sudah dibuat atau dibayar tidak berubah. Isi 0 bila tidak dipungut.')
                ->schema([
                    Forms\Components\TextInput::make('tax_rate')->label('Pajak (PB1/PPN)')->required()
                        ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                        ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                        ->rule(NumberInput::rule(maxDecimals: 2, min: '0', max: '100'))
                        ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 2))
                        ->suffix('%'),
                    Forms\Components\TextInput::make('service_rate')->label('Service charge')->required()
                        ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                        ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                        ->rule(NumberInput::rule(maxDecimals: 2, min: '0', max: '100'))
                        ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 2))
                        ->suffix('%'),
                ])->columns(2),

            Forms\Components\Section::make('Target food cost')
                ->description('Menu dan laporan di atas angka ini ditandai merah. Food cost = HPP dibagi penjualan neto.')
                ->schema([
                    Forms\Components\TextInput::make('food_cost_target')->label('Target food cost')->required()
                        ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                        ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                        ->rule(NumberInput::rule(maxDecimals: 1, min: '1', max: '100'))
                        ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 1))
                        ->suffix('%'),
                ]),

            Forms\Components\Section::make('Manajemen meja')
                ->description('Bila aktif, kasir memilih meja untuk pesanan Dine In. Satu meja hanya boleh punya satu order yang belum dibayar. Daftar meja diatur di Penjualan > Meja.')
                ->schema([
                    Forms\Components\Toggle::make('table_management')->label('Aktifkan manajemen meja')->live()
                        ->helperText('Otomatis menyala begitu sudah ada meja di Penjualan > Meja. Matikan hanya bila restoran tidak memakai nomor meja.'),
                    Forms\Components\Toggle::make('table_required')->label('Dine In wajib memilih meja')
                        ->visible(fn (\Filament\Forms\Get $get) => (bool) $get('table_management')),
                    Forms\Components\Select::make('table_release')->label('Meja kosong kembali')->native(false)->live()
                        ->options([
                            'manual' => 'Tetap terisi sampai dikosongkan (pelanggan bayar di depan, lalu makan)',
                            'on_payment' => 'Kosong otomatis begitu order dibayar (pelanggan bayar di belakang)',
                        ])
                        ->visible(fn (\Filament\Forms\Get $get) => (bool) $get('table_management')),
                    Forms\Components\TextInput::make('table_release_minutes')->label('Kosongkan otomatis setelah (menit)')
                        ->type('text')->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                        ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                        ->rule(NumberInput::rule(maxDecimals: 0, min: '0', max: '720'))
                        ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 0) ?? '0')
                        ->default('0')
                        ->helperText('0 = hanya manual (tombol Kosongkan). Mis. 90 = meja kosong lagi 90 menit setelah dibayar.')
                        ->visible(fn (\Filament\Forms\Get $get) => (bool) $get('table_management') && $get('table_release') !== 'on_payment'),
                ]),
            Forms\Components\Section::make('Jam operasional')
                ->description('Hari operasional dimulai saat buka dan berakhir saat buka berikutnya, jadi order setelah tengah malam tetap masuk hari yang sama di Rekap Harian dan filter Riwayat Order. Biarkan 00:00 bila ingin hari kalender biasa.')
                ->schema(collect(\App\Services\OperatingHours::DAYS)->map(fn ($label, $key) => Forms\Components\Grid::make(3)->schema([
                    Forms\Components\Placeholder::make("lbl_{$key}")->label('')->content($label),
                    Forms\Components\TimePicker::make("hours.{$key}.open")->label('Buka')->seconds(false)->format('H:i'),
                    Forms\Components\TimePicker::make("hours.{$key}.close")->label('Tutup')->seconds(false)->format('H:i'),
                ]))->values()->all()),

            Forms\Components\Section::make('Password hapus')
                ->description('Dipakai kasir dan waiters untuk menghapus order dan menu. Owner dan Manager tidak memerlukannya. Disimpan terenkripsi satu arah dan tidak bisa dilihat siapa pun.')
                ->schema([
                    Forms\Components\TextInput::make('delete_password')->label('Password hapus baru')
                        ->password()->revealable()->minLength(4)->maxLength(100)->autocomplete('new-password')
                        ->helperText(fn () => app(\App\Services\DeletionService::class)->isConfigured()
                            ? 'Sudah diatur. Kosongkan bila tidak ingin mengubahnya.' : 'Belum diatur: kasir dan waiters belum bisa menghapus.'),
                ]),

            Forms\Components\Section::make('Struk')
                ->description('Nama, alamat, dan telepon di struk diambil dari data Cabang.')
                ->schema([
                    Forms\Components\TextInput::make('receipt_name')->label('Nama di struk')->required()->maxLength(60),
                    Forms\Components\Select::make('receipt_paper')->label('Lebar kertas')->required()->native(false)
                        ->options([80 => '80 mm', 58 => '58 mm']),
                    Forms\Components\Textarea::make('receipt_footer')->label('Teks penutup')->rows(2)->maxLength(160)->columnSpanFull(),
                ])->columns(2),
        ])->statePath('data');
    }

    public function save(): void
    {
        abort_unless(Access::can(auth()->user(), 'settings', 'update'), 403);

        $d = $this->form->getState();

        app(SettingsService::class)->setMany([
            'tax_rate' => $d['tax_rate'],
            'service_rate' => $d['service_rate'],
            'food_cost_target' => $d['food_cost_target'],
            'receipt_name' => trim((string) $d['receipt_name']),
            'receipt_footer' => trim((string) ($d['receipt_footer'] ?? '')),
            'receipt_paper' => $d['receipt_paper'],
            'table_management' => ! empty($d['table_management']) ? '1' : '0',
            'table_required' => ! empty($d['table_management']) && ! empty($d['table_required']) ? '1' : '0',
            'table_release' => ($d['table_release'] ?? 'manual') === 'on_payment' ? 'on_payment' : 'manual',
            'table_release_minutes' => (string) max(0, min(720, (int) ($d['table_release_minutes'] ?? $this->data['table_release_minutes'] ?? 0))),
        ]);

        app(\App\Services\OperatingHours::class)->save($d['hours'] ?? []);

        if (filled($d['delete_password'] ?? null)) {
            app(\App\Services\DeletionService::class)->setPassword($d['delete_password']);
            $this->data['delete_password'] = null;
        }

        Notification::make()->success()->title('Pengaturan disimpan')
            ->body('Berlaku untuk order baru dan laporan berikutnya.')->send();
    }

    /** @return array<int, array{name: string, tax: string, service: string}> cabang yang punya tarif sendiri */
    public function branchOverrides(): array
    {
        $s = app(SettingsService::class);

        return Branch::where(fn ($q) => $q->whereNotNull('tax_rate')->orWhereNotNull('service_rate'))
            ->orderBy('name')->get()
            ->map(fn (Branch $b) => [
                'name' => $b->name,
                'tax' => $s->taxRate($b->id).'%',
                'service' => $s->serviceRate($b->id).'%',
            ])->all();
    }
}
