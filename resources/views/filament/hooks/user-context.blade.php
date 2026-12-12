@php
    $u = auth()->user();
    $role = $u?->role instanceof \BackedEnum ? $u->role->value : (string) ($u?->role ?? '');
    $labels = ['owner' => 'Owner', 'manager' => 'Manager', 'chef' => 'Chef', 'inventory' => 'Inventory', 'cashier' => 'Kasir'];
    $impersonating = \App\Support\Impersonation::isImpersonating();
    $ownerName = \App\Support\Impersonation::ownerName();
@endphp
@if ($u)
    @if ($impersonating)
        <div style="display:inline-flex;align-items:center;gap:8px;padding:4px 10px;border-radius:9999px;background:#fef3c7;border:1px solid #f59e0b;color:#78350f;font-size:.78rem;font-weight:600">
            <span>Owner ({{ $ownerName ?? 'Owner' }}) &rarr; {{ $labels[$role] ?? ucfirst($role) }}@if ($u->branch) &bull; {{ $u->branch->name }}@endif</span>
            <form method="POST" action="{{ route('impersonate.leave') }}" style="margin:0;display:inline">
                @csrf
                <button type="submit" style="padding:2px 8px;border-radius:9999px;border:none;background:#78350f;color:#ffffff;font-size:.72rem;font-weight:600;cursor:pointer">
                    Kembali ke Owner
                </button>
            </form>
        </div>
    @else
        <span class="sp-user-context">{{ $labels[$role] ?? ucfirst($role) }}@if ($u->branch) &bull; {{ $u->branch->name }}@endif</span>
    @endif
@endif