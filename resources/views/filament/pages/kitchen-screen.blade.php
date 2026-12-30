@php
    $tickets = $this->tickets();
    $cols = [
        'new' => ['Baru', '#c26944'],
        'preparing' => ['Diproses', '#1a365d'],
        'ready' => ['Siap', '#3f7a55'],
    ];
    $cancelled = $tickets->where('status', 'cancelled');
    $typeLabel = ['dine_in' => 'Dine In', 'take_away' => 'Take Away'];
@endphp

<x-filament-panels::page>
    <style>
        .ks-tabs { display: flex; gap: 8px; margin-bottom: 12px; }
        .ks-tab { border: 1px solid #d9d2c7; background: #fffdfa; border-radius: 999px; padding: 6px 16px; font-size: 13px; cursor: pointer; color: #232d37; }
        .ks-tab.active { background: #1a365d; border-color: #1a365d; color: #fff; font-weight: 600; }
        .ks-board { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; align-items: start; }
        @media (max-width: 900px) { .ks-board { grid-template-columns: 1fr; } }
        .ks-col h3 { font-weight: 700; font-size: 15px; margin-bottom: 8px; display: flex; justify-content: space-between; }
        .ks-card { background: #fffdfa; border: 1px solid #e6dfd3; border-left: 6px solid var(--c); border-radius: 12px; padding: 12px; margin-bottom: 10px; color: #232d37; }
        .ks-card.late { background: #fdf3f0; }
        .ks-card.cancel { border-left-color: #b94a48; background: #fdf0ee; }
        .ks-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; }
        .ks-no { font-weight: 800; font-size: 15px; }
        .ks-meta { color: #64707d; font-size: 12px; margin-top: 2px; }
        .ks-line { font-size: 17px; font-weight: 700; margin-top: 8px; }
        .ks-note { font-size: 14px; font-weight: 700; color: #a8552f; }
        .ks-from { font-size: 11px; color: #64707d; font-weight: 400; }
        .ks-warn { background: #fff0c9; border: 1px solid #e6cf8e; color: #6b4d0b; border-radius: 8px; padding: 6px 8px; margin-top: 8px; font-size: 13px; font-weight: 600; }
        .ks-warn.red { background: #f7d9d5; border-color: #e0b4ae; color: #8a2b25; }
        .ks-actions { display: flex; gap: 6px; margin-top: 10px; flex-wrap: wrap; }
        .ks-btn { border: 0; border-radius: 8px; padding: 8px 14px; font-weight: 700; font-size: 13px; cursor: pointer; color: #fff; background: var(--c); }
        .ks-btn.ghost { background: #fff; color: #232d37; border: 1px solid #d9d2c7; }
        .ks-empty { color: #64707d; font-size: 13px; padding: 14px 0; }
    </style>

    <div x-data="{}" x-on:kitchen-beep.window="window.saporeKitchenBeep && window.saporeKitchenBeep()" wire:poll.5s="refreshBoard">

        @if ($this->canSwitch())
            <div class="ks-tabs">
                <button type="button" class="ks-tab {{ $this->station() === 'food' ? 'active' : '' }}" wire:click="setStation('food')">Dapur</button>
                <button type="button" class="ks-tab {{ $this->station() === 'drink' ? 'active' : '' }}" wire:click="setStation('drink')">Bar</button>
            </div>
        @endif

        @foreach ($cancelled as $t)
            <div class="ks-card cancel" style="--c:#b94a48" wire:key="c-{{ $t->id }}">
                <div class="ks-head"><span class="ks-no">{{ $t->order->number }}</span><span class="ks-meta">{{ $t->order->table_label ?: ($typeLabel[$t->order->order_type] ?? '') }}</span></div>
                <div class="ks-warn red">PESANAN DIBATALKAN — jangan dikerjakan</div>
                @foreach ($t->lines ?? [] as $l)
                    <div class="ks-meta" style="text-decoration:line-through">{{ $l['qty'] }}x {{ $l['name'] }}{{ ! empty($l['note']) ? ' ('.$l['note'].')' : '' }}</div>
                @endforeach
                <div class="ks-actions"><button type="button" class="ks-btn ghost" wire:click="closeCancelled({{ $t->id }})">Mengerti</button></div>
            </div>
        @endforeach

        <div class="ks-board">
            @foreach ($cols as $status => [$label, $color])
                @php $list = $tickets->where('status', $status); @endphp
                <div class="ks-col">
                    <h3><span>{{ $label }}</span><span style="color:{{ $color }}">{{ $list->count() }}</span></h3>
                    @forelse ($list as $t)
                        @php
                            $o = $t->order;
                            $mins = (int) $t->created_at->diffInMinutes(now());
                            $late = $status !== 'ready' && $mins >= 15;
                            $payload = [
                                'title' => 'SAPORE '.\App\Models\KitchenTicket::STATIONS[$t->station],
                                'number' => $o->number, 'time' => $t->created_at->format('H:i'),
                                'where' => $o->table_label ?: ($typeLabel[$o->order_type] ?? ''), 'type' => $typeLabel[$o->order_type] ?? '',
                                'customer' => $o->customer_name, 'lines' => $t->lines ?? [],
                            ];
                        @endphp
                        <div class="ks-card {{ $late ? 'late' : '' }}" style="--c:{{ $color }}" wire:key="t-{{ $t->id }}-{{ $t->status }}">
                            <div class="ks-head">
                                <span class="ks-no">{{ $o->number }}</span>
                                <span class="ks-meta" style="{{ $late ? 'color:#b94a48;font-weight:700' : '' }}">{{ $mins }} mnt</span>
                            </div>
                            <div class="ks-meta">
                                <strong>{{ $o->table_label ?: ($typeLabel[$o->order_type] ?? '') }}</strong>
                                @if ($o->customer_name) · {{ $o->customer_name }} @endif
                                · {{ $typeLabel[$o->order_type] ?? '' }}
                                @if ($o->cashier) · {{ $o->cashier->name }} @endif
                                @if (\App\Support\Access::isCentral(auth()->user())) · {{ $o->branch?->name }} @endif
                            </div>

                            @if ($t->changes)
                                <div class="ks-warn">PESANAN BERUBAH: {{ implode(', ', $t->changes) }}
                                    <div style="margin-top:6px"><button type="button" class="ks-btn ghost" wire:click="acknowledge({{ $t->id }})">Sudah dibaca</button></div>
                                </div>
                            @endif

                            @foreach ($t->lines ?? [] as $l)
                                <div class="ks-line">
                                    {{ $l['qty'] }}x {{ $l['name'] }}
                                    @if (! empty($l['note'])) <div class="ks-note">» {{ $l['note'] }}</div> @endif
                                    @if (! empty($l['from'])) <div class="ks-from">Paket {{ $l['from'] }}</div> @endif
                                </div>
                            @endforeach

                            <div class="ks-actions">
                                @if ($status === 'new')
                                    <button type="button" class="ks-btn" wire:click="start({{ $t->id }})">Mulai</button>
                                @endif
                                @if ($status !== 'ready')
                                    <button type="button" class="ks-btn" style="--c:#3f7a55" wire:click="ready({{ $t->id }})">Siap</button>
                                @else
                                    <button type="button" class="ks-btn" wire:click="served({{ $t->id }})">Sudah diantar</button>
                                @endif
                                @if ($this->hasStationPrinter($o->branch_id))
                                    <button type="button" class="ks-btn ghost" wire:click="printTicket({{ $t->id }})" wire:loading.attr="disabled" wire:target="printTicket({{ $t->id }})">Cetak Printer</button>
                                    <button type="button" class="ks-btn ghost" x-on:click="window.saporePrintTicket && window.saporePrintTicket({{ \Illuminate\Support\Js::from($payload) }})">Browser</button>
                                @else
                                    <button type="button" class="ks-btn ghost" x-on:click="window.saporePrintTicket && window.saporePrintTicket({{ \Illuminate\Support\Js::from($payload) }})">Cetak</button>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="ks-empty">Tidak ada pesanan.</p>
                    @endforelse
                </div>
            @endforeach
        </div>
    </div>

    <script>
        window.saporeKitchenBeep = function () {
            try {
                var c = new (window.AudioContext || window.webkitAudioContext)();
                var o = c.createOscillator();
                var g = c.createGain();
                o.connect(g);
                g.connect(c.destination);
                o.frequency.value = 880;
                g.gain.value = 0.15;
                o.start();
                setTimeout(function () { o.stop(); c.close(); }, 350);
            } catch (e) {}
        };

        window.saporePrintTicket = function (t) {
            var f = document.createElement('iframe');
            f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
            document.body.appendChild(f);

            var doc = f.contentDocument;
            doc.open();
            doc.close();

            var meta = doc.createElement('meta');
            meta.setAttribute('charset', 'utf-8');
            doc.head.appendChild(meta);

            var style = doc.createElement('style');
            style.textContent =
                '@page { margin: 2mm }' +
                'body { font-family: monospace; width: 70mm; font-size: 13px; margin: 0 }' +
                'h1 { font-size: 20px; text-align: center; margin: 4px 0 }' +
                'hr { border: 0; border-top: 1px dashed #000 }' +
                '.l { font-size: 16px; margin: 6px 0 }' +
                '.n { font-size: 14px }' +
                '.f { font-size: 11px }' +
                '.m { display: flex; justify-content: space-between }';
            doc.head.appendChild(style);

            var title = doc.createElement('h1');
            title.textContent = t.title || '';
            doc.body.appendChild(title);
            doc.body.appendChild(doc.createElement('hr'));

            var rowNo = doc.createElement('div');
            rowNo.className = 'm';
            var bNo = doc.createElement('b');
            bNo.textContent = t.number || '';
            var sTime = doc.createElement('span');
            sTime.textContent = t.time || '';
            rowNo.appendChild(bNo);
            rowNo.appendChild(sTime);
            doc.body.appendChild(rowNo);

            var rowWhere = doc.createElement('div');
            rowWhere.className = 'm';
            var sWhere = doc.createElement('span');
            sWhere.textContent = t.where || '';
            var sType = doc.createElement('span');
            sType.textContent = t.type || '';
            rowWhere.appendChild(sWhere);
            rowWhere.appendChild(sType);
            doc.body.appendChild(rowWhere);

            if (t.customer) {
                var cust = doc.createElement('div');
                var custB = doc.createElement('b');
                custB.textContent = 'Pemesan: ' + t.customer;
                cust.appendChild(custB);
                doc.body.appendChild(cust);
            }

            doc.body.appendChild(doc.createElement('hr'));

            (t.lines || []).forEach(function (l) {
                var line = doc.createElement('div');
                line.className = 'l';
                var main = doc.createElement('b');
                main.textContent = (l.qty == null ? '' : l.qty) + 'x ' + (l.name || '');
                line.appendChild(main);

                if (l.note) {
                    var note = doc.createElement('div');
                    note.className = 'n';
                    note.textContent = '\u00BB ' + l.note;
                    line.appendChild(note);
                }
                if (l.from) {
                    var from = doc.createElement('div');
                    from.className = 'f';
                    from.textContent = 'Paket ' + l.from;
                    line.appendChild(from);
                }
                doc.body.appendChild(line);
            });

            doc.body.appendChild(doc.createElement('hr'));

            setTimeout(function () {
                f.contentWindow.focus();
                f.contentWindow.print();
                setTimeout(function () { f.remove(); }, 3000);
            }, 150);
        };
    </script>
</x-filament-panels::page>
