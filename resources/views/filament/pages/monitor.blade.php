@php
    $roleLabel = \App\Filament\Resources\UserResource::ROLE_LABELS + ['super_admin' => 'Super Admin'];
    $statusColor = ['ok' => '#3f7a55', 'warn' => '#c28a1d', 'fail' => '#b94a48'];
    $statusText = ['ok' => 'Baik', 'warn' => 'Perhatian', 'fail' => 'Masalah'];
    $ago = fn ($ts) => $ts ? \Illuminate\Support\Carbon::createFromTimestamp(is_numeric($ts) ? $ts : strtotime((string) $ts))->diffForHumans() : '-';
@endphp

<x-filament-panels::page>
    <style>
        .mp-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
        .mp-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .mp-table th { text-align: left; color: #64707d; font-weight: 600; padding: 6px 8px; border-bottom: 1px solid #e6dfd3; }
        .mp-table td { padding: 8px; border-bottom: 1px solid #efeae3; vertical-align: top; }
        .mp-scroll { overflow-x: auto; }
        .mp-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; }
        .mp-card { border: 1px solid #e6dfd3; border-radius: 12px; padding: 12px 14px; margin-bottom: 10px; background: #fffdfa; color: #232d37; }
        .mp-muted { color: #64707d; font-size: 12px; }
    </style>

    <div class="mp-tabs">
        @foreach (['kesehatan' => 'Kesehatan & Perbaikan', 'pengguna' => 'Pengguna', 'backup' => 'Backup', 'audit' => 'Catatan Audit'] as $key => $label)
            <x-filament::button size="sm" :color="$tab === $key ? 'primary' : 'gray'" wire:click="$set('tab', '{{ $key }}')">{{ $label }}</x-filament::button>
        @endforeach
    </div>

    @if ($tab === 'kesehatan')
        @foreach ($this->checks() as $c)
            <div class="mp-card" wire:key="chk-{{ $c['key'] }}">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
                    <div>
                        <strong><span class="mp-dot" style="background:{{ $statusColor[$c['status']] }}"></span>{{ $c['label'] }}</strong>
                        <span class="mp-muted"> · {{ $statusText[$c['status']] }}</span>
                        <div class="mp-muted" style="margin-top:2px">{{ $c['detail'] }}</div>
                    </div>
                    @if ($c['repair'])
                        <x-filament::button size="xs" color="warning" wire:click="previewRepair('{{ $c['repair'] }}')">Perbaiki…</x-filament::button>
                    @endif
                </div>
                @if ($c['repair'] && isset($previews[$c['repair']]))
                    <div style="margin-top:8px;background:#fff0c9;border-radius:8px;padding:8px 10px;font-size:13px">
                        <strong>Pratinjau:</strong> {{ $previews[$c['repair']] }}
                        <div style="margin-top:6px"><x-filament::button size="xs" wire:click="runRepair('{{ $c['repair'] }}')" wire:confirm="Jalankan perbaikan ini?">Jalankan</x-filament::button></div>
                    </div>
                @endif
            </div>
        @endforeach

        <h3 style="font-weight:700;margin-top:8px">Perbaikan lain</h3>
        <div class="mp-card">
            @foreach ($this->repairActions() as $key => $label)
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:6px 0" wire:key="rep-{{ $key }}">
                    <div>
                        <strong>{{ $label }}</strong>
                        @if (isset($previews[$key]))<div class="mp-muted">Pratinjau: {{ $previews[$key] }}</div>@endif
                    </div>
                    <div style="display:flex;gap:6px">
                        <x-filament::button size="xs" color="gray" wire:click="previewRepair('{{ $key }}')">Pratinjau</x-filament::button>
                        @if (isset($previews[$key]))
                            <x-filament::button size="xs" wire:click="runRepair('{{ $key }}')" wire:confirm="Jalankan: {{ $label }}?">Jalankan</x-filament::button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    @if ($tab === 'pengguna')
        <div class="mp-scroll">
            <table class="mp-table">
                <thead><tr><th>Nama</th><th>Peran</th><th>Cabang</th><th>Status</th><th>Login terakhir</th><th>Terakhir aktif</th><th>Gagal 24 jam</th><th>Order terakhir</th></tr></thead>
                <tbody>
                @foreach ($this->users() as $u)
                    <tr wire:key="usr-{{ $u['email'] }}">
                        <td><strong>{{ $u['name'] }}</strong><div class="mp-muted">{{ $u['email'] }}</div></td>
                        <td>{{ $roleLabel[$u['role']] ?? $u['role'] }}</td>
                        <td>{{ $u['branch'] }}</td>
                        <td>
                            @if (! $u['active']) <span class="mp-muted">Nonaktif</span>
                            @elseif ($u['online']) <span class="mp-dot" style="background:#3f7a55"></span>Online
                            @else <span class="mp-dot" style="background:#c9c1b4"></span>Offline @endif
                        </td>
                        <td>{{ $ago($u['last_login']) }}</td>
                        <td>{{ $ago($u['last_seen']) }}</td>
                        <td style="{{ $u['failed_24h'] >= 3 ? 'color:#b94a48;font-weight:700' : '' }}">{{ $u['failed_24h'] ?: '-' }}</td>
                        <td>{{ $ago($u['last_order']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($tab === 'backup')
        <div class="mp-card">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px">
                <div>
                    <strong>Backup terenkripsi</strong>
                    <div class="mp-muted">Otomatis tiap malam pukul 02.00 (butuh cron schedule:run). Pemulihan lewat perintah <code>php artisan sapore:restore</code> di server.</div>
                </div>
                <x-filament::button wire:click="runBackup" wire:loading.attr="disabled" wire:target="runBackup">Buat backup sekarang</x-filament::button>
            </div>
            @if (! config('sapore.backup.passphrase'))
                <div style="margin-top:8px;color:#b94a48;font-size:13px">BACKUP_PASSPHRASE belum diatur di .env, jadi backup belum bisa berjalan.</div>
            @endif
        </div>

        <h3 style="font-weight:700">Riwayat</h3>
        <div class="mp-scroll">
            <table class="mp-table">
                <thead><tr><th>Waktu</th><th>Pemicu</th><th>Status</th><th>Ukuran</th><th>Google Drive</th><th>File</th></tr></thead>
                <tbody>
                @forelse ($this->backupRuns() as $r)
                    <tr wire:key="run-{{ $r->id }}">
                        <td>{{ $r->created_at->format('d M Y H:i') }}</td>
                        <td>{{ $r->trigger }}</td>
                        <td>{{ ['ok' => 'Berhasil', 'partial' => 'Hanya di server', 'failed' => 'Gagal', 'running' => 'Berjalan'][$r->status] ?? $r->status }}
                            @if ($r->error)<div class="mp-muted">{{ $r->error }}</div>@endif</td>
                        <td>{{ $r->size_bytes ? number_format($r->size_bytes / 1024, 0, ',', '.').' KB' : '-' }}</td>
                        <td>{{ $r->drive_file_id ? 'Terkirim' : '-' }}</td>
                        <td>
                            @if ($r->filename && is_file(\App\Services\BackupService::dir().'/'.$r->filename))
                                <a href="#" wire:click.prevent="download('{{ $r->filename }}')" style="color:#1a365d;text-decoration:underline">Unduh</a>
                            @else - @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="mp-muted">Belum ada backup.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endif

    @if ($tab === 'audit')
        <div class="mp-scroll">
            <table class="mp-table">
                <thead><tr><th>Waktu</th><th>Oleh</th><th>Tindakan</th><th>Rincian</th></tr></thead>
                <tbody>
                @forelse ($this->audit() as $a)
                    <tr wire:key="aud-{{ $a->id }}">
                        <td>{{ $a->created_at->format('d M Y H:i') }}</td>
                        <td>{{ $a->user?->name ?? '-' }}</td>
                        <td>{{ $a->action }}</td>
                        <td class="mp-muted">{{ $a->details ? json_encode($a->details, JSON_UNESCAPED_UNICODE) : '' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="mp-muted">Belum ada catatan.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endif
</x-filament-panels::page>
