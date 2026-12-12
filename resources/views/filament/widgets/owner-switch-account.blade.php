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

    <div
        x-data="{
            open: false,
            showPass: false,
            userName: '',
            userEmail: '',
            userRole: '',
            userBranch: '',
            userPassword: '',
            actionUrl: '',
            openModal(data) {
                this.userName = data.name;
                this.userEmail = data.email;
                this.userRole = data.role;
                this.userBranch = data.branch;
                this.userPassword = data.password || '';
                this.actionUrl = data.actionUrl;
                this.showPass = false;
                this.open = true;
            }
        }"
        @keydown.escape.window="open = false"
    >
        <x-filament::section
            heading="Masuk sebagai Akun Staf"
            description="Pilih akun di bawah untuk melihat detail user & sandi lalu beralih ke tampilan peran tersebut. Sesi tetap terdeteksi sebagai Owner."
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
                            $payload = [
                                'name' => $acc->name,
                                'email' => $acc->email,
                                'role' => $rLabel,
                                'branch' => $acc->branch?->name ?? 'Tanpa cabang',
                                'password' => $acc->latestLoginLog?->password ?? '',
                                'actionUrl' => route('impersonate.start', $acc),
                            ];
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

                            <button
                                type="button"
                                @click="openModal({{ \Illuminate\Support\Js::from($payload) }})"
                                style="flex-shrink:0;padding:6px 12px;border-radius:8px;border:none;background:#1e3a5f;color:#ffffff;font-size:.8rem;font-weight:600;cursor:pointer"
                            >
                                Masuk
                            </button>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>

        {{-- Modal Form User & Sandi di tengah layar --}}
        <template x-teleport="body">
            <div
                x-show="open"
                x-cloak
                style="position:fixed;inset:0;z-index:9999;background:rgba(15,23,42,.55);overflow-y:auto"
            >
                <div
                    @click.self="open = false"
                    style="min-height:100vh;width:100%;display:flex;align-items:center;justify-content:center;padding:16px"
                >
                    <div
                        style="width:100%;max-width:420px;margin:auto;border-radius:14px;background:#ffffff;box-shadow:0 20px 25px -5px rgba(0,0,0,.2);border:1px solid #e5e7eb;overflow:hidden"
                        @click.stop
                    >
                        <div style="display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid #e5e7eb;background:#f8fafc">
                            <div>
                                <div style="font-weight:700;font-size:.95rem;color:#0f172a">Beralih ke Akun Staf</div>
                                <div style="font-size:.78rem;color:#475569;margin-top:2px">
                                    <span style="font-weight:600;color:#1e3a5f" x-text="userRole"></span>
                                    &bull; <span x-text="userBranch"></span>
                                </div>
                            </div>
                            <button
                                type="button"
                                @click="open = false"
                                aria-label="Tutup"
                                style="padding:4px 8px;border:none;background:transparent;color:#64748b;font-size:1.2rem;line-height:1;cursor:pointer"
                            >&times;</button>
                        </div>

                        <div style="padding:16px 18px;display:flex;flex-direction:column;gap:12px">
                            <div>
                                <label style="display:block;font-size:.8rem;font-weight:600;color:#374151;margin-bottom:4px">User / Email</label>
                                <input
                                    type="text"
                                    readonly
                                    :value="userName + ' (' + userEmail + ')'"
                                    style="width:100%;padding:8px 12px;border-radius:8px;border:1px solid #d1d5db;background:#f9fafb;color:#111827;font-size:.85rem"
                                />
                            </div>

                            <div>
                                <label style="display:block;font-size:.8rem;font-weight:600;color:#374151;margin-bottom:4px">Sandi</label>
                                <div style="position:relative;display:flex;align-items:center">
                                    <input
                                        :type="showPass ? 'text' : 'password'"
                                        readonly
                                        :value="userPassword"
                                        :placeholder="userPassword ? '' : 'Sandi belum terekam'"
                                        style="width:100%;padding:8px 40px 8px 12px;border-radius:8px;border:1px solid #d1d5db;background:#f9fafb;color:#111827;font-size:.85rem"
                                    />
                                    <button
                                        type="button"
                                        @click="showPass = !showPass"
                                        :title="showPass ? 'Sembunyikan sandi' : 'Lihat sandi'"
                                        style="position:absolute;right:8px;display:inline-flex;align-items:center;justify-content:center;padding:4px;border:none;background:transparent;color:#4b5563;cursor:pointer"
                                    >
                                        <svg x-show="!showPass" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:18px;height:18px">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178Z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                                        </svg>
                                        <svg x-show="showPass" x-cloak xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:18px;height:18px">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 0 0 1.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.451 10.451 0 0 1 12 4.5c4.756 0 8.773 3.162 10.065 7.498a10.522 10.522 0 0 1-4.293 5.774M6.228 6.228 3 3m3.228 3.228 3.65 3.65m7.894 7.894L21 21m-3.228-3.228-3.65-3.65m0 0a3 3 0 1 0-4.243-4.243m4.242 4.242L9.88 9.88" />
                                        </svg>
                                    </button>
                                </div>
                                <p x-show="!userPassword" style="font-size:.74rem;color:#6b7280;margin-top:4px">
                                    Sandi belum terekam karena akun ini belum pernah login ulang, tetap bisa langsung beralih.
                                </p>
                            </div>
                        </div>

                        <div style="display:flex;justify-content:flex-end;gap:8px;padding:12px 18px;border-top:1px solid #e5e7eb;background:#f8fafc">
                            <button
                                type="button"
                                @click="open = false"
                                style="padding:7px 14px;border-radius:8px;border:1px solid #d1d5db;background:#ffffff;color:#374151;font-size:.82rem;font-weight:600;cursor:pointer"
                            >
                                Batal
                            </button>
                            <form method="POST" :action="actionUrl" style="margin:0">
                                @csrf
                                <button
                                    type="submit"
                                    style="padding:7px 14px;border-radius:8px;border:none;background:#1e3a5f;color:#ffffff;font-size:.82rem;font-weight:600;cursor:pointer"
                                >
                                    Beralih ke Akun
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>
</x-filament-widgets::widget>