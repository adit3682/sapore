<x-filament-panels::page>
    <div style="display:flex;gap:8px;margin-bottom:4px">
        <x-filament::button size="sm" :color="$tab === 'orders' ? 'primary' : 'gray'" wire:click="$set('tab', 'orders')">Order</x-filament::button>
        <x-filament::button size="sm" :color="$tab === 'menus' ? 'primary' : 'gray'" wire:click="$set('tab', 'menus')">Menu</x-filament::button>
    </div>
    <p style="font-size:13px;color:#64707d;margin-bottom:8px">Yang ada di sini dibuang permanen otomatis setelah 30 hari.</p>

    {{ $this->table }}
</x-filament-panels::page>
