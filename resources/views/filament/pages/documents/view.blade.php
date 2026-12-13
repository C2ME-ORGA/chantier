<x-filament-panels::page>
    <div class="space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <div class="text-sm text-gray-500 dark:text-gray-400">
                    Document #{{ $document->id }}
                </div>
                <h2 class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">
                    {{ $document->title }}
                </h2>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <x-filament::badge color="info">
                        {{ $document->type }}
                    </x-filament::badge>
                    <x-filament::badge :color="$statusColor">
                        {{ $statusLabel }}
                    </x-filament::badge>
                </div>
            </div>

            <x-filament::button
                tag="a"
                :href="\App\Filament\Pages\DocumentsPage::getUrl()"
                color="gray"
                outlined
                icon="heroicon-o-arrow-left"
            >
                Retour à la liste
            </x-filament::button>
        </div>

        <x-filament::section heading="Informations générales">
            <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Titre</dt>
                    <dd class="font-medium">{{ $document->title }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Client</dt>
                    <dd class="font-medium">Client #{{ $document->clientId }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Type</dt>
                    <dd class="font-medium">{{ $document->type }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Statut</dt>
                    <dd class="font-medium">{{ $statusLabel }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Nom original</dt>
                    <dd class="font-medium">{{ $document->originalName }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Type MIME</dt>
                    <dd class="font-medium">{{ $document->mimeType }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Nombre de versions</dt>
                    <dd class="font-medium">{{ $document->versionsCount }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Créé le</dt>
                    <dd class="font-medium">{{ $document->createdAt?->format('d/m/Y H:i') ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Modifié le</dt>
                    <dd class="font-medium">{{ $document->updatedAt?->format('d/m/Y H:i') ?? '—' }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Description</dt>
                    <dd class="whitespace-pre-line font-medium">{{ $document->description ?: '—' }}</dd>
                </div>
            </dl>
        </x-filament::section>

        <x-filament::section heading="Dernière version">
            @if ($document->latestVersion !== null)
                <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">Version</dt>
                        <dd class="font-medium">{{ $document->latestVersion->versionNumber }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">Nom original</dt>
                        <dd class="font-medium">{{ $document->latestVersion->originalName }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">Type MIME</dt>
                        <dd class="font-medium">{{ $document->latestVersion->mimeType }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">Taille</dt>
                        <dd class="font-medium">
                            {{ \Illuminate\Support\Number::fileSize($document->latestVersion->sizeBytes, precision: 1, maxPrecision: 1) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">Émis le</dt>
                        <dd class="font-medium">{{ $document->latestVersion->issuedAt?->format('d/m/Y H:i') ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">Créé le</dt>
                        <dd class="font-medium">{{ $document->latestVersion->createdAt?->format('d/m/Y H:i') ?? '—' }}</dd>
                    </div>
                </dl>

                @if ($latestVersionDownloadUrl !== null)
                    <div class="mt-4">
                        <x-filament::button
                            tag="a"
                            :href="$latestVersionDownloadUrl"
                            icon="heroicon-o-arrow-down-tray"
                        >
                            Télécharger la dernière version
                        </x-filament::button>
                    </div>
                @endif
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    Aucune version disponible.
                </p>
            @endif
        </x-filament::section>

        @if ($canViewVersions)
            <x-filament::section heading="Historique des versions">
                {{ $this->table }}
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
