@php
    $r = $this->receipt();
    $width = $r['paper'] === 58 ? '48mm' : '72mm';
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $isReturn = $r['kind'] === 'return';
    $minus = $isReturn ? '-' : '';
@endphp

<x-filament-panels::page>
    <style>
        .sp-receipt { width: {{ $width }}; margin: 0 auto; background: #fff; color: #000; padding: 4mm 3mm; font-family: 'Courier New', Courier, monospace; font-size: 12px; line-height: 1.35; box-shadow: 0 1px 6px rgba(0,0,0,.18); }
        .sp-receipt .c { text-align: center; }
        .sp-receipt .b { font-weight: 700; }
        .sp-receipt table.row { width: 100%; border-collapse: collapse; margin: 0; padding: 0; }
        .sp-receipt table.row td { padding: 0; vertical-align: top; border: 0; }
        .sp-receipt table.row td.r { text-align: right; white-space: nowrap; }
        .sp-receipt hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
        .sp-receipt hr.double { border-top: 3px double #000; margin: 6px 0; }
        .sp-receipt .big { font-size: 14px; letter-spacing: 0.5px; }
        .sp-receipt .small { font-size: 10.5px; }
        .sp-receipt .note { padding-left: 8px; font-size: 10.5px; }
        @media print {
            @page { size: {{ $width }} auto; margin: 2mm; }
            body * { visibility: hidden !important; }
            .sp-receipt, .sp-receipt * { visibility: visible !important; }
            .sp-receipt { position: absolute; left: 0; top: 0; width: {{ $width }}; box-shadow: none; padding: 0; margin: 0; }
        }
    </style>

    <div style="display:flex;gap:8px;justify-content:center;margin-bottom:12px">
        <x-filament::button color="primary" icon="heroicon-o-printer" x-on:click="$wire.browserPrinted(); window.print()">Cetak</x-filament::button>
        @if ($this->hasCashierPrinter())
            <x-filament::button color="gray" icon="heroicon-o-signal" wire:click="printToPrinter">Cetak ke printer kasir</x-filament::button>
        @endif
        <x-filament::button color="gray" tag="a" href="javascript:history.back()">Kembali</x-filament::button>
    </div>

    <div class="sp-receipt">
        <div class="c">
            <div class="b big">{{ $r['business'] }}</div>
            @if ($r['branch']) <div>{{ $r['branch'] }}</div> @endif
            @if ($r['address']) <div class="small">{{ $r['address'] }}</div> @endif
            @if ($r['phone']) <div class="small">Telp {{ $r['phone'] }}</div> @endif
        </div>
        <hr class="double">

        @if ($isReturn)
            <div class="c b">STRUK RETUR</div>
            <table class="row"><tr><td>No. Retur</td><td class="r">{{ $r['number'] }}</td></tr></table>
            <table class="row"><tr><td>Order asal</td><td class="r">{{ $r['order_number'] }}</td></tr></table>
        @else
            <table class="row"><tr><td>No. Order</td><td class="r">{{ $r['number'] }}</td></tr></table>
        @endif
        <table class="row"><tr><td>Tanggal</td><td class="r">{{ $r['date'] }}</td></tr></table>
        @if ($r['cashier'])
            <table class="row"><tr><td>{{ $isReturn ? 'Diproses' : 'Kasir' }}</td><td class="r">{{ $r['cashier'] }}</td></tr></table>
        @endif
        @if (! $isReturn)
            <table class="row"><tr><td>Tipe</td><td class="r">{{ $r['order_type'] }}{{ $r['table'] ? ' / Meja ' . $r['table'] : '' }}</td></tr></table>
        @endif
        <hr>

        @foreach ($r['lines'] as $line)
            <div>{{ $line['name'] }}</div>
            <table class="row"><tr><td>&nbsp;&nbsp;{{ $line['qty'] }} x {{ number_format((float) $line['unit_price'], 0, ',', '.') }}</td><td class="r">{{ $minus }}{{ $rp($line['line_total']) }}</td></tr></table>
            @if (! empty($line['note']))
                <div class="note">* {{ $line['note'] }}</div>
            @endif
        @endforeach
        <hr>

        <table class="row"><tr><td>Subtotal</td><td class="r">{{ $minus }}{{ $rp($r['subtotal']) }}</td></tr></table>
        @if (! $isReturn)
            <table class="row"><tr><td>Pajak ({{ $r['tax_rate'] }}%)</td><td class="r">{{ $rp($r['tax']) }}</td></tr></table>
            <table class="row"><tr><td>Service ({{ $r['service_rate'] }}%)</td><td class="r">{{ $rp($r['service']) }}</td></tr></table>
        @else
            <table class="row"><tr><td>Pajak</td><td class="r">-{{ $rp($r['tax']) }}</td></tr></table>
            <table class="row"><tr><td>Service</td><td class="r">-{{ $rp($r['service']) }}</td></tr></table>
        @endif
        <hr class="double">
        <table class="row b big"><tr><td>{{ $isReturn ? 'DIKEMBALIKAN' : 'TOTAL' }}</td><td class="r">{{ $minus }}{{ $rp($r['total']) }}</td></tr></table>
        <hr class="double">

        @if ($isReturn)
            <table class="row"><tr><td>Dana via</td><td class="r">{{ $r['refund_method'] }}</td></tr></table>
            <table class="row"><tr><td>Makanan</td><td class="r">{{ $r['mode'] }}</td></tr></table>
            <div class="small">Alasan: {{ $r['reason'] }}</div>
        @else
            <table class="row"><tr><td>Bayar ({{ $r['payment_method'] }})</td><td class="r">{{ $rp($r['amount_paid']) }}</td></tr></table>
            @if ((float) $r['change'] > 0)
                <table class="row"><tr><td>Kembali</td><td class="r">{{ $rp($r['change']) }}</td></tr></table>
            @endif

            @if (! empty($r['returns']))
                <hr>
                @foreach ($r['returns'] as $ret)
                    <table class="row small"><tr><td>Retur {{ $ret['number'] }}</td><td class="r">-{{ $rp($ret['total']) }}</td></tr></table>
                @endforeach
                <table class="row b"><tr><td>Total bersih</td><td class="r">{{ $rp($r['net_total']) }}</td></tr></table>
            @endif
        @endif

        <hr>
        <div class="c small">{{ $r['footer'] }}</div>
    </div>

    @if ($this->autoPrint())
        <div x-data x-init="setTimeout(() => { $wire.browserPrinted(); window.print(); }, 400)"></div>
    @endif
</x-filament-panels::page>