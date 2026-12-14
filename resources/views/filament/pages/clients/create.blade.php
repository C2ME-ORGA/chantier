<x-filament-panels::page>
    <div class="mx-auto max-w-5xl">
        <form wire:submit="create" class="space-y-6">
            {{ $this->form }}

            @if ($showAttachmentSuggestions && $attachmentSuggestions !== [])
                <x-c2me.info-card
                    title="Entreprises existantes correspondant à votre saisie"
                    description="Vérifiez qu’il ne s’agit pas déjà d’une fiche existante avant de créer un nouveau client."
                    icon="heroicon-o-magnifying-glass"
                >
                    <div class="space-y-4">
                        @foreach ($attachmentSuggestions as $suggestion)
                            <article
                                class="rounded-c2me-lg border border-c2me-border bg-c2me-surface-muted p-4"
                                aria-labelledby="attachment-suggestion-{{ $suggestion['client_id'] }}"
                            >
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h3 id="attachment-suggestion-{{ $suggestion['client_id'] }}" class="text-base font-semibold break-words text-c2me-text">
                                            {{ $suggestion['display_name'] }}
                                        </h3>
                                        <p class="text-sm text-c2me-text-muted">Référence {{ $suggestion['reference'] }}</p>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($suggestion['siren_match'])
                                            <x-c2me.status-badge label="SIREN identique" color="success" />
                                        @endif
                                        @if (isset($suggestion['score'], $suggestion['level']))
                                            <x-c2me.status-badge :label="'Score : '.$suggestion['score'].' / 100'" color="info" />
                                            <x-c2me.status-badge :label="$suggestion['level']" color="neutral" />
                                        @endif
                                    </div>
                                </div>

                                <x-c2me.info-grid
                                    class="mt-4"
                                    :columns="2"
                                    empty-value="—"
                                    :items="[
                                        ['label' => 'Raison sociale', 'value' => $suggestion['legal_name']],
                                        ['label' => 'Nom commercial', 'value' => $suggestion['trade_name']],
                                        ['label' => 'SIREN', 'value' => $suggestion['siren']],
                                        ['label' => 'SIRET', 'value' => $suggestion['siret']],
                                        ['label' => 'Adresse', 'value' => $suggestion['address']],
                                    ]"
                                />

                                <div class="mt-4">
                                    <p class="text-sm font-medium text-c2me-text">Motif du rapprochement</p>
                                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-c2me-text-muted">
                                        @foreach ($suggestion['reasons'] as $reason)
                                            <li>{{ $reason }}</li>
                                        @endforeach
                                    </ul>
                                </div>

                                <x-c2me.action-group class="mt-4">
                                    <x-filament::button
                                        tag="a"
                                        href="{{ $suggestion['url'] }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        size="sm"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-eye"
                                    >
                                        Consulter la fiche
                                    </x-filament::button>

                                    <x-filament::button
                                        type="button"
                                        wire:click="useExistingClient({{ $suggestion['client_id'] }})"
                                        wire:loading.attr="disabled"
                                        size="sm"
                                        icon="heroicon-o-check"
                                    >
                                        Utiliser cette fiche
                                    </x-filament::button>
                                </x-c2me.action-group>
                            </article>
                        @endforeach
                    </div>

                    <div class="mt-6 flex flex-wrap items-center gap-3 border-t border-c2me-border pt-6">
                        <x-filament::button
                            type="button"
                            wire:click="createDespiteSuggestions"
                            wire:loading.attr="disabled"
                            color="warning"
                            icon="heroicon-o-plus"
                        >
                            Poursuivre la création d’un nouveau client
                        </x-filament::button>

                        <x-filament::button
                            type="button"
                            wire:click="dismissAttachmentSuggestions"
                            wire:loading.attr="disabled"
                            color="gray"
                            outlined
                        >
                            Modifier la saisie
                        </x-filament::button>
                    </div>

                    <p class="mt-4 text-sm text-c2me-text-muted">
                        Aucun rattachement ni fusion n’est effectué automatiquement. « Utiliser cette fiche » ouvre la consultation du client existant sans modifier ses données.
                    </p>
                </x-c2me.info-card>
            @endif

            <x-c2me.action-group>
                @if (! $showAttachmentSuggestions)
                    <x-filament::button type="submit" wire:loading.attr="disabled">
                        Enregistrer le client
                    </x-filament::button>
                @endif

                @if (auth()->user()?->can('clients.clients.view'))
                    <x-filament::button
                        type="button"
                        wire:click="searchAttachmentSuggestions"
                        wire:loading.attr="disabled"
                        color="gray"
                        outlined
                        icon="heroicon-o-magnifying-glass"
                    >
                        Vérifier les entreprises existantes
                    </x-filament::button>
                @endif

                <x-filament::button
                    tag="a"
                    href="{{ \App\Filament\Pages\ClientsPage::getUrl() }}"
                    color="gray"
                    outlined
                >
                    Annuler
                </x-filament::button>
            </x-c2me.action-group>
        </form>
    </div>
</x-filament-panels::page>
