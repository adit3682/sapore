<?php

namespace App\Filament\Resources;

use App\Support\Access;
use App\Filament\Support\ScopesToBranch;
use App\Filament\Support\ChecksAccess;
use App\Filament\Resources\GoodsReceiptResource\Pages;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\Supplier;
use App\Models\Unit;
use App\Exceptions\ConversionException;
use App\Services\RecipeCostService;
use App\Services\UnitConverter;
use App\Support\NumberInput;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class GoodsReceiptResource extends Resource
{
    use ChecksAccess, ScopesToBranch;

    protected static string $accessKey = 'goods_receipts';

    protected static ?string $model = GoodsReceipt::class;

    protected static ?string $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $navigationGroup = 'Inventory';

    protected static ?string $modelLabel = 'Penerimaan Barang';

    protected static ?string $pluralModelLabel = 'Penerimaan Barang';

    protected static ?int $navigationSort = 20;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Penerimaan')->schema([
                Forms\Components\Select::make('branch_id')->label('Cabang')->required()
                    ->options(fn () => Access::branchOptions(auth()->user()))
                    ->default(fn () => Access::branchScope(auth()->user()))
                    ->disabled(fn () => Access::branchScope(auth()->user()) !== null)->dehydrated(),
                Forms\Components\Select::make('supplier_id')->label('Supplier')
                    ->options(fn () => Supplier::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                    ->searchable(),
                Forms\Components\DatePicker::make('receipt_date')->label('Tanggal terima')->required()
                    ->default(now())->maxDate(now()),
                Forms\Components\Textarea::make('notes')->label('Catatan')->rows(2)->columnSpanFull(),
            ])->columns(3),

            Forms\Components\Section::make('Bahan yang diterima')->schema([
                Forms\Components\Repeater::make('items')->label('')
                    ->schema([
                        Forms\Components\Select::make('ingredient_id')->label('Bahan')->required()
                            ->options(fn () => Ingredient::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->searchable()->live()
                            ->afterStateUpdated(function ($state, Set $set) {
                                if ($state && ($ing = Ingredient::find($state))) {
                                    $set('unit_id', $ing->base_unit_id);
                                }
                            })->columnSpan(3),
                        Forms\Components\TextInput::make('qty')->label('Jumlah')->required()
                            ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                            ->rule(NumberInput::rule(maxDecimals: 4, min: '0.0001', max: '10000000'))
                            ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 4))
                            ->helperText(function (Get $get) {
                                $ingId = $get('ingredient_id');
                                $unitId = $get('unit_id');
                                $q = NumberInput::parseOrNull($get('qty'), maxDecimals: 4);
                                if (! $ingId || ! $unitId || $q === null || bccomp($q, '0', 4) <= 0) {
                                    return null;
                                }
                                $ing = Ingredient::with('baseUnit')->find($ingId);
                                if (! $ing || ! $ing->baseUnit) {
                                    return null;
                                }
                                try {
                                    $base = app(UnitConverter::class)->toBase($q, (int) $unitId, $ing);

                                    return '= '.NumberInput::formatDisplay($base).' '.$ing->baseUnit->symbol;
                                } catch (ConversionException) {
                                    return 'Konversi belum ada';
                                }
                            })
                            ->live(onBlur: true)->columnSpan(2),
                        Forms\Components\Select::make('unit_id')->label('Satuan')->required()
                            ->options(fn () => Unit::orderBy('symbol')->pluck('symbol', 'id'))
                            ->live()->columnSpan(2),
                        Forms\Components\TextInput::make('unit_price')->label('Harga / satuan')->required()
                            ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                            ->rule(NumberInput::rule(maxDecimals: 4, min: '0', max: '1000000000'))
                            ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 4))
                            ->prefix('Rp')->live(onBlur: true)->columnSpan(3),
                        Forms\Components\Placeholder::make('subtotal')->label('Subtotal')
                            ->content(function (Get $get) {
                                $q = NumberInput::parseOrNull($get('qty'), maxDecimals: 4);
                                $p = NumberInput::parseOrNull($get('unit_price'), maxDecimals: 4);

                                return $q !== null && $p !== null
                                    ? RecipeCostService::rupiah(bcmul($q, $p, 2))
                                    : '-';
                            })->columnSpan(2),
                    ])
                    ->columns(12)->defaultItems(1)->minItems(1)->live()
                    ->addActionLabel('+ Tambah Bahan')->reorderable(false),
                Forms\Components\Placeholder::make('total')->label('Total pembelian')
                    ->content(function (Get $get) {
                        $total = '0';
                        foreach ($get('items') ?? [] as $i) {
                            $q = NumberInput::parseOrNull($i['qty'] ?? null, maxDecimals: 4);
                            $p = NumberInput::parseOrNull($i['unit_price'] ?? null, maxDecimals: 4);
                            if ($q !== null && $p !== null) {
                                $total = bcadd($total, bcmul($q, $p, 2), 2);
                            }
                        }

                        return new HtmlString('<strong style="font-size:20px">'.e(RecipeCostService::rupiah($total)).'</strong>');
                    }),
            ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make()->schema([
                Infolists\Components\TextEntry::make('number')->label('No. Penerimaan'),
                Infolists\Components\TextEntry::make('receipt_date')->label('Tanggal')->date('d M Y'),
                Infolists\Components\TextEntry::make('branch.name')->label('Cabang'),
                Infolists\Components\TextEntry::make('supplier.name')->label('Supplier')->placeholder('-'),
                Infolists\Components\TextEntry::make('total_amount')->label('Total')
                    ->formatStateUsing(fn ($state) => RecipeCostService::rupiah($state))->weight('bold'),
                Infolists\Components\TextEntry::make('creator.name')->label('Dicatat oleh')->placeholder('-'),
                Infolists\Components\TextEntry::make('notes')->label('Catatan')->placeholder('-')->columnSpanFull(),
            ])->columns(3),
            Infolists\Components\Section::make('Bahan diterima')->schema([
                Infolists\Components\RepeatableEntry::make('items')->label('')->schema([
                    Infolists\Components\TextEntry::make('ingredient.name')->label('Bahan'),
                    Infolists\Components\TextEntry::make('qty')->label('Jumlah')
                        ->formatStateUsing(fn ($state, $record) => rtrim(rtrim((string) $state, '0'), '.').' '.$record->unit?->symbol),
                    Infolists\Components\TextEntry::make('unit_price')->label('Harga / satuan')
                        ->formatStateUsing(fn ($state) => RecipeCostService::rupiah($state)),
                    Infolists\Components\TextEntry::make('subtotal')->label('Subtotal')
                        ->formatStateUsing(fn ($state) => RecipeCostService::rupiah($state)),
                ])->columns(4),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['branch', 'supplier', 'creator']))
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('No.')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('receipt_date')->label('Tanggal')->date('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('branch.name')->label('Cabang'),
                Tables\Columns\TextColumn::make('supplier.name')->label('Supplier')->placeholder('-'),
                Tables\Columns\TextColumn::make('total_amount')->label('Total')
                    ->formatStateUsing(fn ($state) => RecipeCostService::rupiah($state)),
                Tables\Columns\TextColumn::make('creator.name')->label('Oleh')->placeholder('-'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('branch_id')->label('Cabang')
                    ->options(fn () => Access::branchOptions(auth()->user())),
                Tables\Filters\SelectFilter::make('supplier_id')->label('Supplier')
                    ->options(fn () => Supplier::where('is_active', true)->orderBy('name')->pluck('name', 'id')),
            ])
            ->actions([Tables\Actions\ViewAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGoodsReceipts::route('/'),
            'create' => Pages\CreateGoodsReceipt::route('/create'),
            'view' => Pages\ViewGoodsReceipt::route('/{record}'),
        ];
    }
}
