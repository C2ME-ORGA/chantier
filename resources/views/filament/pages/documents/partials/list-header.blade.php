<x-c2me.page-header
    reference="Référentiel documentaire"
    title="Documents"
    subtitle="Consultez les documents rattachés aux clients, leur statut et leurs versions. Tous les statuts sont affichés par défaut, y compris les documents archivés."
>
    <x-slot:actions>
        <x-c2me.action-group align="end">
            <x-filament::actions :actions="$this->getCachedHeaderActions()" />
        </x-c2me.action-group>
    </x-slot:actions>
</x-c2me.page-header>
