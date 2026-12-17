<x-c2me.page-header :title="$document->title">
    <x-slot:badges>
        <x-c2me.status-badge :label="$categoryLabel" :color="$categoryBadgeColor" />
        <x-c2me.status-badge :label="$statusLabel" :color="$statusBadgeColor" />
        <x-c2me.status-badge :label="$expirationLabel" :color="$expirationBadgeColor" />
    </x-slot:badges>

    <x-slot:actions>
        <x-c2me.action-group align="end">
            <x-slot:primary>
                @if ($latestVersionDownloadUrl !== null)
                    <x-filament::button
                        tag="a"
                        :href="$latestVersionDownloadUrl"
                        icon="heroicon-o-arrow-down-tray"
                    >
                        Télécharger la dernière version
                    </x-filament::button>
                @endif

                <x-filament::actions :actions="$this->getCachedHeaderActions()" />
            </x-slot:primary>

            <x-slot:secondary>
                <x-filament::button
                    tag="a"
                    :href="\App\Filament\Pages\DocumentsPage::getUrl()"
                    color="gray"
                    outlined
                    icon="heroicon-o-arrow-left"
                >
                    Retour à la liste
                </x-filament::button>
            </x-slot:secondary>
        </x-c2me.action-group>
    </x-slot:actions>

    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
        <span class="font-medium text-c2me-text">Client associé :</span>

        @if ($clientSummary !== null && $clientUrl !== null)
            <a
                href="{{ $clientUrl }}"
                class="font-medium text-primary-700 underline decoration-primary-300 underline-offset-2 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200"
            >
                {{ $clientSummary->displayName }}
            </a>
            <span class="text-c2me-text-muted">({{ $clientSummary->reference }})</span>
        @elseif ($clientSummary !== null)
            <span class="font-medium text-c2me-text">
                {{ $clientSummary->displayName }} ({{ $clientSummary->reference }})
            </span>
        @elseif ($canViewClient)
            <span class="text-c2me-text-muted">Client indisponible</span>
        @else
            <span class="text-c2me-text-muted">Non consultable avec vos permissions</span>
        @endif
    </div>
</x-c2me.page-header>
