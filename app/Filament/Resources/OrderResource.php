<?php

namespace App\Filament\Resources;

use App\Filament\Pages\ReceiptPage;
use App\Filament\Support\ScopesToBranch;
use App\Filament\Support\ChecksAccess;
use App\Enums\OrderStatus;
use App\Filament\Resources\OrderResource\Pages;
use App\Models\Order;
use App\Services\RecipeCostService;
use App\Services\OrderService;
use App\Support\Access;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class OrderResource extends Resource
{
    use ChecksAccess, ScopesToBranch;

    protected static string $accessKey = 'orders';

    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationGroup = 'Penjualan';

    protected static ?string $modelLabel = 'Order';

    protected static ?string $pluralModelLabel = 'Riwayat Order';

    protected static ?int $navigationSort = 20;

    public static function canCreate(): bool
    {
        return false; // order dibuat dari Kasir
    }

    private const STATUS = ['open' => 'Tersimpan', 'paid' => 'Dibayar', 'returned' => 'Retur', 'void' => 'Dibatalkan'];

    private const METHOD = ['cash' => 'Tunai', 'qris' => 'QRIS', 'card' => 'Kartu', 'transfer' => 'Transfer'];

    public static function statusValue(mixed $state): string
    {
        return $state instanceof OrderStatus ? $state->value : (string) $state;
    }

    private static function statusColor(mixed $state): string
    {
        return match (self::statusValue($state)) {
            'paid' => 'success', 'returned' => 'danger', 'void' => 'danger', default => 'warning',
        };
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        $rp = fn ($state) => RecipeCostService::rupiah($state);

        return $infolist->schema([
            Infolists\Components\Section::make()->schema([
                Infolists\Components\TextEntry::make('number')->label('No. Order'),
                Infolists\Components\TextEntry::make('status')->badge()
                    ->formatStateUsing(fn ($state) => self::STATUS[self::statusValue($state)] ?? $state)
                    ->color(fn ($state) => self::statusColor($state)),
                Infolists\Components\TextEntry::make('created_at')->label('Dibuat')->dateTime('d M Y H:i'),
                Infolists\Components\TextEntry::make('table_label')->label('Meja')->placeholder('-'),
                Infolists\Components\TextEntry::make('customer_name')->label('Pemesan')->placeholder('-'),
                Infolists\Components\TextEntry::make('cashier.name')->label('Dicatat oleh')->placeholder('-'),
                Infolists\Components\TextEntry::make('payer.name')->label('Dibayar kasir')->placeholder('-'),
                Infolists\Components\TextEntry::make('payment_method')->label('Pembayaran')
                    ->formatStateUsing(fn ($state) => self::METHOD[$state] ?? $state)->placeholder('-'),
            ])->columns(3),
            Infolists\Components\Section::make('Item')->schema([
                Infolists\Components\RepeatableEntry::make('items')->label('')->schema([
                    Infolists\Components\TextEntry::make('name')->label('Menu'),
                    Infolists\Components\TextEntry::make('notes')->label('Catatan')->placeholder('-'),
                    Infolists\Components\TextEntry::make('qty')->label('Jumlah')
                        ->formatStateUsing(fn ($state) => rtrim(rtrim((string) $state, '0'), '.')),
                    Infolists\Components\TextEntry::make('unit_price')->label('Harga')->formatStateUsing($rp),
                    Infolists\Components\TextEntry::make('line_total')->label('Subtotal')->formatStateUsing($rp),
                ])->columns(5),
            ]),
            Infolists\Components\Section::make('Pembatalan')
                ->visible(fn ($record) => $record->status === OrderStatus::Void)
                ->schema([
                    Infolists\Components\TextEntry::make('void_mode')->label('Kondisi makanan')
                        ->formatStateUsing(fn ($state) => match ($state) {
                            'restock' => 'Belum dimasak (kembali ke stok)',
                            'waste' => 'Sudah dimasak (waste)',
                            'partial' => 'Sebagian sudah diproses (sebagian waste)',
                            default => '-',
                        }),
                    Infolists\Components\TextEntry::make('voided_at')->label('Waktu batal')->dateTime('d M Y H:i')->placeholder('-'),
                    Infolists\Components\TextEntry::make('voidedBy.name')->label('Dibatalkan oleh')->placeholder('-'),
                    Infolists\Components\TextEntry::make('void_reason')->label('Alasan')->placeholder('-')->columnSpanFull(),
                ])->columns(3),
            Infolists\Components\Section::make('Retur')
                ->visible(fn ($record) => $record->returns->isNotEmpty())
                ->schema([
                    Infolists\Components\RepeatableEntry::make('returns')->label('')->schema([
                        Infolists\Components\TextEntry::make('number')->label('No. Retur')
                            ->url(fn ($record) => ReceiptPage::getUrl(['type' => 'return', 'id' => $record->id]))->openUrlInNewTab(),
                        Infolists\Components\TextEntry::make('returned_at')->label('Waktu')->dateTime('d M Y H:i'),
                        Infolists\Components\TextEntry::make('mode')->label('Makanan')
                            ->formatStateUsing(fn ($state) => $state === 'restock' ? 'Kembali ke stok' : 'Dibuang (waste)'),
                        Infolists\Components\TextEntry::make('total_refund')->label('Dikembalikan')->formatStateUsing($rp),
                        Infolists\Components\TextEntry::make('reason')->label('Alasan')->columnSpanFull(),
                    ])->columns(4),
                ]),
            Infolists\Components\Section::make('Pembayaran')->schema([
                Infolists\Components\TextEntry::make('subtotal')->formatStateUsing($rp),
                Infolists\Components\TextEntry::make('tax_amount')->label('Pajak')->formatStateUsing($rp),
                Infolists\Components\TextEntry::make('service_amount')->label('Service')->formatStateUsing($rp),
                Infolists\Components\TextEntry::make('total')->formatStateUsing($rp)->weight('bold'),
                Infolists\Components\TextEntry::make('amount_paid')->label('Diterima')->formatStateUsing($rp)->placeholder('-'),
                Infolists\Components\TextEntry::make('change_amount')->label('Kembalian')->formatStateUsing($rp)->placeholder('-'),
                Infolists\Components\TextEntry::make('refunded_total')->label('Total diretur')->formatStateUsing($rp)
                    ->visible(fn ($record) => (float) $record->refunded_total > 0),
            ])->columns(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['cashier', 'branch']))
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('No.')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('branch.name')->label('Cabang')->placeholder('-')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('created_at')->label('Waktu')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('table_label')->label('Meja')->placeholder('-'),
                Tables\Columns\TextColumn::make('customer_name')->label('Pemesan')->placeholder('-')->searchable(),
                Tables\Columns\TextColumn::make('cashier.name')->label('Dicatat oleh')->placeholder('-'),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state) => RecipeCostService::rupiah($state)),
                Tables\Columns\TextColumn::make('retur')->label('Retur')->badge()
                    ->state(fn (Order $r) => ['none' => null, 'partial' => 'Sebagian', 'full' => 'Penuh'][$r->returnState()])
                    ->color(fn ($state) => $state === 'Penuh' ? 'danger' : 'warning')->placeholder('-'),
                Tables\Columns\TextColumn::make('payment_method')->label('Bayar')
                    ->formatStateUsing(fn ($state) => self::METHOD[$state] ?? $state)->placeholder('-'),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => self::STATUS[self::statusValue($state)] ?? $state)
                    ->color(fn ($state) => self::statusColor($state)),
            ])
            ->filters([
                Tables\Filters\Filter::make('detail')->label('Rincian waktu')
                    ->form([
                        Forms\Components\DatePicker::make('day')->label('Hari operasional')
                            ->helperText('Hari operasional mengikuti jam buka tiap cabang (diatur Manager di Pengaturan > Jam Operasional).'),
                        Forms\Components\Select::make('weekday')->label('Hari dalam pekan')
                            ->options(\App\Support\OrderTimeFilter::WEEKDAYS)->placeholder('Semua hari'),
                        Forms\Components\TimePicker::make('from')->label('Dari jam')->seconds(false),
                        Forms\Components\TimePicker::make('until')->label('Sampai jam')->seconds(false),
                    ])->columns(2)
                    ->query(fn ($query, array $data) => \App\Support\OrderTimeFilter::apply($query, $data))
                    ->indicateUsing(fn (array $data) => \App\Support\OrderTimeFilter::indicators($data)),
                Tables\Filters\SelectFilter::make('branch_id')->label('Cabang')
                    ->relationship('branch', 'name')
                    ->visible(fn () => \App\Support\Access::branchScope(auth()->user()) === null),
                Tables\Filters\SelectFilter::make('status')->options(self::STATUS),
                Tables\Filters\SelectFilter::make('period')->label('Waktu')
                    ->options([
                        'today' => 'Hari ini',
                        'yesterday' => 'Kemarin',
                        '7_days' => '7 hari terakhir',
                        '30_days' => '30 hari terakhir',
                    ])
                    ->query(function ($query, array $data) {
                        return match ($data['value'] ?? null) {
                            'today' => $query->whereBetween('created_at', [now()->startOfDay(), now()->endOfDay()]),
                            'yesterday' => $query->whereBetween('created_at', [now()->subDay()->startOfDay(), now()->subDay()->endOfDay()]),
                            '7_days' => $query->whereBetween('created_at', [now()->subDays(6)->startOfDay(), now()->endOfDay()]),
                            '30_days' => $query->whereBetween('created_at', [now()->subDays(29)->startOfDay(), now()->endOfDay()]),
                            default => $query,
                        };
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('void')->label('Batalkan')->icon('heroicon-o-x-circle')->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Batalkan Order')
                    ->modalDescription(fn (Order $record) => $record->tickets()->whereIn('status', \App\Models\KitchenTicket::PROCESSED)->exists()
                        ? 'Pesanan ini sudah mulai dikerjakan dapur/bar. Bahannya tidak kembali ke stok, melainkan dicatat sebagai waste.'
                        : 'Bahan dan kuota porsi akan dikembalikan ke stok.')
                    ->form(fn (Order $record) => [
                        Forms\Components\Textarea::make('reason')->label('Alasan pembatalan')->rows(2)->maxLength(300)
                            ->required(fn () => $record->tickets()->whereIn('status', \App\Models\KitchenTicket::PROCESSED)->exists()),
                    ])
                    ->visible(fn (Order $record) => Access::can(auth()->user(), 'orders', 'void')
                        && $record->status === OrderStatus::Open)
                    ->action(function (Order $record, array $data) {
                        try {
                            app(OrderService::class)->void($record, $data['reason'] ?? null, auth()->user());
                            Notification::make()->success()->title('Order dibatalkan')->send();
                        } catch (\Throwable $e) {
                            Notification::make()->danger()->title('Gagal')->body($e->getMessage())->send();
                        }
                    }),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'view' => Pages\ViewOrder::route('/{record}'),
        ];
    }
}