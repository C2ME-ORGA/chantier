<x-filament-panels::page>
    <form wire:submit="create" class="space-y-6">
        {{ $this->form }}

        @if ($showAttachmentSuggestions && $attachmentSuggestions !== [])
            <x-filament::section
                heading="Entreprises existantes correspondant à votre saisie"
                description="Vérifiez qu’il ne s’agit pas déjà d’une fiche existante avant de créer un nouveau client."
            >
                <div class="space-y-4">
                    @foreach ($attachmentSuggestions as $suggestion)
                        <article
                            class="rounded-xl border border-gray-200 p-4 dark:border-white/10"
                            aria-labelledby="attachment-suggestion-{{ $suggestion['client_id'] }}"
                        >
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <h3 id="attachment-suggestion-{{ $suggestion['client_id'] }}" class="text-base font-semibold text-gray-950 dark:text-white">
                                        {{ $suggestion['display_name'] }}
                                    </h3>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Référence {{ $suggestion['reference'] }}</p>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($suggestion['siren_match'])
                                        <x-filament::badge color="success">SIREN identique</x-filament::badge>
                                    @endif
                                    @if (isset($suggestion['score'], $suggestion['level']))
                                        <x-filament::badge color="info">Score : {{ $suggestion['score'] }} / 100</x-filament::badge>
                                        <x-filament::badge color="gray">{{ $suggestion['level'] }}</x-filament::badge>
                                    @endif
                                </div>
                            </div>

                            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Raison sociale</dt>
                                    <dd class="font-medium">{{ $suggestion['legal_name'] ?: '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Nom commercial</dt>
                                    <dd class="font-medium">{{ $suggestion['trade_name'] ?: '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">SIREN</dt>
                                    <dd class="font-medium">{{ $suggestion['siren'] ?: '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">SIRET</dt>
                                    <dd class="font-medium">{{ $suggestion['siret'] ?: '—' }}</dd>
                                </div>
                                <div class="sm:col-span-2">
                                    <dt class="text-gray-500 dark:text-gray-400">Adresse</dt>
                                    <dd class="font-medium">{{ $suggestion['address'] ?: '—' }}</dd>
                                </div>
                            </dl>

                            <div class="mt-4">
                                <p class="text-sm font-medium">Motif du rapprochement</p>
                                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                                    @foreach ($suggestion['reasons'] as $reason)
                                        <li>{{ $reason }}</li>
                                    @endforeach
                                </ul>
                            </div>

                            <div class="mt-4 flex flex-wrap items-center gap-3">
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
                            </div>
                        </article>
                    @endforeach
                </div>

                <div class="mt-6 flex flex-wrap items-center gap-3 border-t border-gray-200 pt-6 dark:border-white/10">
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

                <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
                    Aucun rattachement ni fusion n’est effectué automatiquement. « Utiliser cette fiche » ouvre la consultation du client existant sans modifier ses données.
                </p>
            </x-filament::section>
        @endif

        <div class="flex flex-wrap items-center gap-3">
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
        </div>
    </form>
</x-filament-panels::page>
