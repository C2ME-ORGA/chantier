@php
    $stepLabels = [
        'select' => 'Sélection',
        'preview' => 'Prévisualisation',
        'confirm' => 'Confirmation',
        'result' => 'Résultat',
    ];
    $currentStep = $stepLabels[$step] ?? 'Sélection';
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-sm text-gray-500 dark:text-gray-400">Étape : {{ $currentStep }}</p>
                <h2 class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">Fusion de fiches clients</h2>
                <p class="mt-1 max-w-3xl text-sm text-gray-500 dark:text-gray-400">
                    La fiche cible est conservée. La fiche source est absorbée, archivée et reliée à la cible.
                    Aucune écriture n’est effectuée avant la confirmation explicite.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if ($step !== 'select')
                    <x-filament::button wire:click="restart" color="gray" outlined icon="heroicon-o-arrow-path">
                        Nouvelle sélection
                    </x-filament::button>
                @endif

                <x-filament::button tag="a" href="{{ $clients_url }}" color="gray" outlined icon="heroicon-o-arrow-left">
                    Retour aux clients
                </x-filament::button>
            </div>
        </div>

        @if ($step === 'select')
            <form wire:submit="preview" class="space-y-6">
                <x-filament::section
                    heading="Sélection des fiches"
                    description="Les fiches archivées et déjà fusionnées sont exclues de la recherche."
                >
                    {{ $this->selectionForm }}
                </x-filament::section>

                <div class="flex justify-end">
                    <x-filament::button type="submit" icon="heroicon-o-eye">
                        Prévisualiser la fusion
                    </x-filament::button>
                </div>
            </form>
        @endif

        @if ($step === 'preview' || $step === 'confirm')
            <div class="grid gap-4 lg:grid-cols-2">
                @foreach (['target' => $target, 'source' => $source] as $role => $card)
                    @if ($card)
                        <x-filament::section>
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        {{ $role === 'target' ? 'Fiche cible (conservée)' : 'Fiche source (absorbée)' }}
                                    </p>
                                    <h3 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">
                                        {{ $card['display_name'] }}
                                    </h3>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Référence {{ $card['reference'] }}</p>
                                </div>
                                <x-filament::badge color="info">{{ $card['type_label'] }}</x-filament::badge>
                            </div>

                            <dl class="mt-4 grid gap-2 text-sm sm:grid-cols-2">
                                @foreach ($card['details'] as $detail)
                                    <div>
                                        <dt class="text-gray-500 dark:text-gray-400">{{ $detail['label'] }}</dt>
                                        <dd class="font-medium text-gray-900 dark:text-white">{{ $detail['value'] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </x-filament::section>
                    @endif
                @endforeach
            </div>

            @if ($fingerprint_changed)
                <x-filament::section>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm font-medium text-warning-600 dark:text-warning-400">
                            Les fiches ont changé depuis la prévisualisation. Actualisez l’analyse avant de poursuivre.
                        </p>
                        <x-filament::button wire:click="refreshPreview" color="warning" icon="heroicon-o-arrow-path">
                            Actualiser l’analyse
                        </x-filament::button>
                    </div>
                </x-filament::section>
            @endif

            @if ($stale_decision_keys !== [])
                <x-filament::section>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm font-medium text-warning-600 dark:text-warning-400">
                            Des arbitrages sont devenus obsolètes et ne seront pas appliqués :
                            {{ implode(', ', $stale_decision_keys) }}. Actualisez l’analyse et refaites votre arbitrage.
                        </p>
                        <x-filament::button wire:click="refreshPreview" color="warning" icon="heroicon-o-arrow-path">
                            Actualiser l’analyse
                        </x-filament::button>
                    </div>
                </x-filament::section>
            @endif

            <x-filament::section heading="Informations générales">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pr-4">Champ</th>
                                <th class="py-2 pr-4">Cible</th>
                                <th class="py-2 pr-4">Source</th>
                                <th class="py-2 pr-4">État</th>
                                <th class="py-2">Arbitrage</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($fields as $field)
                                <tr wire:key="merge-field-{{ $field['key'] }}">
                                    <td class="py-3 pr-4 font-medium text-gray-900 dark:text-white">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span>{{ $field['label'] }}</span>
                                            @if ($field['type_label'])
                                                <x-filament::badge color="gray">{{ $field['type_label'] }}</x-filament::badge>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="py-3 pr-4">{{ $field['target_value'] ?? '—' }}</td>
                                    <td class="py-3 pr-4">{{ $field['source_value'] ?? '—' }}</td>
                                    <td class="py-3 pr-4">
                                        <div class="flex flex-wrap gap-1">
                                            <x-filament::badge :color="$field['state_color']">{{ $field['state_label'] }}</x-filament::badge>
                                            @if (! $field['decision_allowed'])
                                                <x-filament::badge color="gray">Non transférable</x-filament::badge>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="py-3">
                                        @if ($field['requires_decision'])
                                            <div class="flex flex-wrap gap-1">
                                                <x-filament::button
                                                    size="xs"
                                                    wire:click="chooseField('{{ $field['key'] }}', 'target')"
                                                    :color="$field['choice'] === 'target' ? 'primary' : 'gray'"
                                                    :outlined="$field['choice'] !== 'target'"
                                                    :disabled="! $field['can_choose_target']"
                                                >
                                                    Conserver la cible
                                                </x-filament::button>
                                                <x-filament::button
                                                    size="xs"
                                                    wire:click="chooseField('{{ $field['key'] }}', 'source')"
                                                    :color="$field['choice'] === 'source' ? 'primary' : 'gray'"
                                                    :outlined="$field['choice'] !== 'source'"
                                                    :disabled="! $field['can_choose_source']"
                                                >
                                                    Reprendre la source
                                                </x-filament::button>
                                            </div>
                                        @elseif ($field['automatic_transfer'])
                                            <x-filament::badge color="info">Transfert automatique</x-filament::badge>
                                        @elseif ($field['choice'])
                                            <x-filament::badge color="success">Décision enregistrée</x-filament::badge>
                                        @else
                                            <span class="text-xs text-gray-500 dark:text-gray-400">Aucun arbitrage requis</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>

            @if ($conflicts !== [])
                <x-filament::section heading="Conflits et arbitrages">
                    <div class="space-y-3">
                        @foreach ($conflicts as $conflict)
                            <div wire:key="{{ $conflict['key'] }}" class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-filament::badge :color="$conflict['state_color']">
                                        {{ $conflict['state_label'] }}
                                    </x-filament::badge>
                                    <span class="text-sm font-semibold text-gray-900 dark:text-white">{{ $conflict['label'] }}</span>
                                </div>
                                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ $conflict['message'] }}</p>

                                @if ($conflict['help'])
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $conflict['help'] }}</p>
                                @endif

                                @if ($conflict['requires_decision'] && $conflict['arbitrable'])
                                    <div class="mt-3 flex flex-wrap gap-2">
                                        @foreach ($conflict['options'] as $option)
                                            @php($selected = $conflict['selected_id'] === $option['id'])
                                            <x-filament::button
                                                size="xs"
                                                wire:click="chooseConflict('{{ $conflict['key'] }}', {{ $option['id'] }})"
                                                :color="$selected ? 'primary' : 'gray'"
                                                :outlined="! $selected"
                                            >
                                                Démarquer : {{ $option['label'] }}@if ($option['side']) ({{ $option['side'] }})@endif
                                            </x-filament::button>
                                        @endforeach
                                    </div>
                                @elseif ($conflict['unavailable_reason'])
                                    <p class="mt-3 text-sm text-danger-600 dark:text-danger-400">
                                        {{ $conflict['unavailable_reason'] }}
                                    </p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </x-filament::section>
            @endif

            @if ($limitations !== [])
                <x-filament::section heading="Limitations non bloquantes">
                    <ul class="list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                        @foreach ($limitations as $limitation)
                            <li wire:key="merge-limitation-{{ $limitation['code'] }}-{{ $loop->index }}">
                                <span class="font-medium">{{ $limitation['label'] }}</span> — {{ $limitation['message'] }}
                            </li>
                        @endforeach
                    </ul>
                </x-filament::section>
            @endif

            <div class="grid gap-4 lg:grid-cols-2">
                <x-filament::section heading="Établissements">
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach (['target' => 'Cible', 'source' => 'Source'] as $key => $label)
                            <div>
                                <p class="text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">{{ $label }}</p>
                                @forelse ($establishments[$key] as $establishment)
                                    <div class="mt-2 rounded-lg border border-gray-200 p-2 text-sm dark:border-white/10">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-medium">{{ $establishment['name'] }}</span>
                                            @if ($establishment['head_office'])
                                                <x-filament::badge color="success">Siège</x-filament::badge>
                                            @endif
                                            @if ($establishment['archived'])
                                                <x-filament::badge color="warning">Archivé</x-filament::badge>
                                            @endif
                                        </div>
                                        <div class="text-gray-500 dark:text-gray-400">SIRET {{ $establishment['siret'] }}</div>
                                        <div class="text-gray-500 dark:text-gray-400">{{ $establishment['address'] }}</div>
                                    </div>
                                @empty
                                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucun établissement.</p>
                                @endforelse
                            </div>
                        @endforeach
                    </div>
                </x-filament::section>

                <x-filament::section heading="Contacts et moyens de communication">
                    @if (! $can_view_contacts)
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            Les informations des contacts ne sont pas accessibles avec vos permissions actuelles.
                        </p>
                    @else
                        <div class="grid gap-4 sm:grid-cols-2">
                            @foreach (['target' => 'Cible', 'source' => 'Source'] as $key => $label)
                                <div>
                                    <p class="text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">{{ $label }}</p>
                                    @forelse ($contacts[$key] as $contact)
                                        <div class="mt-2 rounded-lg border border-gray-200 p-2 text-sm dark:border-white/10">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-medium">{{ $contact['name'] }}</span>
                                                @if ($contact['primary'])
                                                    <x-filament::badge color="success">Principal</x-filament::badge>
                                                @endif
                                                @if ($contact['archived'])
                                                    <x-filament::badge color="warning">Archivé</x-filament::badge>
                                                @endif
                                            </div>
                                            <div class="text-gray-500 dark:text-gray-400">
                                                {{ $contact['job_title'] ?: 'Fonction non renseignée' }} — {{ $contact['owner'] }}
                                            </div>
                                            @foreach ($contact['functions'] as $function)
                                                <div class="text-gray-500 dark:text-gray-400">
                                                    Fonction : {{ $function['name'] }}@if ($function['primary']) (privilégiée)@endif
                                                </div>
                                            @endforeach
                                            @foreach ($contact['methods'] as $method)
                                                <div class="text-gray-500 dark:text-gray-400">
                                                    {{ $method['channel'] }}@if ($method['type']) ({{ $method['type'] }})@endif : {{ $method['value'] }}
                                                </div>
                                            @endforeach
                                        </div>
                                    @empty
                                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucun contact.</p>
                                    @endforelse
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-filament::section>
            </div>

            <x-filament::section heading="Adresses">
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['target' => 'Cible', 'source' => 'Source'] as $key => $label)
                        <div>
                            <p class="text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">{{ $label }}</p>
                            @forelse ($addresses[$key] as $address)
                                <div class="mt-2 rounded-lg border border-gray-200 p-2 text-sm dark:border-white/10">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-medium">{{ $address['label'] }}</span>
                                        @if ($address['archived'])
                                            <x-filament::badge color="warning">Archivée</x-filament::badge>
                                        @endif
                                    </div>
                                    <div class="text-gray-500 dark:text-gray-400">{{ $address['address'] }}</div>
                                    <div class="text-gray-500 dark:text-gray-400">Types : {{ $address['types'] }} — {{ $address['owner'] }}</div>
                                </div>
                            @empty
                                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucune adresse.</p>
                            @endforelse
                        </div>
                    @endforeach
                </div>
            </x-filament::section>

            <x-filament::section heading="Notes">
                @if (! $can_view_contacts)
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        Les notes ne sont pas accessibles avec vos permissions actuelles.
                    </p>
                @else
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach (['target' => 'Cible', 'source' => 'Source'] as $key => $label)
                            <div>
                                <p class="text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">{{ $label }}</p>
                                @forelse ($notes[$key] as $note)
                                    <div class="mt-2 rounded-lg border border-gray-200 p-2 text-sm dark:border-white/10">
                                        <div class="flex flex-wrap justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                                            <span>{{ $note['author'] }}</span>
                                            <span>{{ $note['noted_at'] }}</span>
                                        </div>
                                        <p class="mt-1 whitespace-pre-line">{{ $note['content'] }}</p>
                                    </div>
                                @empty
                                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucune note.</p>
                                @endforelse
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-filament::section>

            <x-filament::section heading="Historique et conséquences de la fusion">
                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Établissements transférés</dt>
                        <dd class="font-medium">{{ $consequences['establishments'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Contacts transférés</dt>
                        <dd class="font-medium">{{ $consequences['contacts'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Adresses transférées</dt>
                        <dd class="font-medium">{{ $consequences['addresses'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Notes transférées</dt>
                        <dd class="font-medium">{{ $consequences['notes'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Champs personnalisés traités</dt>
                        <dd class="font-medium">{{ $consequences['custom_fields'] }}</dd>
                    </div>
                </dl>

                <ul class="mt-4 list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                    <li>La fiche cible {{ $consequences['target_reference'] }} est conservée et reçoit les éléments de la source.</li>
                    <li>La fiche source {{ $consequences['source_reference'] }} sera archivée et marquée comme fusionnée.</li>
                    <li>
                        Les éléments archivés des deux fiches suivent la fusion même s’ils ne sont pas affichés
                        @if (! $consequences['includes_archived'])
                            (autorisation de consultation des archives requise pour les lister)
                        @endif
                        .
                    </li>
                    @if ($consequences['includes_archived'] && is_array($consequences['archived']))
                        <li>
                            Éléments archivés transférés :
                            {{ $consequences['archived']['establishments'] }} établissement(s),
                            {{ $consequences['archived']['contacts'] }} contact(s),
                            {{ $consequences['archived']['addresses'] }} adresse(s).
                        </li>
                    @endif
                    @if ($consequences['merged_clients'] !== [])
                        <li>
                            Fiches déjà fusionnées dans la source : {{ implode(', ', $consequences['merged_clients']) }}.
                            Elles resteront rattachées à la fiche source, désormais archivée.
                        </li>
                    @endif
                </ul>

                <h4 class="mt-6 text-sm font-semibold text-gray-900 dark:text-white">Fusions déjà enregistrées</h4>
                @forelse ($history as $entry)
                    <div class="mt-2 rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::badge color="gray">{{ $entry['subject'] }}</x-filament::badge>
                            <span class="font-medium">{{ $entry['action'] }}</span>
                            <span class="text-gray-500 dark:text-gray-400">{{ $entry['date'] }}</span>
                            <span class="text-gray-500 dark:text-gray-400">par {{ $entry['actor'] }}</span>
                        </div>
                        <div class="mt-1 text-gray-500 dark:text-gray-400">
                            Cible {{ $entry['target_reference'] ?: '—' }} / Source {{ $entry['source_reference'] ?: '—' }}
                            @if ($entry['transferred'] !== [])
                                — {{ implode(', ', $entry['transferred']) }}
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucune fusion antérieure enregistrée.</p>
                @endforelse
            </x-filament::section>

            @if ($step === 'preview')
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="space-y-1 text-sm">
                        @if (! $is_executable)
                            @if ($blocking_conflicts !== [])
                                <div class="text-danger-600 dark:text-danger-400">
                                    Fusion impossible : {{ count($blocking_conflicts) }} conflit(s) bloquant(s) non arbitrable(s).
                                    <ul class="mt-1 list-disc pl-5 text-xs">
                                        @foreach ($blocking_conflicts as $blockingConflict)
                                            <li>{{ $blockingConflict['message'] }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @elseif ($locked_arbitrations > 0)
                                <span class="text-danger-600 dark:text-danger-400">
                                    Fusion impossible : {{ $locked_arbitrations }} arbitrage(s) de contact nécessite(nt) une autorisation dédiée.
                                </span>
                            @elseif ($pending_decision_keys !== [])
                                <span class="text-danger-600 dark:text-danger-400">
                                    Arbitrages manquants : {{ count($pending_decision_keys) }}.
                                </span>
                            @else
                                <span class="text-danger-600 dark:text-danger-400">
                                    La fusion n’est pas possible dans l’état actuel de la prévisualisation.
                                </span>
                            @endif
                        @else
                            <span class="text-success-600 dark:text-success-400">Tous les arbitrages requis sont renseignés.</span>
                        @endif
                    </div>

                    <x-filament::button wire:click="openConfirmation" icon="heroicon-o-check" :disabled="! $can_confirm">
                        Poursuivre vers la confirmation
                    </x-filament::button>
                </div>
            @endif

            @if ($step === 'confirm')
                <x-filament::section heading="Récapitulatif de confirmation">
                    <dl class="grid gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">Fiche cible</dt>
                            <dd class="font-medium">{{ $target['display_name'] }} ({{ $target['reference'] }})</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">Fiche source</dt>
                            <dd class="font-medium">{{ $source['display_name'] }} ({{ $source['reference'] }})</dd>
                        </div>
                    </dl>

                    <h4 class="mt-4 text-sm font-semibold text-gray-900 dark:text-white">Décisions prises</h4>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                        @forelse ($decision_summary as $decision)
                            <li>
                                <span class="font-medium">{{ $decision['label'] }}</span> : {{ $decision['value'] }}
                            </li>
                        @empty
                            <li>Aucune décision d’arbitrage n’est nécessaire.</li>
                        @endforelse
                    </ul>

                    <h4 class="mt-4 text-sm font-semibold text-gray-900 dark:text-white">Limitations restantes</h4>
                    @if ($limitations === [])
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucune limitation non bloquante.</p>
                    @else
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                            @foreach ($limitations as $limitation)
                                <li>{{ $limitation['message'] }}</li>
                            @endforeach
                        </ul>
                    @endif

                    <h4 class="mt-4 text-sm font-semibold text-gray-900 dark:text-white">Conséquences sur la fiche source</h4>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        La fiche {{ $source['reference'] }} sera archivée, marquée comme fusionnée vers
                        {{ $target['reference'] }} et ne pourra plus être fusionnée à nouveau.
                    </p>

                    <label class="mt-6 flex items-start gap-3 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <input
                            type="checkbox"
                            wire:model.live="confirmationChecked"
                            class="mt-1 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                        >
                        <span class="text-sm text-gray-700 dark:text-gray-200">
                            Je confirme avoir vérifié les fiches, les arbitrages et les conséquences de cette fusion irréversible.
                        </span>
                    </label>

                    <div class="mt-4 flex flex-wrap justify-end gap-2">
                        <x-filament::button wire:click="backToPreview" color="gray" outlined>
                            Retour à la prévisualisation
                        </x-filament::button>
                        <x-filament::button wire:click="merge" color="danger" icon="heroicon-o-check" :disabled="! $confirmation_checked">
                            Confirmer la fusion
                        </x-filament::button>
                    </div>
                </x-filament::section>
            @endif
        @endif

        @if ($step === 'result' && $result)
            <x-filament::section heading="Fusion réalisée">
                <div class="space-y-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::badge color="success">Fiche cible conservée</x-filament::badge>
                        <span class="text-base font-semibold text-gray-950 dark:text-white">
                            {{ $result['target_reference'] }}
                        </span>
                        @if ($result['target_name'])
                            <span class="text-gray-500 dark:text-gray-400">— {{ $result['target_name'] }}</span>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        @if ($result['source_merged'])
                            <x-filament::badge color="gray">Fiche source fusionnée</x-filament::badge>
                        @else
                            <x-filament::badge color="warning">État de la source non confirmé</x-filament::badge>
                        @endif
                        <span class="text-sm font-medium">{{ $result['source_reference'] }}</span>
                        @if ($result['source_merged'])
                            <span class="text-sm text-gray-500 dark:text-gray-400">est désormais archivée et reliée à la cible.</span>
                        @endif
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <x-filament::button tag="a" href="{{ $result['target_url'] }}" icon="heroicon-o-eye">
                            Consulter la fiche cible
                        </x-filament::button>

                        @if ($result['source_url'])
                            <x-filament::button tag="a" href="{{ $result['source_url'] }}" color="gray" outlined icon="heroicon-o-archive-box">
                                Consulter la fiche source
                            </x-filament::button>
                        @endif

                        <x-filament::button wire:click="restart" color="gray" outlined icon="heroicon-o-plus">
                            Fusionner d’autres fiches
                        </x-filament::button>
                    </div>

                    <dl class="grid gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">Date de la fusion</dt>
                            <dd class="font-medium">{{ $result['merged_at'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">Décisions appliquées</dt>
                            <dd class="font-medium">
                                {{ $result['applied_decisions'] === [] ? 'Aucune' : implode(', ', $result['applied_decisions']) }}
                            </dd>
                        </div>
                    </dl>

                    <div>
                        <h4 class="text-sm font-semibold text-gray-900 dark:text-white">Données transférées</h4>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                            {{ $result['transferred']['establishments'] ?? 0 }} établissement(s),
                            {{ $result['transferred']['contacts'] ?? 0 }} contact(s),
                            {{ $result['transferred']['addresses'] ?? 0 }} adresse(s),
                            {{ $result['transferred']['notes'] ?? 0 }} note(s),
                            {{ $result['transferred']['custom_fields'] ?? 0 }} champ(s) personnalisé(s) traité(s).
                        </p>
                    </div>

                    <div>
                        <h4 class="text-sm font-semibold text-gray-900 dark:text-white">Traçabilité</h4>
                        @forelse ($result['traceability'] as $entry)
                            <div class="mt-2 rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium">{{ $entry['action'] }}</span>
                                    <span class="text-gray-500 dark:text-gray-400">{{ $entry['date'] }}</span>
                                    <span class="text-gray-500 dark:text-gray-400">par {{ $entry['actor'] }}</span>
                                </div>
                                @if ($entry['transferred'] !== [])
                                    <div class="mt-1 text-gray-500 dark:text-gray-400">
                                        {{ implode(', ', $entry['transferred']) }}
                                    </div>
                                @endif
                                @foreach ($entry['limitations'] as $limitation)
                                    <div class="mt-1 text-gray-500 dark:text-gray-400">{{ $limitation }}</div>
                                @endforeach
                            </div>
                        @empty
                            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                                Les informations de traçabilité ne sont pas disponibles.
                            </p>
                        @endforelse
                    </div>
                </div>
            </x-filament::section>
        @elseif ($step === 'result')
            <x-filament::section heading="Résultat indisponible">
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    Aucun résultat de fusion n’est disponible pour cette session.
                </p>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
