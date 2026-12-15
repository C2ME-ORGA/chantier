<x-c2me.page-header
    reference="Référentiel clients · Administration"
    title="Champs personnalisés des clients"
    subtitle="Gérez les définitions des champs personnalisés disponibles sur les fiches clients. Le code technique est généré automatiquement et ne peut plus être modifié."
>
    <x-slot:actions>
        <x-c2me.action-group align="end">
            <x-filament::actions :actions="$this->getCachedHeaderActions()" />
        </x-c2me.action-group>
    </x-slot:actions>
</x-c2me.page-header>
