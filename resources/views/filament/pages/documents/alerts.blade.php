<x-filament-panels::page>
    <div id="document-alert-settings" class="mx-auto max-w-5xl">
        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}

            <x-c2me.action-group>
                <x-filament::button type="submit" wire:loading.attr="disabled">
                    Enregistrer les paramètres
                </x-filament::button>
            </x-c2me.action-group>
        </form>
    </div>
</x-filament-panels::page>
