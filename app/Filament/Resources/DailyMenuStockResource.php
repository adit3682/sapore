<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DailyMenuStockResource\Pages;
use App\Filament\Support\ChecksAccess;
use App\Filament\Support\ScopesToBranch;
use App\Models\DailyMenuStock;
use App\Models\Menu;
use App\Support\Access;
use App\Support\NumberInput;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Stok Menu Harian: kuota porsi per menu per hari (mis. Sapi BBQ 11 porsi). */
class DailyMenuStockResource extends Resource
{
    use ChecksAccess, ScopesToBranch;

    protected static string $accessKey = 'daily_stock';
    protected static ?string $model = DailyMenuStock::class;
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';
    protected static ?string $navigationGroup = 'Penjualan';
    protected static ?string $modelLabel = 'Stok Menu Harian';
    protected static ?string $pluralModelLabel = 'Stok Menu Harian';
    protected static ?int $navigationSort = 15;

    public static function form(Form $form): Form
    {
        $locked = fn (?Model $record) => $record !== null; // saat ubah: hanya kuota yang boleh diganti

        return $form->schema([
            Forms\Components\Select::make('branch_id')->label('Cabang')->required()
                ->options(fn () => Access::branchOptions(auth()->user()))
                ->default(fn () => Access::branchScope(auth()->user()))
                ->disabled(fn (?Model $record) => $record !== null || Access::branchScope(auth()->user()) !== null)
                ->dehydrated(fn (?Model $record) => $record === null),
            Forms\Components\DatePicker::make('stock_date')->label('Tanggal')->required()
                ->default(fn () => today())->native(false)
                ->disabled($locked)->dehydrated(fn (?Model $record) => $record === null),
            Forms\Components\Select::make('menu_id')->label('Menu')->required()->searchable()
                ->options(fn () => Menu::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                ->disabled($locked)->dehydrated(fn (?Model $record) => $record === null),
            Forms\Components\TextInput::make('quota')->label('Kuota (porsi)')->required()
                ->type('text')->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                ->rule(NumberInput::rule(maxDecimals: 0, min: '0', max: '100000'))
                ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 0))
                ->helperText('Total porsi yang boleh dijual hari itu. Yang sudah terjual tidak berubah; menaikkan kuota menambah sisa.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['menu', 'branch']))
            ->columns([
                Tables\Columns\TextColumn::make('stock_date')->label('Tanggal')->date('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('branch.name')->label('Cabang'),
                Tables\Columns\TextColumn::make('menu.name')->label('Menu')->searchable(),
                Tables\Columns\TextColumn::make('quota')->label('Kuota')->alignEnd(),
                Tables\Columns\TextColumn::make('sold')->label('Terpesan')->alignEnd(),
                Tables\Columns\TextColumn::make('left')->label('Sisa')->alignEnd()->weight('bold')
                    ->state(fn (DailyMenuStock $r) => $r->remaining()),
                Tables\Columns\TextColumn::make('status')->label('Status')->badge()
                    ->state(fn (DailyMenuStock $r) => match (true) {
                        $r->remaining() === 0 => 'Habis',
                        $r->remaining() <= 3 => 'Hampir habis',
                        default => 'Tersedia',
                    })
                    ->color(fn (string $state) => match ($state) {'Habis' => 'danger', 'Hampir habis' => 'warning', default => 'success'}),
            ])
            ->filters([
                Tables\Filters\Filter::make('tanggal')
                    ->form([Forms\Components\DatePicker::make('date')->label('Tanggal')->default(today())->native(false)])
                    ->query(fn (Builder $q, array $data) => $q->whereDate('stock_date', $data['date'] ?? today()))
                    ->indicateUsing(fn (array $data) => ! empty($data['date']) ? 'Tanggal: '.\Illuminate\Support\Carbon::parse($data['date'])->format('d M Y') : null),
                Tables\Filters\SelectFilter::make('branch_id')->label('Cabang')
                    ->options(fn () => Access::branchOptions(auth()->user())),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label('Ubah kuota'),
                Tables\Actions\DeleteAction::make(),
            ])
            ->defaultSort('stock_date', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageDailyMenuStocks::route('/')];
    }
}
