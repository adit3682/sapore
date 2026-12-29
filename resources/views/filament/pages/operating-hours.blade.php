<x-filament-panels::page>
    <form wire:submit="save" style="display:grid;gap:16px;max-width:48rem">
        {{ $this->form }}

        <div>
            <x-filament::button type="submit" icon="heroicon-o-check">Simpan jam operasional</x-filament::button>
        </div>
    </form>

    @if ($this->history())
        <x-filament::section heading="Riwayat perubahan terakhir" style="max-width:48rem">
            <div style="display:grid;gap:8px;font-size:13px">
                @foreach ($this->history() as $log)
                    <div style="padding-bottom:6px;border-bottom:1px solid #eee">
                        <b>{{ $log['at'] }}</b> &middot; {{ $log['by'] }}
                        <div style="opacity:.85">{{ $log['changes'] }}</div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
