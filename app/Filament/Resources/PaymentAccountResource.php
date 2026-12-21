<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PaymentAccountResource\Pages;
use App\Filament\Support\ChecksAccess;
use App\Filament\Support\ScopesToBranch;
use App\Models\PaymentAccount;
use App\Support\Access;
use App\Support\NumberInput;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Rekening & QRIS: tujuan pembayaran non-tunai yang ditampilkan di kasir (web dan aplikasi). */
class PaymentAccountResource extends Resource
{
    use ChecksAccess, ScopesToBranch;

    protected static string $accessKey = 'payment_accounts';
    protected static ?string $model = PaymentAccount::class;
    protected static ?string $navigationIcon = 'heroicon-o-qr-code';
    protected static ?string $navigationGroup = 'Pengaturan';
    protected static ?string $modelLabel = 'Rekening / QRIS';
    protected static ?string $pluralModelLabel = 'Rekening & QRIS';
    protected static ?int $navigationSort = 9;

    public static function form(Form $form): Form
    {
        $is = fn (string ...$methods) => fn (Forms\Get $get) => in_array($get('method'), $methods, true);
        $scoped = fn () => Access::branchScope(auth()->user()) !== null;

        return $form->schema([
            Forms\Components\Select::make('method')->label('Metode pembayaran')->required()->native(false)->live()
                ->options(PaymentAccount::METHODS)->default('qris')
                ->helperText('Tunai tidak perlu diatur. Informasi ini muncul di kasir begitu metodenya dipilih.'),
            Forms\Components\TextInput::make('label')->label('Nama tampilan')->required()->maxLength(60)
                ->placeholder('QRIS Toko / BCA / Mandiri'),
            Forms\Components\TextInput::make('account_number')->label('Nomor rekening')->maxLength(40)
                ->visible($is('transfer'))->required($is('transfer')),
            Forms\Components\TextInput::make('account_name')->label('Atas nama')->maxLength(80)
                ->visible($is('transfer')),
            Forms\Components\FileUpload::make('image_path')->label('Gambar barcode / QRIS')->image()
                ->disk('public')->directory('payment-images')->visibility('public')->maxSize(2048)
                ->visible($is('qris', 'transfer'))->required($is('qris'))
                ->helperText('Unggah gambar QRIS apa adanya (JPG/PNG), jangan dipotong supaya tetap terbaca. Untuk transfer bank, gambar QR bersifat opsional.')
                ->columnSpanFull(),
            Forms\Components\Textarea::make('note')->label('Catatan (opsional)')->rows(2)->maxLength(255)
                ->helperText('Mis. "Konfirmasi ke kasir setelah transfer" atau "Gesek di mesin EDC BCA".')->columnSpanFull(),
            Forms\Components\Select::make('branch_id')->label('Berlaku di')
                ->options(fn () => Access::branchOptions(auth()->user()))
                ->placeholder('Semua cabang')
                ->default(fn () => Access::branchScope(auth()->user()))
                ->required($scoped)->disabled($scoped)->dehydrated(),
            Forms\Components\TextInput::make('sort')->label('Urutan')->default('0')
                ->type('text')->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                ->rule(NumberInput::rule(maxDecimals: 0, min: '0', max: '100000'))
                ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 0) ?? '0'),
            Forms\Components\Toggle::make('is_active')->label('Aktif')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('branch'))
            ->columns([
                Tables\Columns\ImageColumn::make('image_path')->label('Gambar')->disk('public')->square()->size(44),
                Tables\Columns\TextColumn::make('method')->label('Metode')->badge()
                    ->formatStateUsing(fn (string $state) => PaymentAccount::METHODS[$state] ?? $state),
                Tables\Columns\TextColumn::make('label')->label('Nama')->searchable(),
                Tables\Columns\TextColumn::make('account_number')->label('No. rekening')->placeholder('-')->copyable(),
                Tables\Columns\TextColumn::make('account_name')->label('Atas nama')->placeholder('-')->toggleable(),
                Tables\Columns\TextColumn::make('branch.name')->label('Cabang')->placeholder('Semua cabang'),
                Tables\Columns\ToggleColumn::make('is_active')->label('Aktif')
                    ->disabled(fn () => ! Access::can(auth()->user(), 'payment_accounts', 'update')),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('method')->label('Metode')->options(PaymentAccount::METHODS),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->defaultSort('sort')
            ->reorderable('sort');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePaymentAccounts::route('/')];
    }
}
