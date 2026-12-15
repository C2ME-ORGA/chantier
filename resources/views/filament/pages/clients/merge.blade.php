<x-filament-panels::page>
    @php
        $stepLabels = [
            'select' => 'Sélection',
            'preview' => 'Prévisualisation',
            'confirm' => 'Confirmation',
            'result' => 'Résultat',
        ];
        $currentStep = $stepLabels[$step] ?? 'Sélection';
        $customFieldsWithSourceValues = array_values(array_filter(
            $custom_fields ?? [],
            static fn (array $field): bool => (bool) ($field['source_value_present'] ?? false),
        ));
    @endphp

    <div class="c2me-merge-page space-y-6">
        <div class="flex flex-col gap-2 rounded-c2me-lg border border-c2me-border bg-c2me-surface px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-sm font-medium text-c2me-text-muted">Étape : {{ $currentStep }}</p>

            <div class="flex flex-wrap items-center gap-2" aria-label="Progression de la fusion">
                @foreach ($stepLabels as $stepKey => $stepLabel)
                    <x-c2me.status-badge
                        :label="$stepLabel"
                        :color="$step === $stepKey ? 'primary' : 'neutral'"
                    />
                @endforeach
            </div>
        </div>

        @if ($step === 'select')
            <form wire:submit="preview" class="space-y-6">
                <x-c2me.info-card
                    title="Sélection des fiches"
                    description="Les fiches archivées et déjà fusionnées sont exclues de la recherche."
                    icon="heroicon-o-arrows-right-left"
                >
                    {{ $this->selectionForm }}

                    <div class="mt-4 space-y-2 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-4 text-sm leading-6 text-c2me-text-muted">
                        <p>La fiche cible (conservée) reçoit les éléments transférables de la fiche source.</p>
                        <p>La fiche source (absorbée) est archivée et reliée à la fiche cible après confirmation.</p>
                        <p>Les documents et conditions commerciales restent rattachés à la fiche source : ils ne sont pas transférés automatiquement.</p>
                    </div>
                </x-c2me.info-card>

                <x-c2me.action-group align="end">
                    <x-filament::button type="submit" icon="heroicon-o-eye">
                        Prévisualiser la fusion
                    </x-filament::button>
                </x-c2me.action-group>
            </form>
        @endif

        @if ($step === 'preview')
            <div class="grid gap-4 lg:grid-cols-2">
                @foreach (['target' => $target, 'source' => $source] as $role => $card)
                    @if ($card)
                        <x-c2me.info-card
                            :title="$role === 'target' ? 'Fiche cible (conservée)' : 'Fiche source (absorbée)'"
                            :icon="$role === 'target' ? 'heroicon-o-check-circle' : 'heroicon-o-archive-box'"
                        >
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="text-xs font-semibold tracking-[0.12em] text-c2me-text-subtle uppercase">
                                        Référence {{ $card['reference'] }}
                                    </p>
                                    <h3 class="mt-1 text-base font-semibold break-words text-c2me-text">
                                        {{ $card['display_name'] }}
                                    </h3>
                                </div>
                                <x-c2me.status-badge :label="$card['type_label']" color="info" />
                            </div>

                            <div class="mt-4 border-t border-c2me-border pt-4">
                                <x-c2me.info-grid
                                    :columns="2"
                                    empty-value="—"
                                    :items="$card['details']"
                                />
                            </div>
                        </x-c2me.info-card>
                    @endif
                @endforeach
            </div>

            @if ($fingerprint_changed)
                <x-c2me.info-card icon="heroicon-o-exclamation-triangle">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm font-medium text-amber-800 dark:text-amber-200">
                            Les fiches ont changé depuis la prévisualisation. Actualisez l’analyse avant de poursuivre.
                        </p>
                        <x-filament::button wire:click="refreshPreview" color="warning" icon="heroicon-o-arrow-path">
                            Actualiser l’analyse
                        </x-filament::button>
                    </div>
                </x-c2me.info-card>
            @endif

            @if ($stale_decision_keys !== [])
                <x-c2me.info-card icon="heroicon-o-exclamation-triangle">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm font-medium text-amber-800 dark:text-amber-200">
                            Des arbitrages sont devenus obsolètes et ne seront pas appliqués :
                            {{ implode(', ', $stale_decision_keys) }}. Actualisez l’analyse et refaites votre arbitrage.
                        </p>
                        <x-filament::button wire:click="refreshPreview" color="warning" icon="heroicon-o-arrow-path">
                            Actualiser l’analyse
                        </x-filament::button>
                    </div>
                </x-c2me.info-card>
            @endif

            <x-c2me.info-card title="Informations générales" icon="heroicon-o-identification">
                @if ($standard_fields !== [])
                    <div class="space-y-3">
                        @foreach ($standard_fields as $field)
                            @include('filament.pages.clients.partials.merge-field-card', ['field' => $field])
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-c2me-text-muted">Aucune information générale arbitrable pour cette fusion.</p>
                @endif
            </x-c2me.info-card>

            <x-c2me.info-card
                title="Arbitrages de champs"
                description="Champs personnalisés applicables aux fiches. Les valeurs divergentes exigent une décision explicite."
                icon="heroicon-o-adjustments-horizontal"
            >
                @if ($custom_fields !== [])
                    <div class="space-y-3">
                        @foreach ($custom_fields as $field)
                            @include('filament.pages.clients.partials.merge-field-card', ['field' => $field])
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-c2me-text-muted">Aucun champ personnalisé à arbitrer pour cette fusion.</p>
                @endif
            </x-c2me.info-card>

            @if ($conflicts !== [])
                <x-c2me.info-card
                    title="Conflits et arbitrages"
                    description="Contacts principaux, fonctions privilégiées et adresses principales en conflit."
                    icon="heroicon-o-exclamation-triangle"
                >
                    <div class="space-y-3">
                        @foreach ($conflicts as $conflict)
                            <div wire:key="{{ $conflict['key'] }}" class="rounded-c2me-lg border border-c2me-border bg-c2me-surface-muted p-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-c2me.status-badge
                                        :label="$conflict['state_label']"
                                        :color="$conflict['state_color'] === 'gray' ? 'neutral' : $conflict['state_color']"
                                    />
                                    <span class="text-sm font-semibold break-words text-c2me-text">{{ $conflict['label'] }}</span>
                                </div>
                                <p class="mt-2 text-sm leading-6 text-c2me-text-muted">{{ $conflict['message'] }}</p>

                                @if ($conflict['help'])
                                    <p class="mt-1 text-xs leading-5 text-c2me-text-subtle">{{ $conflict['help'] }}</p>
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
                                    <p class="mt-3 text-sm leading-6 text-rose-700 dark:text-rose-300">
                                        {{ $conflict['unavailable_reason'] }}
                                    </p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </x-c2me.info-card>
            @endif

            @if ($limitations !== [])
                <x-c2me.info-card title="Limitations non bloquantes" icon="heroicon-o-information-circle">
                    <ul class="list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                        @foreach ($limitations as $limitation)
                            <li wire:key="merge-limitation-{{ $limitation['code'] }}-{{ $loop->index }}">
                                <span class="font-medium text-c2me-text">{{ $limitation['label'] }}</span> — {{ $limitation['message'] }}
                            </li>
                        @endforeach
                    </ul>
                </x-c2me.info-card>
            @endif

            <x-c2me.info-card title="Éléments transférés" icon="heroicon-o-arrow-right-circle">
                <x-c2me.info-grid
                    :columns="2"
                    :items="[
                        ['label' => 'Établissements transférés', 'value' => $consequences['establishments']],
                        ['label' => 'Contacts transférés', 'value' => $consequences['contacts']],
                        ['label' => 'Adresses transférées', 'value' => $consequences['addresses']],
                        ['label' => 'Notes transférées', 'value' => $consequences['notes']],
                        ['label' => 'Champs personnalisés traités', 'value' => $consequences['custom_fields']],
                    ]"
                />

                <ul class="mt-4 list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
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
            </x-c2me.info-card>

            @if ($hidden_transfer_warning)
                <x-c2me.info-card title="Contacts et notes masqués" icon="heroicon-o-eye-slash">
                    <p class="text-sm leading-6 text-amber-800 dark:text-amber-200">
                        Certains contacts ou notes peuvent être transférés vers la fiche conservée. Leur contenu n’est pas consultable avec vos permissions actuelles.
                    </p>
                </x-c2me.info-card>
            @endif

            <div class="grid gap-4 lg:grid-cols-2">
                <x-c2me.info-card title="Contacts et moyens de communication" icon="heroicon-o-user-group">
                    @if (! $can_view_contacts)
                        <p class="text-sm leading-6 text-c2me-text-muted">
                            Les informations des contacts ne sont pas accessibles avec vos permissions actuelles.
                        </p>
                    @else
                        <div class="grid gap-4 sm:grid-cols-2">
                            @foreach (['target' => 'Cible', 'source' => 'Source'] as $key => $label)
                                <div>
                                    <p class="text-xs font-semibold tracking-wide text-c2me-text-subtle uppercase">{{ $label }}</p>
                                    @forelse ($contacts[$key] as $contact)
                                        <div class="mt-2 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-2 text-sm">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-medium break-words text-c2me-text">{{ $contact['name'] }}</span>
                                                @if ($contact['primary'])
                                                    <x-c2me.status-badge label="Principal" color="success" />
                                                @endif
                                                @if ($contact['archived'])
                                                    <x-c2me.status-badge label="Archivé" color="warning" />
                                                @endif
                                            </div>
                                            <div class="mt-1 text-c2me-text-muted">
                                                {{ $contact['job_title'] ?: 'Fonction non renseignée' }} — {{ $contact['owner'] }}
                                            </div>
                                            @foreach ($contact['functions'] as $function)
                                                <div class="text-c2me-text-muted">
                                                    Fonction : {{ $function['name'] }}@if ($function['primary']) (privilégiée)@endif
                                                </div>
                                            @endforeach
                                            @foreach ($contact['methods'] as $method)
                                                <div class="break-words text-c2me-text-muted">
                                                    {{ $method['channel'] }}@if ($method['type']) ({{ $method['type'] }})@endif : {{ $method['value'] }}
                                                </div>
                                            @endforeach
                                        </div>
                                    @empty
                                        <p class="mt-2 text-sm text-c2me-text-muted">Aucun contact.</p>
                                    @endforelse
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-c2me.info-card>

                <x-c2me.info-card title="Notes" icon="heroicon-o-pencil-square">
                    @if (! $can_view_contacts)
                        <p class="text-sm leading-6 text-c2me-text-muted">
                            Les notes ne sont pas accessibles avec vos permissions actuelles.
                        </p>
                    @else
                        <div class="grid gap-4 sm:grid-cols-2">
                            @foreach (['target' => 'Cible', 'source' => 'Source'] as $key => $label)
                                <div>
                                    <p class="text-xs font-semibold tracking-wide text-c2me-text-subtle uppercase">{{ $label }}</p>
                                    @forelse ($notes[$key] as $note)
                                        <div class="mt-2 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-2 text-sm">
                                            <div class="flex flex-wrap justify-between gap-2 text-xs text-c2me-text-subtle">
                                                <span>{{ $note['author'] }}</span>
                                                <span>{{ $note['noted_at'] }}</span>
                                            </div>
                                            <p class="mt-1 break-words whitespace-pre-line text-c2me-text">{{ $note['content'] }}</p>
                                        </div>
                                    @empty
                                        <p class="mt-2 text-sm text-c2me-text-muted">Aucune note.</p>
                                    @endforelse
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-c2me.info-card>
            </div>

            @include('filament.pages.clients.partials.merge-source-retained-card')

            <x-c2me.info-card title="Conséquences de l’archivage" icon="heroicon-o-archive-box">
                <p class="text-sm leading-6 text-c2me-text">
                    La fiche source {{ $source['reference'] }} sera archivée, marquée comme fusionnée vers
                    {{ $target['reference'] }} et ne pourra plus être restaurée ou fusionnée à nouveau.
                </p>
                <p class="mt-2 text-sm leading-6 text-c2me-text-muted">
                    Les détails d’entreprise ou de particulier de la source sont conservés. Les journaux d’activité historiques restent sur leur fiche d’origine.
                </p>
            </x-c2me.info-card>

            <x-c2me.info-card title="Historique et conséquences de la fusion" icon="heroicon-o-clock">
                <h4 class="text-sm font-semibold text-c2me-text">Fusions déjà enregistrées</h4>
                @forelse ($history as $entry)
                    <div class="mt-2 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-c2me.status-badge :label="$entry['subject']" color="neutral" />
                            <span class="font-medium text-c2me-text">{{ $entry['action'] }}</span>
                            <span class="text-c2me-text-muted">{{ $entry['date'] }}</span>
                            <span class="text-c2me-text-muted">par {{ $entry['actor'] }}</span>
                        </div>
                        <div class="mt-1 break-words text-c2me-text-muted">
                            Cible {{ $entry['target_reference'] ?: '—' }} / Source {{ $entry['source_reference'] ?: '—' }}
                            @if ($entry['transferred'] !== [])
                                — {{ implode(', ', $entry['transferred']) }}
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="mt-2 text-sm text-c2me-text-muted">Aucune fusion antérieure enregistrée.</p>
                @endforelse
            </x-c2me.info-card>

            <x-c2me.info-card icon="heroicon-o-check-circle">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    <div class="space-y-1 text-sm leading-6">
                        @if (! $is_executable)
                            @if ($blocking_conflicts !== [])
                                <div class="text-rose-700 dark:text-rose-300">
                                    Fusion impossible : {{ count($blocking_conflicts) }} conflit(s) bloquant(s) non arbitrable(s).
                                    <ul class="mt-1 list-disc pl-5 text-xs">
                                        @foreach ($blocking_conflicts as $blockingConflict)
                                            <li>{{ $blockingConflict['message'] }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @elseif ($locked_arbitrations > 0)
                                <span class="text-rose-700 dark:text-rose-300">
                                    Fusion impossible : {{ $locked_arbitrations }} arbitrage(s) de contact nécessite(nt) une autorisation dédiée.
                                </span>
                            @elseif ($pending_decision_keys !== [])
                                <span class="text-rose-700 dark:text-rose-300">
                                    Arbitrages manquants : {{ count($pending_decision_keys) }}.
                                </span>
                            @else
                                <span class="text-rose-700 dark:text-rose-300">
                                    La fusion n’est pas possible dans l’état actuel de la prévisualisation.
                                </span>
                            @endif
                        @else
                            <span class="font-medium text-emerald-700 dark:text-emerald-300">
                                Tous les arbitrages requis sont renseignés.
                            </span>
                        @endif
                    </div>

                    <x-filament::button
                        wire:click="openConfirmation"
                        icon="heroicon-o-check"
                        :disabled="! $can_confirm"
                        class="shrink-0"
                    >
                        Poursuivre vers la confirmation
                    </x-filament::button>
                </div>
            </x-c2me.info-card>
        @endif

        @if ($step === 'confirm')
            <x-c2me.info-card title="Récapitulatif de confirmation" icon="heroicon-o-clipboard-document-check">
                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-c2me-text-subtle">Fiche cible — client conservé</dt>
                        <dd class="mt-0.5 font-medium break-words text-c2me-text">{{ $target['display_name'] }} ({{ $target['reference'] }})</dd>
                    </div>
                    <div>
                        <dt class="text-c2me-text-subtle">Fiche source — client absorbé</dt>
                        <dd class="mt-0.5 font-medium break-words text-c2me-text">{{ $source['display_name'] }} ({{ $source['reference'] }})</dd>
                    </div>
                </dl>

                <h4 class="mt-5 text-sm font-semibold text-c2me-text">Décisions prises</h4>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                    @forelse ($decision_summary as $decision)
                        <li>
                            <span class="font-medium text-c2me-text">{{ $decision['label'] }}</span> : {{ $decision['value'] }}
                        </li>
                    @empty
                        <li>Aucune décision d’arbitrage n’est nécessaire.</li>
                    @endforelse
                </ul>

                <h4 class="mt-5 text-sm font-semibold text-c2me-text">Relations transférées</h4>
                <p class="mt-2 text-sm leading-6 text-c2me-text-muted">
                    {{ $consequences['establishments'] }} établissement(s),
                    {{ $consequences['contacts'] }} contact(s),
                    {{ $consequences['addresses'] }} adresse(s),
                    {{ $consequences['notes'] }} note(s),
                    {{ $consequences['custom_fields'] }} champ(s) personnalisé(s) traité(s).
                </p>

                @if ($customFieldsWithSourceValues !== [])
                    <h4 class="mt-5 text-sm font-semibold text-c2me-text">Champs personnalisés</h4>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                        @foreach ($customFieldsWithSourceValues as $field)
                            <li>
                                <span class="font-medium text-c2me-text">{{ $field['label'] }}</span> —
                                @if ($field['source_value_deleted_on_merge'])
                                    @if ($field['choice'] === 'target')
                                        la valeur cible est conservée et la valeur source sera supprimée après la fusion.
                                    @elseif ($field['choice'] === 'source')
                                        la valeur source remplace la valeur cible et la ligne de valeur source sera supprimée après la fusion.
                                    @else
                                        la valeur source sera supprimée après la fusion.
                                    @endif
                                @else
                                    la valeur source sera transférée automatiquement à la fiche cible.
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                <h4 class="mt-5 text-sm font-semibold text-c2me-text">Limitations restantes</h4>
                @if ($limitations === [])
                    <p class="mt-2 text-sm text-c2me-text-muted">Aucune limitation non bloquante.</p>
                @else
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                        @foreach ($limitations as $limitation)
                            <li>{{ $limitation['message'] }}</li>
                        @endforeach
                    </ul>
                @endif

                @if ($hidden_transfer_warning)
                    <p class="mt-5 rounded-c2me-md border border-amber-300 bg-amber-50 p-3 text-sm leading-6 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                        Certains contacts ou notes peuvent être transférés vers la fiche conservée. Leur contenu n’est pas consultable avec vos permissions actuelles.
                    </p>
                @endif

                <h4 class="mt-5 text-sm font-semibold text-c2me-text">Conséquences sur la fiche source</h4>
                <p class="mt-2 text-sm leading-6 text-c2me-text-muted">
                    La fiche {{ $source['reference'] }} sera archivée, marquée comme fusionnée vers
                    {{ $target['reference'] }} et ne pourra plus être restaurée ou fusionnée à nouveau.
                </p>

                <ul class="mt-3 list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                    <li>La source sera archivée et marquée comme fusionnée.</li>
                    <li>La source ne pourra plus être restaurée ou fusionnée.</li>
                    <li>Les documents et conditions commerciales resteront sur la source.</li>
                    <li>Les journaux historiques resteront sur la source.</li>
                </ul>

                <h4 class="mt-5 text-sm font-semibold text-c2me-text">Éléments non transférés</h4>
                <p class="mt-2 text-sm leading-6 text-c2me-text-muted">
                    Le détail de ce qui restera sur la fiche source est rappelé ci-dessous.
                </p>

                <label class="mt-6 flex items-start gap-3 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3">
                    <input
                        type="checkbox"
                        wire:model.live="confirmationChecked"
                        class="mt-1 h-4 w-4 rounded border-c2me-border-strong text-c2me-600 focus:ring-c2me-focus"
                    >
                    <span class="text-sm leading-6 text-c2me-text">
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
            </x-c2me.info-card>

            @include('filament.pages.clients.partials.merge-source-retained-card')
        @endif

        @if ($step === 'result' && $result)
            <x-c2me.info-card title="Fusion réalisée" icon="heroicon-o-check-circle">
                <div class="space-y-5">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-c2me.status-badge label="Fiche cible conservée" color="success" />
                        <span class="text-base font-semibold break-words text-c2me-text">
                            {{ $result['target_reference'] }}
                        </span>
                        @if ($result['target_name'])
                            <span class="text-c2me-text-muted">— {{ $result['target_name'] }}</span>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        @if ($result['source_merged'])
                            <x-c2me.status-badge label="Fiche source fusionnée" color="neutral" />
                        @else
                            <x-c2me.status-badge label="État de la source non confirmé" color="warning" />
                        @endif
                        <span class="text-sm font-medium break-words text-c2me-text">{{ $result['source_reference'] }}</span>
                        @if ($result['source_merged'])
                            <span class="text-sm text-c2me-text-muted">est désormais archivée et reliée à la cible.</span>
                        @endif
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <x-filament::button tag="a" :href="$result['target_url']" icon="heroicon-o-eye">
                            Consulter la fiche cible
                        </x-filament::button>

                        @if ($result['source_url'])
                            <x-filament::button tag="a" :href="$result['source_url']" color="gray" outlined icon="heroicon-o-archive-box">
                                Consulter la fiche source
                            </x-filament::button>
                        @endif

                        <x-filament::button wire:click="restart" color="gray" outlined icon="heroicon-o-plus">
                            Fusionner d’autres fiches
                        </x-filament::button>
                    </div>

                    <div class="border-t border-c2me-border pt-4">
                        <x-c2me.info-grid
                            :columns="2"
                            :items="[
                                ['label' => 'Date de la fusion', 'value' => $result['merged_at']],
                                ['label' => 'Décisions appliquées', 'value' => $result['applied_decisions'] === [] ? 'Aucune' : implode(', ', $result['applied_decisions'])],
                            ]"
                        />
                    </div>

                    <div class="border-t border-c2me-border pt-4">
                        <h4 class="text-sm font-semibold text-c2me-text">Données transférées</h4>
                        <p class="mt-1 text-sm leading-6 break-words text-c2me-text-muted">
                            {{ $result['transferred']['establishments'] ?? 0 }} établissement(s),
                            {{ $result['transferred']['contacts'] ?? 0 }} contact(s),
                            {{ $result['transferred']['addresses'] ?? 0 }} adresse(s),
                            {{ $result['transferred']['notes'] ?? 0 }} note(s),
                            {{ $result['transferred']['custom_fields'] ?? 0 }} champ(s) personnalisé(s) traité(s).
                        </p>
                    </div>
                </div>
            </x-c2me.info-card>

            @include('filament.pages.clients.partials.merge-source-retained-card', [
                'title' => 'Informations conservées sur la fiche source',
            ])

            <x-c2me.info-card title="Traçabilité" icon="heroicon-o-clock">
                @forelse ($result['traceability'] as $entry)
                    <div class="mt-2 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium text-c2me-text">{{ $entry['action'] }}</span>
                            <span class="text-c2me-text-muted">{{ $entry['date'] }}</span>
                            <span class="text-c2me-text-muted">par {{ $entry['actor'] }}</span>
                        </div>
                        @if ($entry['transferred'] !== [])
                            <div class="mt-1 break-words text-c2me-text-muted">
                                {{ implode(', ', $entry['transferred']) }}
                            </div>
                        @endif
                        @foreach ($entry['limitations'] as $limitation)
                            <div class="mt-1 break-words text-c2me-text-muted">{{ $limitation }}</div>
                        @endforeach
                    </div>
                @empty
                    <p class="mt-2 text-sm text-c2me-text-muted">
                        Les informations de traçabilité ne sont pas disponibles.
                    </p>
                @endforelse
            </x-c2me.info-card>
        @elseif ($step === 'result')
            <x-c2me.empty-state
                icon="heroicon-o-information-circle"
                title="Résultat indisponible"
                description="Aucun résultat de fusion n’est disponible pour cette session."
            />
        @endif
    </div>
</x-filament-panels::page>
