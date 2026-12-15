<x-c2me.page-header
    reference="Référentiel clients · Doublons"
    title="Rapprochements à examiner"
    subtitle="Consultez les propositions de rapprochement détectées entre fiches clients. Une proposition reste une suggestion : aucune fiche n’est fusionnée depuis cette liste."
>
    <x-slot:actions>
        <x-c2me.action-group align="end">
            <x-filament::actions :actions="$this->getCachedHeaderActions()" />
        </x-c2me.action-group>
    </x-slot:actions>
</x-c2me.page-header>
