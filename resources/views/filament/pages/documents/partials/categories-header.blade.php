<x-c2me.page-header
    reference="Gestion documentaire · Administration"
    title="Catégories documentaires"
    subtitle="Gérez le référentiel des catégories utilisées pour classer les documents. Le code technique est généré automatiquement et ne peut plus être modifié. Une catégorie utilisée ne peut pas être supprimée : désactivez-la pour préserver l’historique."
>
    <x-slot:actions>
        <x-c2me.action-group align="end">
            <x-filament::actions :actions="$this->getCachedHeaderActions()" />
        </x-c2me.action-group>
    </x-slot:actions>
</x-c2me.page-header>
