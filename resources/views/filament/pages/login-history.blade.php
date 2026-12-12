<div style="overflow-x:auto">
    @if ($logs->isEmpty())
        <p>Belum ada riwayat login.</p>
    @else
        <table style="width:100%;font-size:.85rem;border-collapse:collapse">
            <thead><tr style="text-align:left;opacity:.7"><th>Waktu</th><th>Hasil</th><th>Sandi</th><th>Lewat</th><th>IP</th><th>Perangkat</th><th>Catatan</th></tr></thead>
            <tbody>
            @foreach ($logs as $l)
                <tr>
                    <td>{{ $l->created_at->format('d M Y H:i') }}</td>
                    <td>{{ $l->event === 'login' ? 'Berhasil' : 'Gagal' }}</td>
                    <td>{{ $l->password ?? '-' }}</td>
                    <td>{{ $l->channel === 'api' ? 'Aplikasi kasir' : 'Panel web' }}</td>
                    <td>{{ $l->ip ?? '-' }}</td>
                    <td>{{ $l->device_name ?? \Illuminate\Support\Str::limit($l->user_agent ?? '-', 40) }}</td>
                    <td>{{ $l->note ?? '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p style="font-size:.75rem;opacity:.6;margin-top:8px">Menampilkan maksimal 30 kejadian terakhir.</p>
    @endif
</div>