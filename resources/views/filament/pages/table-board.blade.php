<x-filament-panels::page>
    <div wire:poll.15s>
        @if (! $this->enabled())
            <x-filament::section>
                Manajemen meja belum aktif. Aktifkan di <b>Pengaturan &gt; Pengaturan Usaha</b>, lalu isi daftar meja di <b>Penjualan &gt; Meja</b>.
            </x-filament::section>
        @else
            @php $c = $this->counts(); @endphp
            <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:12px">
                <span style="padding:4px 12px;border-radius:999px;background:#e6f2ea;color:#3f7a55;font-weight:600">Kosong {{ $c['free'] }}</span>
                <span style="padding:4px 12px;border-radius:999px;background:#f8e9df;color:#a8552f;font-weight:600">Terisi {{ $c['occupied'] }}</span>
                <span style="opacity:.6">dari {{ $c['total'] }} meja · diperbarui otomatis tiap 15 detik</span>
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
                    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px">
                        @foreach ($tables as $t)
                            @php
                                $o = $t->openOrder;
                                $url = $o
                                    ? \App\Filament\Pages\PosPage::getUrl(['order' => $o->id])
                                    : \App\Filament\Pages\PosPage::getUrl(['table' => $t->id]);
                            @endphp
                            <a href="{{ $url }}" style="display:block;text-decoration:none;color:inherit;border-radius:12px;padding:12px;border:1px solid {{ $o ? '#e0b79f' : '#bcd8c5' }};background:{{ $o ? '#fbf1ea' : '#f0f8f3' }}">
                                <div style="font-weight:700">{{ $t->name }}</div>
                                <div style="font-size:12px;opacity:.7">{{ $t->capacity }} kursi</div>
                                @if ($o)
                                    <div style="font-size:12px;margin-top:6px;color:#a8552f;font-weight:600">{{ $o->number }}</div>
                                    <div style="font-size:12px;opacity:.8">Rp {{ number_format((float) $o->total, 0, ',', '.') }} · {{ $o->created_at->diffForHumans(null, true, true) }}</div>
                                @else
                                    <div style="font-size:12px;margin-top:6px;color:#3f7a55;font-weight:600">Kosong</div>
                                @endif
                            </a>
                        @endforeach
                    </div>
                </x-filament::section>
            @empty
                <x-filament::section>Belum ada meja aktif di cabang ini. Tambahkan di <b>Penjualan &gt; Meja</b>.</x-filament::section>
            @endforelse
        @endif
    </div>
</x-filament-panels::page>
