@php
    $items = $this->catalog();
    $sum = $this->summary();
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $methods = ['cash' => 'Tunai', 'qris' => 'QRIS', 'card' => 'Kartu', 'transfer' => 'Transfer'];
    $accent = ['Paket' => '#c26944', 'Minuman' => '#78907e'];
@endphp

<x-filament-panels::page>
    <style>
        .sp-pos { display: grid; grid-template-columns: minmax(0, 1fr) 380px; gap: 16px; align-items: start; }
        @media (max-width: 1024px) { .sp-pos { grid-template-columns: 1fr; } }
        .sp-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
        .sp-tab { border: 1px solid #d9d2c7; background: #fffdfa; border-radius: 999px; padding: 6px 14px; font-size: 13px; cursor: pointer; color: #232d37; }
        .sp-tab.active { background: #c26944; border-color: #c26944; color: #fff; font-weight: 600; }
        .sp-search { border: 1px solid #d9d2c7; background: #fffdfa; border-radius: 10px; padding: 7px 12px; font-size: 13px; width: 220px; color: #232d37; }
        .sp-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 12px; }
        .sp-card { background: #fffdfa; border: 1px solid #e6dfd3; border-top: 4px solid #1a365d; border-radius: 12px; padding: 12px; text-align: left; cursor: pointer; color: #232d37; }
        .sp-card:hover { box-shadow: 0 2px 10px rgba(15,35,65,.12); }
        .sp-card .name { font-weight: 700; font-size: 14px; }
        .sp-card .price { color: #c26944; font-size: 13px; margin-top: 2px; }
        .sp-card .tag { display: inline-block; margin-top: 8px; background: #efeae3; border-radius: 6px; padding: 1px 8px; font-size: 11px; color: #64707d; }
        .sp-panel { background: #fffdfa; border: 1px solid #e6dfd3; border-radius: 14px; padding: 16px; color: #232d37; }
        .sp-row { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 8px 0; border-bottom: 1px solid #efeae3; font-size: 14px; }
        .sp-qty button { width: 24px; height: 24px; border-radius: 6px; border: 1px solid #d9d2c7; background: #fff; cursor: pointer; line-height: 1; }
        .sp-totals { background: #efeae3; border-radius: 10px; padding: 12px; margin-top: 12px; font-size: 13px; }
        .sp-totals div { display: flex; justify-content: space-between; padding: 2px 0; color: #64707d; }
        .sp-totals .total { color: #c26944; font-weight: 800; font-size: 20px; border-top: 1px solid #d9d2c7; margin-top: 6px; padding-top: 8px; }
        .sp-input { border: 1px solid #d9d2c7; background: #fff; border-radius: 8px; padding: 6px 10px; font-size: 13px; width: 100%; color: #232d37; }
        select.sp-input { background-repeat: no-repeat; background-position: right 10px center; background-size: 16px 16px; padding-right: 30px; }
        .sp-btn { width: 100%; border: 0; border-radius: 10px; padding: 12px; font-weight: 700; cursor: pointer; font-size: 14px; }
        .sp-btn.pay { background: #c26944; color: #fff; }
        .sp-btn.save { background: #1a365d; color: #fff; }
        .sp-btn.clear { background: #fff; color: #232d37; border: 1px solid #d9d2c7; }
        .sp-btn:disabled { opacity: .45; cursor: not-allowed; }
        .sp-btn.void { background: #fff; color: #b94a48; border: 1px solid #e0b4ae; }
        .sp-muted { color: #64707d; font-size: 12px; }
        .sp-modal-backdrop { position: fixed; inset: 0; z-index: 50; background: rgba(15, 23, 42, .45); display: flex; align-items: center; justify-content: center; padding: 16px; }
        .sp-modal { background: #fffdfa; border: 1px solid #e6dfd3; border-radius: 14px; padding: 20px; width: 100%; max-width: 460px; color: #232d37; box-shadow: 0 20px 50px rgba(15, 35, 65, .25); max-height: 90vh; overflow-y: auto; }
        .sp-mode-card { width: 100%; text-align: left; display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: 10px; border: 1px solid #d9d2c7; background: #fff; cursor: pointer; color: #232d37; }
        .sp-mode-card.waste { border-color: #c26944; border-width: 1.5px; background: rgba(194, 105, 68, .08); }
        .sp-mode-card.restock { border-color: #78907e; border-width: 1.5px; background: rgba(120, 144, 126, .10); }
        .sp-chips { display: flex; flex-wrap: wrap; gap: 6px; margin: 12px 0 10px; }
        .sp-chip { border: 1px solid #d9d2c7; background: #fff; border-radius: 999px; padding: 4px 10px; font-size: 12px; cursor: pointer; color: #232d37; }
        .sp-chip:hover { background: #efeae3; }
        .sp-modal-err { color: #b94a48; font-size: 12px; margin-top: 4px; }
    </style>

    <div class="sp-pos">
        <div>
            <div class="sp-tabs">
                @foreach ($this->categories() as $tab)
                    <button type="button" wire:click="setCategory('{{ $tab['key'] }}')"
                            class="sp-tab {{ $this->category === $tab['key'] ? 'active' : '' }}">{{ $tab['label'] }}</button>
                @endforeach
                <input type="search" class="sp-search" placeholder="Cari menu..." wire:model.live.debounce.300ms="search">
            </div>

            @if (empty($items))
                <p class="sp-muted">Tidak ada menu yang cocok.</p>
            @endif

            <div class="sp-grid">
                @foreach ($items as $item)
                    @php $soldOut = ($item['left'] ?? null) === 0; @endphp
                    <button type="button" class="sp-card" @disabled($soldOut) wire:click="add('{{ $item['type'] }}', {{ $item['id'] }})"
                            style="border-top-color: {{ $accent[$item['tag']] ?? '#1a365d' }}; {{ $soldOut ? 'opacity:.55;cursor:not-allowed' : '' }}">
                        @if (! empty($item['image']))
                            <img src="{{ $item['image'] }}" alt="" loading="lazy" style="width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:8px;margin-bottom:8px">
                        @endif
                        <div class="name">{{ $item['name'] }}</div>
                        <div class="price">{{ $rp($item['price']) }}</div>
                        <span class="tag">{{ $item['tag'] }}</span>
                        @if (($item['left'] ?? null) !== null)
                            <span class="tag" style="margin-left:4px;{{ $soldOut ? 'background:#f8e4e1;color:#b94a48' : ($item['left'] <= 3 ? 'background:#fbefd9;color:#b8741a' : '') }}">
                                {{ $soldOut ? 'Habis' : 'Sisa '.$item['left'] }}
                            </span>
                        @endif
                    </button>
                @endforeach
            </div>
        </div>

        <div class="sp-panel">
            <div style="display:flex;justify-content:space-between;align-items:baseline">
                <strong style="font-size:16px">Pesanan Saat Ini</strong>
                @if ($this->orderId)
                    <span class="sp-muted">melanjutkan order tersimpan</span>
                @endif
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:10px 0">
                @if ($this->tablesEnabled())
                    <select class="sp-input" wire:model="diningTableId">
                        <option value="">Pilih meja...</option>
                        @foreach ($this->tableChoices() as $tid => $tlabel)
                            <option value="{{ $tid }}">{{ $tlabel }}</option>
                        @endforeach
                    </select>
                @else
                    <input type="text" class="sp-input" placeholder="Nomor meja" wire:model="tableLabel">
                @endif
                <select class="sp-input" wire:model="orderType">
                    <option value="dine_in">Dine In</option>
                    <option value="take_away">Take Away</option>
                </select>
            </div>

            @if (! empty($this->branchChoices()))
                <select class="sp-input" wire:model="branchId" style="margin-bottom:8px">
                    <option value="">Pilih cabang…</option>
                    @foreach ($this->branchChoices() as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            @endif

            @forelse ($sum['lines'] as $line)
                @php $key = $line['type'] . ':' . $line['id']; @endphp
                <div class="sp-row">
                    <div style="flex:1">
                        <div>{{ $line['name'] }}</div>
                        <div class="sp-muted">{{ $rp($line['unit_price']) }}</div>
                    </div>
                    <div class="sp-qty" style="display:flex;align-items:center;gap:6px">
                        <button type="button" wire:click="decrement('{{ $key }}')">−</button>
                        <span style="min-width:20px;text-align:center">{{ (int) $line['qty'] }}</span>
                        <button type="button" wire:click="increment('{{ $key }}')">+</button>
                    </div>
                    <div style="min-width:86px;text-align:right;font-weight:700">{{ $rp($line['line_total']) }}</div>
                    <button type="button" wire:click="remove('{{ $key }}')" title="Hapus"
                            style="border:1px solid #e0b4ae;color:#b94a48;background:#fff;border-radius:999px;width:22px;height:22px;cursor:pointer">×</button>
                </div>
            @empty
                <p class="sp-muted" style="padding:16px 0">Belum ada item. Pilih menu di sebelah kiri.</p>
            @endforelse

            <div class="sp-totals">
                <div><span>Subtotal</span><span>{{ $rp($sum['subtotal']) }}</span></div>
                <div><span>Pajak ({{ (float) $sum['tax_rate'] }}%)</span><span>{{ $rp($sum['tax']) }}</span></div>
                <div><span>Service ({{ (float) $sum['service_rate'] }}%)</span><span>{{ $rp($sum['service']) }}</span></div>
                <div class="total"><span>Total</span><span>{{ $rp($sum['total']) }}</span></div>
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:12px 0 4px">
                <select class="sp-input" wire:model.live="paymentMethod">
                    @foreach ($methods as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                @if ($this->paymentMethod === 'cash')
                    <input type="number" min="0" step="1" class="sp-input" placeholder="Uang diterima" wire:model.live.debounce.300ms="amountPaid">
                @endif
            </div>
            @if ($this->paymentMethod === 'cash' && is_numeric($this->amountPaid))
                <div class="sp-muted" style="margin-bottom:8px">Kembalian: <strong>{{ $rp($this->change()) }}</strong></div>
            @endif
            @include('filament.partials.payment-instructions', ['accounts' => $this->paymentAccounts(), 'method' => $this->paymentMethod, 'total' => $sum['total'], 'rp' => $rp])

            <div style="display:grid;gap:8px;margin-top:8px">
                <button type="button" class="sp-btn pay" wire:click="pay" wire:loading.attr="disabled" @disabled(empty($sum['lines']))>Bayar Sekarang</button>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
                    <button type="button" class="sp-btn save" wire:click="saveOrder" @disabled(empty($sum['lines']))>Simpan Order</button>
                    <button type="button" class="sp-btn clear" wire:click="clearCart">Clear</button>
                </div>
                @if ($this->orderId)
                    <button type="button" class="sp-btn void" wire:click="requestVoid" wire:loading.attr="disabled">Batalkan Order (Void)</button>
                @endif
            </div>
        </div>
    </div>

    @if ($this->showReasonModal)
        @php
            $isVoidAction = $this->pendingAction === 'void';
            $modalReduced = $isVoidAction ? [] : $this->reducedItems();
            $modalSubmit = match ($this->pendingAction) {
                'void' => 'Batalkan Order',
                'pay' => 'Lanjutkan & Bayar',
                default => 'Simpan Perubahan',
            };
        @endphp
        <div class="sp-modal-backdrop" wire:click.self="closeReasonModal">
            <div class="sp-modal" role="dialog" aria-modal="true">
                <h3 style="margin:0 0 6px;font-size:18px;font-weight:800">
                    {{ $isVoidAction ? 'Batalkan order ini?' : 'Kurangi / hapus item?' }}
                </h3>
                @if ($isVoidAction)
                    <p style="margin:0 0 12px;font-size:13px;color:#64707d">
                        Pilih apakah makanan sudah dimasak atau belum agar stok &amp; kuota porsi tetap akurat.
                    </p>
                @else
                    <p style="margin:0 0 6px;font-size:13px;color:#64707d">
                        Perubahan ini mengurangi pesanan yang sudah tersimpan:
                    </p>
                    <ul style="margin:0 0 10px 18px;padding:0;font-size:13px">
                        @foreach ($modalReduced as $label)
                            <li>{{ $label }}</li>
                        @endforeach
                    </ul>
                    <p style="margin:0 0 12px;font-size:13px;color:#64707d">
                        Pilih apakah item tersebut sudah dimasak atau belum.
                    </p>
                @endif

                <div style="display:grid;gap:8px">
                    <button type="button"
                            class="sp-mode-card {{ $this->reductionMode === 'waste' ? 'waste' : '' }}"
                            wire:click="$set('reductionMode', 'waste')">
                        <span style="font-size:16px;line-height:1.1;color:{{ $this->reductionMode === 'waste' ? '#c26944' : '#64707d' }}">{{ $this->reductionMode === 'waste' ? '●' : '○' }}</span>
                        <span>
                            <strong style="display:block;font-size:13px">Sudah dimasak (waste)</strong>
                            <span class="sp-muted">Bahan dicatat sebagai waste dan kuota porsi tidak kembali.</span>
                        </span>
                    </button>
                    <button type="button"
                            class="sp-mode-card {{ $this->reductionMode === 'restock' ? 'restock' : '' }}"
                            wire:click="$set('reductionMode', 'restock')">
                        <span style="font-size:16px;line-height:1.1;color:{{ $this->reductionMode === 'restock' ? '#78907e' : '#64707d' }}">{{ $this->reductionMode === 'restock' ? '●' : '○' }}</span>
                        <span>
                            <strong style="display:block;font-size:13px">Belum dimasak (kembali ke stok)</strong>
                            <span class="sp-muted">Bahan &amp; kuota porsi dikembalikan ke stok.</span>
                        </span>
                    </button>
                </div>

                <div class="sp-chips">
                    @foreach ($this->quickReasons() as $preset)
                        <button type="button" class="sp-chip" wire:click="setQuickReason('{{ $preset }}')">{{ $preset }}</button>
                    @endforeach
                </div>

                <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">Alasan (wajib, min. 3 karakter)</label>
                <textarea class="sp-input" rows="2" maxlength="500"
                          placeholder="Contoh: Salah input, tamu batal..."
                          wire:model="reductionReason"></textarea>
                @if ($this->reasonError)
                    <div class="sp-modal-err">{{ $this->reasonError }}</div>
                @endif

                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px">
                    <button type="button" class="sp-btn clear" style="width:auto;padding:9px 16px" wire:click="closeReasonModal">Batal</button>
                    <button type="button" class="sp-btn pay" style="width:auto;padding:9px 16px" wire:click="confirmReasonModal" wire:loading.attr="disabled">{{ $modalSubmit }}</button>
                </div>
            </div>
        </div>
    @endif
</x-filament-panels::page>