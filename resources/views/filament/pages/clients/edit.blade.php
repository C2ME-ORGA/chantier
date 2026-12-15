<x-filament-panels::page>
    <div class="mx-auto max-w-5xl">
        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}

            <x-c2me.action-group>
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
            </x-c2me.action-group>
        </form>
    </div>
</x-filament-panels::page>
