<x-filament-panels::page>
    <form wire:submit="save" style="display:grid;gap:16px;max-width:52rem">
        {{ $this->form }}

        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <x-filament::button type="submit" icon="heroicon-o-check">Simpan Pengaturan</x-filament::button>
            <x-filament::button color="gray" tag="a" :href="\App\Filament\Resources\PrinterResource::getUrl()" icon="heroicon-o-printer">Kelola Printer</x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
