<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PrinterResource\Pages;
use App\Filament\Support\ChecksAccess;
use App\Filament\Support\ScopesToBranch;
use App\Models\Printer;
use App\Services\PrintService;
use App\Support\Access;
use App\Support\NumberInput;
use App\Support\PrinterAddressGuard;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Printer thermal jaringan (LAN, port 9100) untuk kasir dan dapur. */
class PrinterResource extends Resource
{
    use ChecksAccess, ScopesToBranch;

    protected static string $accessKey = 'printers';
    protected static ?string $model = Printer::class;
    protected static ?string $navigationIcon = 'heroicon-o-printer';
    protected static ?string $navigationGroup = 'Pengaturan';
    protected static ?string $modelLabel = 'Printer';
    protected static ?string $pluralModelLabel = 'Printer';
    protected static ?int $navigationSort = 8;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('branch_id')->label('Cabang')->required()
                ->options(fn () => Access::branchOptions(auth()->user()))
                ->in(fn () => collect(Access::branchOptions(auth()->user()))->keys()->map(fn ($id) => (string) $id)->all())
                ->default(fn () => Access::branchScope(auth()->user()))
                ->disabled(fn () => Access::branchScope(auth()->user()) !== null)->dehydrated(),
            Forms\Components\TextInput::make('name')->label('Nama printer')->required()->maxLength(60)->placeholder('Printer Dapur'),
            Forms\Components\Select::make('role')->label('Peran')->required()->native(false)->options(Printer::ROLES)
                ->helperText('Kasir: struk dan rekap. Dapur makanan/minuman dipakai bila struk dapur dipisah; gabungan bila satu printer untuk semuanya.'),
            Forms\Components\TextInput::make('host')->label('Alamat IP / host')->required()->maxLength(100)
                ->placeholder('192.168.1.50')
                ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                    if ($error = PrinterAddressGuard::validateHostInput((string) $value)) {
                        $fail($error);
                    }
                })
                ->helperText('Hanya alamat IPv4 jaringan lokal (10.x, 172.16-31.x, 192.168.x) atau host LAN yang mengarah ke IP lokal.'),
            Forms\Components\TextInput::make('port')->label('Port')->required()->default('9100')
                ->type('text')->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                ->rule(NumberInput::rule(maxDecimals: 0, min: '1', max: '65535'))
                ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                    $raw = NumberInput::dehydrate($value, maxDecimals: 0);
                    if ($raw !== null && is_numeric($raw) && ! PrinterAddressGuard::isAllowedPort((int) $raw)) {
                        $fail('Port printer yang diizinkan: '.PrinterAddressGuard::allowedPortsLabel().'.');
                    }
                })
                ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 0))
                ->helperText(fn () => 'Port yang diizinkan: '.PrinterAddressGuard::allowedPortsLabel().'.'),
            Forms\Components\Select::make('paper')->label('Lebar kertas')->required()->native(false)
                ->options([58 => '58 mm', 80 => '80 mm'])->default(80),
            Forms\Components\Toggle::make('is_active')->label('Aktif')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('branch'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Printer')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('role')->label('Peran')->badge()
                    ->formatStateUsing(fn (string $state) => Printer::ROLES[$state] ?? $state),
                Tables\Columns\TextColumn::make('host')->label('Alamat')->formatStateUsing(fn ($state, Printer $r) => "{$state}:{$r->port}"),
                Tables\Columns\TextColumn::make('paper')->label('Kertas')->suffix(' mm'),
                Tables\Columns\TextColumn::make('branch.name')->label('Cabang'),
                Tables\Columns\ToggleColumn::make('is_active')->label('Aktif')
                    ->disabled(fn () => ! Access::can(auth()->user(), 'printers', 'update')),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('branch_id')->label('Cabang')->options(fn () => Access::branchOptions(auth()->user())),
                Tables\Filters\SelectFilter::make('role')->label('Peran')->options(Printer::ROLES),
            ])
            ->actions([
                Tables\Actions\Action::make('test')->label('Tes cetak')->icon('heroicon-o-play')->color('gray')
                    ->visible(fn () => Access::can(auth()->user(), 'printers', 'update'))
                    ->action(function (Printer $record) {
                        $job = app(PrintService::class)->test($record, auth()->user());
                        $job->status === 'done'
                            ? Notification::make()->success()->title('Tes cetak terkirim')->body("Periksa kertas di {$record->name}.")->send()
                            : Notification::make()->danger()->title('Tes cetak gagal')->body((string) $job->last_error)->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePrinters::route('/')];
    }
}
