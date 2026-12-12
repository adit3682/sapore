<x-filament-widgets::widget>
    @php
        $roleLabels = [
            'manager' => 'Manager',
            'chef' => 'Chef',
            'inventory' => 'Inventory',
            'cashier' => 'Kasir',
        ];
        $accounts = $this->accounts();
    @endphp

    <x-filament::section
        heading="Masuk sebagai Akun Staf"
        description="Pilih akun di bawah untuk langsung masuk ke tampilan & hak akses peran tersebut. Sesi tetap terdeteksi sebagai Owner."
    >
        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:14px">
            <div style="display:flex;flex-wrap:wrap;gap:6px">
                @foreach ($this->roleTabs() as $key => $label)
                    @php $active = $this->roleFilter === $key; @endphp
                    <button
                        type="button"
                        wire:click="$set('roleFilter', '{{ $key }}')"
                        style="padding:6px 12px;border-radius:9999px;font-size:.8rem;font-weight:600;cursor:pointer;border:1px solid {{ $active ? '#1e3a5f' : '#d1d5db' }};background:{{ $active ? '#1e3a5f' : '#ffffff' }};color:{{ $active ? '#ffffff' : '#374151' }}"
                    >
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            <input
                type="search"
                wire:model.live.debounce.250ms="search"
                placeholder="Cari nama, email, atau cabang..."
                style="min-width:230px;padding:6px 12px;border-radius:8px;border:1px solid #d1d5db;font-size:.85rem;background:#ffffff"
            />
        </div>

        @if ($accounts->isEmpty())
            <p style="font-size:.85rem;opacity:.7;margin:4px 0">Tidak ada akun staf aktif yang cocok dengan filter.</p>
        @else
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(16.5rem,1fr));gap:10px">
                @foreach ($accounts as $acc)
                    @php
                        $rVal = $acc->role instanceof \BackedEnum ? $acc->role->value : (string) $acc->role;
                        $rLabel = $roleLabels[$rVal] ?? ucfirst($rVal);
                    @endphp
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px;border:1px solid #e5e7eb;border-radius:10px;background:#fafafa">
                        <div style="min-width:0">
                            <div style="font-weight:600;font-size:.9rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="{{ $acc->name }}">
                                {{ $acc->name }}
                            </div>
                            <div style="font-size:.78rem;color:#4b5563;margin-top:2px">
                                <span style="font-weight:600;color:#1e3a5f">{{ $rLabel }}</span>
                                &bull; {{ $acc->branch?->name ?? 'Tanpa cabang' }}
                            </div>
                            <div style="font-size:.74rem;color:#6b7280;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="{{ $acc->email }}">
                                {{ $acc->email }}
                            </div>
                        </div>

                        <form method="POST" action="{{ route('impersonate.start', $acc) }}" style="flex-shrink:0">
                            @csrf
                            <button
                                type="submit"
                                style="padding:6px 12px;border-radius:8px;border:none;background:#1e3a5f;color:#ffffff;font-size:.8rem;font-weight:600;cursor:pointer"
                            >
                                Masuk
                            </button>
                        </form>
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>