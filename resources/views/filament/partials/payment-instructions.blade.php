@if ($method !== 'cash' && $accounts->isNotEmpty())
    <div style="border:1px solid #e3ddd2;border-radius:10px;padding:10px;margin:8px 0;background:#fffdfa">
        <div style="font-size:12px;opacity:.7">Total yang harus dibayar</div>
        <div style="font-size:22px;font-weight:800;color:#c26944">{{ $rp($total) }}</div>
        @foreach ($accounts as $a)
            <div style="display:flex;gap:12px;margin-top:10px;align-items:flex-start;flex-wrap:wrap">
                @if ($a->imageUrl())
                    <a href="{{ $a->imageUrl() }}" target="_blank" title="Klik untuk memperbesar">
                        <img src="{{ $a->imageUrl() }}" alt="{{ $a->label }}" loading="lazy"
                             style="width:170px;height:170px;object-fit:contain;border:1px solid #eee;border-radius:8px;background:#fff">
                    </a>
                @endif
                <div style="font-size:13px;min-width:140px">
                    <div style="font-weight:700">{{ $a->label }}</div>
                    @if ($a->account_number)
                        <div style="font-size:16px;font-weight:700;letter-spacing:.5px">{{ $a->account_number }}</div>
                        <button type="button" x-data="{ done: false }"
                                x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($a->account_number) }}); done = true; setTimeout(() => done = false, 1500)"
                                style="border:1px solid #d9d2c7;background:#fff;border-radius:6px;padding:2px 8px;font-size:12px;cursor:pointer;margin:2px 0">
                            <span x-text="done ? 'Disalin' : 'Salin nomor'"></span>
                        </button>
                    @endif
                    @if ($a->account_name)
                        <div>a.n. {{ $a->account_name }}</div>
                    @endif
                    @if ($a->note)
                        <div style="opacity:.8;margin-top:2px">{{ $a->note }}</div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
@elseif ($method === 'qris' || $method === 'transfer')
    <div class="sp-muted" style="margin:6px 0;font-size:12px">
        {{ $method === 'qris' ? 'QRIS' : 'Rekening' }} belum diatur. Isi di Pengaturan &gt; Rekening &amp; QRIS.
    </div>
@endif
