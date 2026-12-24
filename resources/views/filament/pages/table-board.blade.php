<x-filament-panels::page>
    <div wire:poll.10s>
        @if (! $this->enabled())
            <x-filament::section>
                Manajemen meja dimatikan di <b>Pengaturan &gt; Pengaturan Usaha</b>. Nyalakan di sana, atau tambahkan meja di <b>Penjualan &gt; Meja</b> (menyala otomatis).
            </x-filament::section>
        @else
            @php $c = $this->counts(); $canRelease = \App\Support\Access::can(auth()->user(), 'table_status', 'update'); @endphp
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:12px">
                <span style="padding:4px 12px;border-radius:999px;background:#e6f2ea;color:#3f7a55;font-weight:600">Kosong {{ $c['free'] }}</span>
                <span style="padding:4px 12px;border-radius:999px;background:#f8e9df;color:#a8552f;font-weight:600">Menunggu bayar {{ $c['open'] }}</span>
                <span style="padding:4px 12px;border-radius:999px;background:#fbefc9;color:#8a6410;font-weight:600">Terisi {{ $c['seated'] }}</span>
                <span style="opacity:.6">dari {{ $c['total'] }} meja · diperbarui tiap 10 detik</span>
                @if ($this->branchChoices())
                    <select wire:model.live="branchId" style="margin-left:auto;border:1px solid #d9d2c7;border-radius:8px;padding:6px 10px">
                        @foreach ($this->branchChoices() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                @endif
            </div>

            @forelse ($this->groups() as $area => $tables)
                <x-filament::section :heading="$area" style="margin-bottom:12px">
                    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:10px">
                        @foreach ($tables as $t)
                            @php
                                $state = $t->occupancy();
                                $o = $t->heldOrder;
                                $url = $o
                                    ? \App\Filament\Pages\PosPage::getUrl($state === 'open' ? ['order' => $o->id] : ['table' => $t->id])
                                    : \App\Filament\Pages\PosPage::getUrl(['table' => $t->id]);
                                [$bg, $bd, $fg] = match ($state) {
                                    'open' => ['#fbf1ea', '#e0b79f', '#a8552f'],
                                    'seated' => ['#fdf6e0', '#e6cf8e', '#8a6410'],
                                    default => ['#f0f8f3', '#bcd8c5', '#3f7a55'],
                                };
                            @endphp
                            <div style="border-radius:12px;border:1px solid {{ $bd }};background:{{ $bg }};padding:12px">
                                <a href="{{ $url }}" style="display:block;text-decoration:none;color:inherit">
                                    <div style="font-weight:700">{{ $t->name }}</div>
                                    <div style="font-size:12px;opacity:.7">{{ $t->capacity }} kursi</div>
                                    @if ($state === 'open')
                                        <div style="font-size:12px;margin-top:6px;color:{{ $fg }};font-weight:600">Menunggu bayar · {{ $o->number }}</div>
                                        @if ($o->customer_name)<div style="font-size:12px;font-weight:600">{{ $o->customer_name }}</div>@endif
                                        <div style="font-size:12px;opacity:.8">Rp {{ number_format((float) $o->total, 0, ',', '.') }} · {{ $o->created_at->diffForHumans(null, true, true) }}</div>
                                    @elseif ($state === 'seated')
                                        <div style="font-size:12px;margin-top:6px;color:{{ $fg }};font-weight:600">Terisi · sudah bayar</div>
                                        <div style="font-size:12px;opacity:.8">{{ $o->number }} · {{ ($o->paid_at ?? $o->created_at)->diffForHumans(null, true, true) }}</div>
                                    @else
                                        <div style="font-size:12px;margin-top:6px;color:{{ $fg }};font-weight:600">Kosong</div>
                                    @endif
                                </a>
                                @if ($state === 'seated' && $canRelease)
                                    <button type="button" wire:click="releaseTable({{ $t->id }})" wire:confirm="Pelanggan {{ $t->name }} sudah pergi? Meja akan dikosongkan."
                                            style="margin-top:8px;width:100%;border:1px solid {{ $bd }};background:#fff;border-radius:8px;padding:4px 8px;font-size:12px;cursor:pointer">
                                        Kosongkan
                                    </button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </x-filament::section>
            @empty
                <x-filament::section>Belum ada meja aktif di cabang ini. Tambahkan di <b>Penjualan &gt; Meja</b>.</x-filament::section>
            @endforelse
        @endif
    </div>
</x-filament-panels::page>
