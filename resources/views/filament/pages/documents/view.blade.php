<x-filament-panels::page>
    <div class="c2me-document-detail space-y-6">
        <div class="grid gap-6 lg:grid-cols-3">
            <div class="space-y-6 lg:col-span-2">
                <x-c2me.info-card
                    title="Identification"
                    icon="heroicon-o-identification"
                >
                    <x-c2me.info-grid
                        :columns="2"
                        :items="[
                            [
                                'label' => 'Client',
                                'value' => $clientSummary !== null
                                    ? $clientSummary->displayName.' ('.$clientSummary->reference.')'
                                    : ($canViewClient ? 'Client indisponible' : 'Non consultable'),
                            ],
                            ['label' => 'Catégorie', 'value' => $categoryLabel],
                            ['label' => 'Statut', 'value' => $statusLabel],
                        ]"
                    />

                    <div class="mt-5 border-t border-c2me-border pt-4">
                        <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                            Description
                        </p>
                        <p class="mt-1 text-sm leading-6 break-words whitespace-pre-line text-c2me-text">
                            {{ filled($document->description) ? $document->description : 'Non renseignée' }}
                        </p>
                    </div>
                </x-c2me.info-card>

                @php
                    $fileItems = [
                        ['label' => 'Nom original', 'value' => $document->originalName],
                    ];

                    if (
                        $document->latestVersion !== null
                        && $document->latestVersion->originalName !== $document->originalName
                    ) {
                        $fileItems[] = [
                            'label' => 'Nom du fichier de la dernière version',
                            'value' => $document->latestVersion->originalName,
                        ];
                    }

                    $fileItems = array_merge($fileItems, [
                        ['label' => 'Type de fichier', 'value' => $fileTypeLabel],
                        ['label' => 'Taille', 'value' => $fileSizeLabel],
                        ['label' => 'Version courante', 'value' => $currentVersionLabel],
                        [
                            'label' => 'Date d’émission',
                            'value' => $document->latestVersion?->issuedAt?->format('d/m/Y H:i'),
                        ],
                        [
                            'label' => 'Date d’expiration',
                            'value' => $latestVersionExpiresAt?->format('d/m/Y'),
                        ],
                        [
                            'label' => 'État d’échéance',
                            'value' => $expirationLabel,
                        ],
                    ]);
                @endphp

                <x-c2me.info-card
                    title="Fichier"
                    icon="heroicon-o-document-text"
                >
                    <x-c2me.info-grid
                        :columns="2"
                        empty-value="Non renseignée"
                        :items="$fileItems"
                    />
                </x-c2me.info-card>
            </div>

            <div class="space-y-6">
                <x-c2me.info-card
                    title="Client associé"
                    icon="heroicon-o-building-office-2"
                >
                    @if ($clientSummary !== null)
                        <x-c2me.info-grid
                            :columns="1"
                            :items="[
                                ['label' => 'Référence', 'value' => $clientSummary->reference],
                                ['label' => 'Nom', 'value' => $clientSummary->displayName],
                                ['label' => 'Type de client', 'value' => $clientTypeLabel],
                            ]"
                        />

                        @if ($clientUrl !== null)
                            <div class="mt-5 border-t border-c2me-border pt-4">
                                <x-filament::button
                                    tag="a"
                                    :href="$clientUrl"
                                    color="gray"
                                    outlined
                                    size="sm"
                                    icon="heroicon-o-arrow-top-right-on-square"
                                >
                                    Voir la fiche client
                                </x-filament::button>
                            </div>
                        @endif
                    @elseif ($canViewClient)
                        <p class="text-sm leading-6 text-c2me-text-muted">
                            Les informations de ce client sont momentanément indisponibles.
                        </p>
                    @else
                        <p class="text-sm leading-6 text-c2me-text-muted">
                            Les informations du client associé ne sont pas consultables avec vos permissions actuelles.
                        </p>
                    @endif
                </x-c2me.info-card>

                <x-c2me.info-card
                    title="Traçabilité"
                    icon="heroicon-o-clock"
                >
                    <x-c2me.info-grid
                        :columns="1"
                        empty-value="Non renseigné"
                        :items="[
                            ['label' => 'Créé le', 'value' => $document->createdAt?->format('d/m/Y H:i')],
                            ['label' => 'Créateur', 'value' => $creatorName],
                            ['label' => 'Dernière modification', 'value' => $document->updatedAt?->format('d/m/Y H:i')],
                            ['label' => 'Auteur de la dernière modification', 'value' => 'Non disponible'],
                            ['label' => 'Auteur du dernier dépôt', 'value' => $lastDepositAuthorName],
                        ]"
                    />
                </x-c2me.info-card>
            </div>
        </div>

        @if ($canViewVersions)
            <div id="document-versions" class="c2me-document-versions scroll-mt-24">
                <x-c2me.info-card
                    title="Historique des versions"
                    description="Retrouvez les versions successives du document ; la version courante est la plus récente."
                    icon="heroicon-o-clock"
                >
                    <div class="-mx-5 -my-5 sm:-mx-6 sm:-my-6">
                        {{ $this->table }}
                    </div>
                </x-c2me.info-card>
            </div>
        @endif
    </div>
</x-filament-panels::page>
