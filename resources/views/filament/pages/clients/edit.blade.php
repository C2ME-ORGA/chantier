<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}

        <div class="flex flex-wrap items-center gap-3">
            <x-filament::button type="submit">
                Enregistrer les modifications
            </x-filament::button>

            <x-filament::button
                tag="a"
                href="{{ \App\Filament\Pages\ViewClientPage::getUrl(['client' => $record->getKey()]) }}"
                color="gray"
                outlined
            >
                Annuler
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
