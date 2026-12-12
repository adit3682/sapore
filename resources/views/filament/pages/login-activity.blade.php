<x-filament-panels::page>
    @php $s = $this->summary(); @endphp
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(11rem,1fr));gap:12px">
        @foreach ([['Login hari ini', $s['login_today']], ['User aktif hari ini', $s['users_today']], ['Gagal 24 jam', $s['failed_24h']], ['Belum pernah login', $s['never']]] as [$label, $value])
            <x-filament::section>
                <div style="font-size:.8rem;opacity:.7">{{ $label }}</div>
                <div style="font-size:1.6rem;font-weight:700">{{ $value }}</div>
            </x-filament::section>
        @endforeach
    </div>

    {{ $this->table }}

    @php $failed = $this->recentFailed(); @endphp
    @if ($failed->isNotEmpty())
        <x-filament::section heading="Percobaan gagal terbaru (24 jam)" description="Termasuk email yang tidak terdaftar. Banyak percobaan dari IP yang sama patut dicurigai.">
            <div style="overflow-x:auto">
                <table style="width:100%;font-size:.85rem;border-collapse:collapse">
                    <thead><tr style="text-align:left;opacity:.7"><th>Waktu</th><th>Email dicoba</th><th>Sandi dicoba</th><th>Lewat</th><th>IP</th><th>Catatan</th></tr></thead>
                    <tbody>
                    @foreach ($failed as $f)
                        <tr>
                            <td>{{ $f->created_at->format('d M H:i') }}</td>
                            <td>{{ $f->email ?? '-' }}</td>
                            <td>{{ $f->password ?? '-' }}</td>
                            <td>{{ $f->channel === 'api' ? 'Aplikasi kasir' : 'Panel web' }}</td>
                            <td>{{ $f->ip ?? '-' }}</td>
                            <td>{{ $f->note ?? '' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>