<x-c2me.page-header
    reference="Référentiel clients"
    title="Clients"
    subtitle="Consultez et gérez les fiches clients de l’entreprise. Les clients actifs sont affichés par défaut ; utilisez les filtres pour retrouver une fiche archivée lorsque vous y êtes autorisé."
>
    <x-slot:actions>
        <x-filament::actions :actions="$this->getCachedHeaderActions()" />
    </x-slot:actions>
</x-c2me.page-header>
