<x-c2me.page-header
    class="c2me-client-detail-header"
    :reference="$client->reference"
    :title="$displayName"
    :subtitle="$isArchived && $archivedAt
        ? 'Fiche archivée le '.$archivedAt->format('d/m/Y H:i').' — consultation en lecture seule.'
        : 'Consultation et gestion de la fiche client.'"
>
    <x-slot:badges>
        <x-c2me.status-badge :label="$typeLabel" :color="$typeColor" />
        <x-c2me.status-badge :label="$statusLabel" :color="$statusColor" />
    </x-slot:badges>

    <x-slot:actions>
        <x-c2me.action-group>
            @if ($canUpdateClient || $canRestoreClient)
                <x-slot:primary>
                    @if ($canUpdateClient)
                        <x-filament::button
                            tag="a"
                            :href="\App\Filament\Pages\EditClientPage::getUrl(['client' => $client->getKey()])"
                            icon="heroicon-o-pencil-square"
                        >
                            Modifier
                        </x-filament::button>
                    @elseif ($canRestoreClient)
                        <x-filament::button
                            type="button"
                            color="success"
                            icon="heroicon-o-arrow-uturn-left"
                            wire:click="mountAction('restoreClient')"
                        >
                            Restaurer
                        </x-filament::button>
                    @endif
                </x-slot:primary>
            @endif

            <x-slot:secondary>
                @if ($canMergeClient)
                    <x-filament::button
                        tag="a"
                        :href="\App\Filament\Pages\ClientMergePage::getUrl(['target' => $client->getKey()])"
                        color="gray"
                        outlined
                        icon="heroicon-o-arrows-right-left"
                    >
                        Fusionner cette fiche
                    </x-filament::button>
                @endif

                <x-filament::button
                    tag="a"
                    :href="\App\Filament\Pages\ClientsPage::getUrl()"
                    color="gray"
                    outlined
                    icon="heroicon-o-arrow-left"
                >
                    Retour à la liste
                </x-filament::button>
            </x-slot:secondary>

            @if ($canArchiveClient)
                <x-slot:danger>
                    <x-filament::button
                        type="button"
                        color="danger"
                        icon="heroicon-o-archive-box"
                        wire:click="mountAction('archiveClient')"
                    >
                        Archiver
                    </x-filament::button>
                </x-slot:danger>
            @endif
        </x-c2me.action-group>
    </x-slot:actions>
</x-c2me.page-header>
