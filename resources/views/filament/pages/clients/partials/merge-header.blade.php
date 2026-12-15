<x-c2me.page-header
    reference="Référentiel clients · Fusion"
    title="Fusion de fiches clients"
    subtitle="La fiche cible est conservée. La fiche source est absorbée, archivée et reliée à la cible. Aucune écriture n’est effectuée avant la confirmation explicite."
>
    <x-slot:actions>
        <x-c2me.action-group>
            @if ($step !== 'select')
                <x-filament::button
                    type="button"
                    wire:click="restart"
                    color="gray"
                    outlined
                    icon="heroicon-o-arrow-path"
                >
                    Nouvelle sélection
                </x-filament::button>
            @endif

            <x-filament::button
                tag="a"
                :href="$clients_url"
                color="gray"
                outlined
                icon="heroicon-o-arrow-left"
            >
                Retour aux clients
            </x-filament::button>
        </x-c2me.action-group>
    </x-slot:actions>
</x-c2me.page-header>
