<x-filament-panels::page>
    @php
        $r = $this->recap();
        $rp = fn ($v) => 'Rp '.number_format((float) $v, 0, ',', '.');
        $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
        $cell = 'padding:5px 8px;border-bottom:1px solid #eee';
    @endphp
    <style>
        .sp-void, .sp-void * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        @media print {
            body * { visibility: hidden !important; }
            .sp-recap, .sp-recap * { visibility: visible !important; }
            .sp-recap { position: absolute; left: 0; top: 0; width: 100%; box-shadow: none !important; }
        }
    </style>

    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <input type="date" wire:model.live="date" max="{{ today()->toDateString() }}" style="border:1px solid #d9d2c7;border-radius:8px;padding:6px 10px">
        @if ($this->branchChoices())
            <select wire:model.live="branchId" style="border:1px solid #d9d2c7;border-radius:8px;padding:6px 10px">
                <option value="all">Semua cabang</option>
                @foreach ($this->branchChoices() as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
        @endif
        <x-filament::button color="primary" icon="heroicon-o-printer" x-on:click="window.print()">Cetak (browser)</x-filament::button>
        <x-filament::button color="gray" icon="heroicon-o-signal" wire:click="printToPrinter">Cetak ke printer kasir</x-filament::button>
    </div>

    <div class="sp-recap" style="display:grid;gap:14px;max-width:56rem">
        <x-filament::section :heading="'Rekap '.\Illuminate\Support\Carbon::parse($r['date'])->format('d/m/Y').($r['branch'] ? ' · '.$r['branch'] : '')">
            <table style="width:100%;font-size:14px;border-collapse:collapse">
                <tr><td style="{{ $cell }}">Order dibayar</td><td style="{{ $cell }};text-align:right">{{ $r['orders'] }}</td></tr>
                <tr><td style="{{ $cell }}">Subtotal</td><td style="{{ $cell }};text-align:right">{{ $rp($r['subtotal']) }}</td></tr>
                <tr><td style="{{ $cell }}">Pajak</td><td style="{{ $cell }};text-align:right">{{ $rp($r['tax']) }}</td></tr>
                <tr><td style="{{ $cell }}">Service</td><td style="{{ $cell }};text-align:right">{{ $rp($r['service']) }}</td></tr>
                <tr><td style="{{ $cell }}"><b>Penjualan</b></td><td style="{{ $cell }};text-align:right"><b>{{ $rp($r['gross']) }}</b></td></tr>
                <tr><td style="{{ $cell }}">Retur ({{ $r['returns_count'] }})</td><td style="{{ $cell }};text-align:right">-{{ $rp($r['returns_total']) }}</td></tr>
                <tr><td style="{{ $cell }};font-size:16px"><b>TOTAL BERSIH</b></td><td style="{{ $cell }};text-align:right;font-size:16px"><b>{{ $rp($r['net']) }}</b></td></tr>
            </table>
        </x-filament::section>

        @if (! empty($r['is_all']) && ! empty($r['branches']))
            <x-filament::section heading="Ringkasan per cabang">
                <table style="width:100%;font-size:13px;border-collapse:collapse">
                    <tr>
                        <th style="{{ $cell }};text-align:left">Cabang</th>
                        <th style="{{ $cell }};text-align:left">Hari operasional</th>
                        <th style="{{ $cell }};text-align:right">Order</th>
                        <th style="{{ $cell }};text-align:right">Void</th>
                        <th style="{{ $cell }};text-align:right">Total bersih</th>
                    </tr>
                    @foreach ($r['branches'] as $b)
                        <tr>
                            <td style="{{ $cell }}">
                                <b>{{ $b['name'] }}</b>
                                @if (! empty($b['last_change']))
                                    <div style="font-size:11px;color:#92400e">Diubah {{ $b['last_change']['at'] }} oleh {{ $b['last_change']['by'] }}</div>
                                @endif
                            </td>
                            <td style="{{ $cell }}">{{ $b['window'] }}</td>
                            <td style="{{ $cell }};text-align:right">{{ $b['orders'] }}</td>
                            <td style="{{ $cell }};text-align:right">{{ $b['voided'] }}</td>
                            <td style="{{ $cell }};text-align:right"><b>{{ $rp($b['net']) }}</b></td>
                        </tr>
                    @endforeach
                </table>
            </x-filament::section>
        @endif

        <x-filament::section heading="Metode bayar dan tipe pesanan">
            <table style="width:100%;font-size:14px;border-collapse:collapse">
                @foreach ($r['by_method'] as $x)
                    <tr><td style="{{ $cell }}">{{ $x['label'] }} ({{ $x['count'] }})</td><td style="{{ $cell }};text-align:right">{{ $rp($x['total']) }}</td></tr>
                @endforeach
                <tr><td style="{{ $cell }}"><b>Tunai yang seharusnya di laci</b></td><td style="{{ $cell }};text-align:right"><b>{{ $rp($r['cash_expected']) }}</b></td></tr>
                @foreach ($r['by_type'] as $x)
                    <tr><td style="{{ $cell }};opacity:.8">{{ $x['label'] }} ({{ $x['count'] }})</td><td style="{{ $cell }};text-align:right;opacity:.8">{{ $rp($x['total']) }}</td></tr>
                @endforeach
            </table>
        </x-filament::section>

        @if ($r['items'])
            <x-filament::section heading="Menu terjual (15 teratas)">
                <table style="width:100%;font-size:14px;border-collapse:collapse">
                    @foreach ($r['items'] as $x)
                        <tr><td style="{{ $cell }}">{{ $qty($x['qty']) }}× {{ $x['name'] }}</td><td style="{{ $cell }};text-align:right">{{ $rp($x['total']) }}</td></tr>
                    @endforeach
                </table>
            </x-filament::section>
        @endif

        @if ($r['stock'])
            <x-filament::section heading="Stok menu harian">
                <table style="width:100%;font-size:14px;border-collapse:collapse">
                    @foreach ($r['stock'] as $x)
                        <tr><td style="{{ $cell }}">{{ $x['name'] }}</td><td style="{{ $cell }};text-align:right">terpesan {{ $x['sold'] }} dari {{ $x['quota'] }} · sisa <b>{{ $x['left'] }}</b></td></tr>
                    @endforeach
                </table>
            </x-filament::section>
        @endif

        @if ($r['window'])
            <div style="font-size:12px;opacity:.7">Hari operasional {{ $r['window'] }}</div>
        @endif

        @if (! empty($r['last_change']))
            <div style="font-size:12px;color:#92400e">Jam operasional terakhir diubah {{ $r['last_change']['at'] }} oleh {{ $r['last_change']['by'] }} ({{ $r['last_change']['changes'] }})</div>
        @endif

        @if ($r['voids'])
            <div class="sp-void" style="border:1px solid #e0b4ae;background:#fdf0ee;border-radius:10px;padding:10px 12px">
                <div style="color:#b91c1c;font-weight:700;margin-bottom:6px">Nota void ({{ $r['voided'] }})</div>
                @foreach ($r['voids'] as $v)
                    <div style="color:#b91c1c;font-size:14px;padding:3px 0;border-bottom:1px solid #f0d2ce">
                        @if (! empty($v['branch']))<b>{{ $v['branch'] }}</b> &middot; @endif<b>{{ $v['number'] }}</b> &middot; {{ $v['time'] }} &middot; {{ $v['where'] }} &middot; {{ $rp($v['total']) }}
                        <div style="font-size:12px">{{ $v['by'] ? 'oleh '.$v['by'] : '' }}{{ $v['reason'] ? ' &mdash; '.$v['reason'] : '' }}</div>
                    </div>
                @endforeach
            </div>
        @endif

        @if (! empty($r['deleted']))
            <div class="sp-void" style="border:1px solid #e5c99b;background:#fef8ec;border-radius:10px;padding:10px 12px">
                <div style="color:#92400e;font-weight:700;margin-bottom:6px">Nota dihapus / Sampah ({{ $r['deleted_count'] }})</div>
                @foreach ($r['deleted'] as $d)
                    <div style="color:#92400e;font-size:14px;padding:3px 0;border-bottom:1px solid #f3e0be">
                        @if (! empty($d['branch']))<b>{{ $d['branch'] }}</b> &middot; @endif<b>{{ $d['number'] }}</b> &middot; {{ $d['time'] }} &middot; {{ $d['status'] }}@if ($d['where']) &middot; {{ $d['where'] }}@endif &middot; {{ $rp($d['total']) }}
                        <div style="font-size:12px">{{ ! empty($d['by']) ? 'oleh '.$d['by'].' ' : '' }}{{ ! empty($d['reason']) ? '— '.$d['reason'].' · ' : (! empty($d['by']) ? '· ' : '') }}Tidak dihitung ke penjualan.@if ($d['cashier']) Kasir: {{ $d['cashier'] }}.@endif @if ($d['void_reason']) Alasan void: {{ $d['void_reason'] }}.@endif</div>
                    </div>
                @endforeach
            </div>
        @endif

        <div style="font-size:13px;opacity:.7">Order void hari itu: {{ $r['voided'] }}@if (! empty($r['deleted_count'])) · Nota dihapus (Sampah): {{ $r['deleted_count'] }}@endif · Order belum dibayar saat ini: {{ $r['open'] }}</div>
    </div>
</x-filament-panels::page>
