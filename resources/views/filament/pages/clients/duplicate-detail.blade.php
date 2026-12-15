<x-filament-panels::page>
    @php
        $tabItems = [
            [
                'key' => 'synthese',
                'label' => 'Synthèse',
                'icon' => 'heroicon-o-identification',
                'active' => $activeTab === 'synthese',
                'wireClick' => "\$set('activeTab', 'synthese')",
            ],
            [
                'key' => 'comparaison',
                'label' => 'Comparaison détaillée',
                'icon' => 'heroicon-o-arrows-right-left',
                'active' => $activeTab === 'comparaison',
                'wireClick' => "\$set('activeTab', 'comparaison')",
            ],
            [
                'key' => 'raisons',
                'label' => 'Raisons de détection',
                'icon' => 'heroicon-o-light-bulb',
                'active' => $activeTab === 'raisons',
                'wireClick' => "\$set('activeTab', 'raisons')",
            ],
            [
                'key' => 'fusion',
                'label' => 'Fusion',
                'icon' => 'heroicon-o-arrows-pointing-in',
                'active' => $activeTab === 'fusion',
                'wireClick' => "\$set('activeTab', 'fusion')",
            ],
        ];
        $sideLabels = ['left' => 'Client A', 'right' => 'Client B'];
    @endphp

    <div class="c2me-duplicate-detail space-y-6">
        <x-c2me.page-tabs :items="$tabItems" label="Onglets de comparaison des doublons" />

        {{-- Synthèse --}}
        <div @class(['space-y-6', 'hidden' => $activeTab !== 'synthese'])>
            <x-c2me.info-card
                :title="$comparison_state['label']"
                icon="heroicon-o-scale"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <x-c2me.status-badge
                        :label="$comparison_state['label']"
                        :color="$comparison_state['color']"
                    />
                    <x-c2me.status-badge
                        :label="'Fusionabilité historique : '.$candidate['historical_fusionability']"
                        :color="$candidate['historical_fusionability_color'] === 'gray' ? 'neutral' : ($candidate['historical_fusionability_color'] ?? 'neutral')"
                    />
                </div>
                <p class="mt-2 text-sm leading-6 text-c2me-text-muted">
                    {{ $comparison_state['message'] }}
                </p>
                <p class="mt-2 text-sm leading-6 text-c2me-text-muted">
                    Les raisons historiques correspondent au moment de la détection. Les incompatibilités actuelles sont recalculées en lecture seule à partir des fiches existantes.
                </p>
            </x-c2me.info-card>

            <div class="grid gap-6 lg:grid-cols-2">
                @foreach ($sideLabels as $side => $label)
                    @php
                        $client = $clients[$side];
                    @endphp

                    <x-c2me.info-card :title="$label" icon="heroicon-o-building-office-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-c2me.status-badge
                                :label="$client['type']"
                                :color="$client['type'] === 'Entreprise' ? 'info' : 'neutral'"
                            />
                            @if ($client['archived'])
                                <x-c2me.status-badge label="Archivé" color="warning" />
                            @endif
                            @if ($client['merged'])
                                <x-c2me.status-badge label="Fusionné" color="danger" />
                            @endif
                        </div>

                        <p class="mt-3 text-xs font-semibold tracking-[0.12em] text-c2me-text-subtle uppercase">
                            {{ $client['reference'] }}
                        </p>
                        <h3 class="mt-1 text-lg leading-7 font-semibold break-words text-c2me-text">
                            {{ $client['display_name'] }}
                        </h3>

                        @if ($client['merged'])
                            <p class="mt-2 text-sm leading-6 text-c2me-text-muted">
                                Ce client est fusionné@if ($client['merged_into_reference']) vers {{ $client['merged_into_reference'] }}@endif.
                            </p>
                        @endif

                        <div class="mt-4 border-t border-c2me-border pt-4">
                            <x-c2me.info-grid
                                :columns="2"
                                empty-value="—"
                                :items="$client['details']"
                            />
                        </div>

                        <div class="mt-4 border-t border-c2me-border pt-4">
                            <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                Coordonnées accessibles
                            </p>

                            @if ($contacts['visible'])
                                @php
                                    $sideMethods = collect($contacts[$side])->flatMap(fn (array $contact): array => $contact['methods']);
                                @endphp

                                @if ($sideMethods->isNotEmpty())
                                    <ul class="mt-2 space-y-1.5 text-sm">
                                        @foreach ($sideMethods as $method)
                                            <li class="flex flex-wrap items-baseline gap-x-2">
                                                <span class="text-c2me-text-subtle">{{ $method['channel'] }} :</span>
                                                <span class="font-medium break-all text-c2me-text">{{ $method['value'] }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @else
                                    <p class="mt-1 text-sm text-c2me-text-muted">Aucune coordonnée renseignée.</p>
                                @endif
                            @else
                                <p class="mt-1 text-sm leading-6 text-c2me-text-muted">
                                    {{ $contacts['message'] }}
                                </p>
                            @endif
                        </div>

                        @if ($client['url'])
                            <div class="mt-4 border-t border-c2me-border pt-4">
                                <x-filament::button
                                    tag="a"
                                    :href="$client['url']"
                                    size="sm"
                                    color="gray"
                                    outlined
                                    icon="heroicon-o-arrow-top-right-on-square"
                                >
                                    Ouvrir la fiche
                                </x-filament::button>
                            </div>
                        @endif
                    </x-c2me.info-card>
                @endforeach
            </div>
        </div>

        {{-- Comparaison détaillée --}}
        <div @class(['space-y-6', 'hidden' => $activeTab !== 'comparaison'])>
            @if ($is_comparable)
                <x-c2me.info-card title="Comparaison des champs" icon="heroicon-o-arrows-right-left">
                    <div class="space-y-3">
                        @forelse ($fields as $field)
                            <article
                                wire:key="duplicate-field-{{ $field['key'] }}"
                                class="rounded-c2me-lg border border-c2me-border bg-c2me-surface-muted p-4"
                            >
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h3 class="text-sm font-semibold break-words text-c2me-text">
                                        {{ $field['label'] }}
                                    </h3>
                                    <x-c2me.status-badge
                                        :label="$field['state_label']"
                                        :color="$field['state_color'] === 'gray' ? 'neutral' : $field['state_color']"
                                    />
                                </div>

                                <div class="mt-3 grid gap-3 md:grid-cols-2">
                                    <div class="min-w-0 rounded-c2me-md border border-c2me-border bg-c2me-surface px-3 py-2">
                                        <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">Client A</p>
                                        <p class="mt-1 text-sm break-words whitespace-pre-line text-c2me-text">{{ $field['left'] }}</p>
                                    </div>
                                    <div class="min-w-0 rounded-c2me-md border border-c2me-border bg-c2me-surface px-3 py-2">
                                        <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">Client B</p>
                                        <p class="mt-1 text-sm break-words whitespace-pre-line text-c2me-text">{{ $field['right'] }}</p>
                                    </div>
                                </div>
                            </article>
                        @empty
                            <p class="text-sm text-c2me-text-muted">Aucun champ comparable.</p>
                        @endforelse
                    </div>
                </x-c2me.info-card>

                <x-c2me.info-card title="Établissements" icon="heroicon-o-building-office-2">
                    @if ($section_states['establishments'])
                        <div class="mb-4">
                            <x-c2me.status-badge
                                :label="'Comparaison : '.$section_states['establishments']['label']"
                                :color="$section_states['establishments']['color'] === 'gray' ? 'neutral' : $section_states['establishments']['color']"
                            />
                        </div>
                    @endif

                    <div class="grid gap-6 lg:grid-cols-2">
                        @foreach ($sideLabels as $side => $label)
                            <div>
                                <h3 class="text-sm font-semibold text-c2me-text">{{ $label }}</h3>

                                @forelse ($establishments[$side] as $establishment)
                                    <div class="mt-3 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                                        <div class="flex flex-wrap items-center gap-2 font-medium text-c2me-text">
                                            {{ $establishment['name'] }}
                                            @if ($establishment['archived'])
                                                <x-c2me.status-badge label="Archivé" color="warning" />
                                            @endif
                                        </div>
                                        <div class="mt-1 text-c2me-text-muted">SIRET : {{ $establishment['siret'] }}</div>
                                        <div class="mt-1 break-words text-c2me-text">{{ $establishment['address'] }}</div>
                                    </div>
                                @empty
                                    <p class="mt-2 text-sm text-c2me-text-muted">Aucun établissement renseigné.</p>
                                @endforelse
                            </div>
                        @endforeach
                    </div>
                </x-c2me.info-card>

                <x-c2me.info-card title="Adresses" icon="heroicon-o-map-pin">
                    @if ($section_states['addresses'])
                        <div class="mb-4">
                            <x-c2me.status-badge
                                :label="'Comparaison : '.$section_states['addresses']['label']"
                                :color="$section_states['addresses']['color'] === 'gray' ? 'neutral' : $section_states['addresses']['color']"
                            />
                        </div>
                    @endif

                    <div class="grid gap-6 lg:grid-cols-2">
                        @foreach ($sideLabels as $side => $label)
                            <div>
                                <h3 class="text-sm font-semibold text-c2me-text">{{ $label }}</h3>

                                @forelse ($addresses[$side] as $address)
                                    <div class="mt-3 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                                        <div class="flex flex-wrap items-center gap-2 font-medium text-c2me-text">
                                            {{ $address['label'] }}
                                            @if ($address['archived'])
                                                <x-c2me.status-badge label="Archivé" color="warning" />
                                            @endif
                                        </div>
                                        <div class="mt-1 text-c2me-text-muted">{{ $address['types'] }}</div>
                                        <div class="mt-1 break-words text-c2me-text">{{ $address['address'] }}</div>
                                        <div class="mt-1 text-c2me-text-subtle">{{ $address['owner'] }}</div>
                                    </div>
                                @empty
                                    <p class="mt-2 text-sm text-c2me-text-muted">Aucune adresse renseignée.</p>
                                @endforelse
                            </div>
                        @endforeach
                    </div>
                </x-c2me.info-card>

                <x-c2me.info-card title="Contacts" icon="heroicon-o-user-group">
                    @if (! $contacts['visible'])
                        <p class="text-sm leading-6 text-c2me-text-muted">{{ $contacts['message'] }}</p>
                    @else
                        @if ($section_states['contacts'])
                            <div class="mb-4">
                                <x-c2me.status-badge
                                    :label="'Comparaison : '.$section_states['contacts']['label']"
                                    :color="$section_states['contacts']['color'] === 'gray' ? 'neutral' : $section_states['contacts']['color']"
                                />
                            </div>
                        @endif

                        <div class="grid gap-6 lg:grid-cols-2">
                            @foreach ($sideLabels as $side => $label)
                                <div>
                                    <h3 class="text-sm font-semibold text-c2me-text">{{ $label }}</h3>

                                    @forelse ($contacts[$side] as $contact)
                                        <div class="mt-3 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                                            <div class="flex flex-wrap items-center gap-2 font-medium text-c2me-text">
                                                {{ $contact['name'] }}
                                                @if ($contact['archived'])
                                                    <x-c2me.status-badge label="Archivé" color="warning" />
                                                @endif
                                            </div>

                                            @if ($contact['job_title'])
                                                <div class="mt-1 text-c2me-text-muted">{{ $contact['job_title'] }}</div>
                                            @endif

                                            <div class="mt-1 text-c2me-text-subtle">{{ $contact['owner'] }}</div>

                                            @foreach ($contact['methods'] as $method)
                                                <div class="mt-1 break-words text-c2me-text">
                                                    {{ $method['channel'] }}@if ($method['type']) ({{ $method['type'] }})@endif : {{ $method['value'] }}
                                                </div>
                                            @endforeach
                                        </div>
                                    @empty
                                        <p class="mt-2 text-sm text-c2me-text-muted">Aucun contact renseigné.</p>
                                    @endforelse
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-c2me.info-card>
            @else
                <x-c2me.empty-state
                    icon="heroicon-o-arrows-right-left"
                    title="Comparaison indisponible"
                    :description="$comparison_state['message']"
                />
            @endif
        </div>

        {{-- Raisons de détection --}}
        <div @class(['space-y-6', 'hidden' => $activeTab !== 'raisons'])>
            <x-c2me.info-card
                title="Pourquoi ces clients ont-ils été détectés comme doublons ?"
                description="Les raisons ci-dessous sont l’instantané historique enregistré lors de la détection. Le score n’est pas recalculé dans cet écran."
                icon="heroicon-o-light-bulb"
            >
                @if (! $reasons['available'])
                    <p class="text-sm leading-6 text-c2me-text-muted">{{ $reasons['message'] }}</p>
                @else
                    <div class="flex flex-wrap items-center gap-2">
                        <x-c2me.status-badge
                            :label="'Fusionabilité historique : '.$reasons['fusionability']"
                            :color="$reasons['fusionability_color'] === 'gray' ? 'neutral' : $reasons['fusionability_color']"
                        />
                    </div>

                    @if ($reasons['blocking_reasons'])
                        <div class="mt-5">
                            <h3 class="text-sm font-semibold text-c2me-text">Motifs bloquants</h3>
                            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                                @foreach ($reasons['blocking_reasons'] as $reason)
                                    <li>{{ $reason }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if ($reasons['explanations'])
                        <div class="mt-5">
                            <h3 class="text-sm font-semibold text-c2me-text">Explications</h3>
                            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                                @foreach ($reasons['explanations'] as $explanation)
                                    <li>{{ $explanation }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="mt-6 space-y-3">
                        <h3 class="text-sm font-semibold text-c2me-text">Signaux conservés</h3>

                        @forelse ($reasons['retained_signals'] as $signal)
                            <article class="rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium break-words text-c2me-text">{{ $signal['description'] }}</span>
                                    <x-c2me.status-badge :label="$signal['category']" color="info" />
                                    <x-c2me.status-badge :label="$signal['strength']" color="neutral" />
                                </div>

                                @if ($signal['values'])
                                    <dl class="mt-2 grid gap-2 sm:grid-cols-3">
                                        @foreach ($signal['values'] as $value)
                                            <div>
                                                <dt class="text-xs text-c2me-text-subtle">{{ $value['field'] }}</dt>
                                                <dd class="mt-0.5 break-words text-c2me-text">A : {{ $value['left'] }} · B : {{ $value['right'] }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                @endif

                                <details class="mt-2">
                                    <summary class="cursor-pointer text-xs text-c2me-text-subtle">Détails techniques</summary>
                                    <p class="mt-1 font-mono text-xs break-all text-c2me-text-subtle">{{ $signal['code'] }}</p>
                                </details>
                            </article>
                        @empty
                            <p class="text-sm text-c2me-text-muted">Aucun signal conservé.</p>
                        @endforelse
                    </div>

                    <div class="mt-6 space-y-3">
                        <h3 class="text-sm font-semibold text-c2me-text">Contributions au score</h3>

                        @forelse ($reasons['contributions'] as $contribution)
                            <article class="rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                                <div class="font-medium text-c2me-text">{{ $contribution['family'] }}</div>
                                <div class="mt-1 leading-6 text-c2me-text-muted">{{ $contribution['explanation'] }}</div>
                                <div class="mt-1 text-xs text-c2me-text-subtle">
                                    Score retenu : {{ $contribution['score'] }} / plafond {{ $contribution['cap'] }} — brut : {{ $contribution['raw_score'] }}
                                </div>

                                @if ($contribution['included'])
                                    <div class="mt-1 text-xs break-all text-c2me-text-subtle">
                                        Signaux inclus : {{ implode(', ', $contribution['included']) }}
                                    </div>
                                @endif

                                @if ($contribution['ignored'])
                                    <div class="mt-1 text-xs break-all text-c2me-text-subtle">
                                        Signaux ignorés : {{ implode(', ', $contribution['ignored']) }}
                                    </div>
                                @endif
                            </article>
                        @empty
                            <p class="text-sm text-c2me-text-muted">Aucune contribution enregistrée.</p>
                        @endforelse
                    </div>

                    <div class="mt-6 space-y-3">
                        <h3 class="text-sm font-semibold text-c2me-text">Signaux ignorés</h3>

                        @forelse ($reasons['ignored_signals'] as $signal)
                            <article class="rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium break-words text-c2me-text">{{ $signal['description'] }}</span>
                                    <x-c2me.status-badge :label="$signal['category']" color="info" />
                                    <x-c2me.status-badge :label="$signal['strength']" color="neutral" />
                                </div>

                                @if ($signal['values'])
                                    <dl class="mt-2 grid gap-2 sm:grid-cols-3">
                                        @foreach ($signal['values'] as $value)
                                            <div>
                                                <dt class="text-xs text-c2me-text-subtle">{{ $value['field'] }}</dt>
                                                <dd class="mt-0.5 break-words text-c2me-text">A : {{ $value['left'] }} · B : {{ $value['right'] }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                @endif

                                <details class="mt-2">
                                    <summary class="cursor-pointer text-xs text-c2me-text-subtle">Détails techniques</summary>
                                    <p class="mt-1 font-mono text-xs break-all text-c2me-text-subtle">{{ $signal['code'] }}</p>
                                </details>
                            </article>
                        @empty
                            <p class="text-sm text-c2me-text-muted">Aucun signal ignoré.</p>
                        @endforelse
                    </div>

                    <div class="mt-6 space-y-3">
                        <h3 class="text-sm font-semibold text-c2me-text">Incompatibilités historiques</h3>

                        @forelse ($reasons['incompatibilities'] as $incompatibility)
                            <article class="rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                                <div class="font-medium break-words text-c2me-text">{{ $incompatibility['description'] }}</div>
                                <p class="mt-1 font-mono text-xs break-all text-c2me-text-subtle">{{ $incompatibility['code'] }}</p>

                                @foreach ($incompatibility['values'] as $value)
                                    <div class="mt-1 text-xs text-c2me-text-muted">
                                        {{ $value['field'] }} : A {{ $value['left'] }} · B {{ $value['right'] }}
                                    </div>
                                @endforeach
                            </article>
                        @empty
                            <p class="text-sm text-c2me-text-muted">Aucune incompatibilité historique enregistrée.</p>
                        @endforelse
                    </div>
                @endif
            </x-c2me.info-card>

            <x-c2me.info-card title="Évaluation actuelle" icon="heroicon-o-scale">
                <div class="flex flex-wrap items-center gap-2">
                    <x-c2me.status-badge :label="$comparison_state['label']" :color="$comparison_state['color']" />
                    <x-c2me.status-badge
                        :label="'Fusionabilité historique : '.$candidate['historical_fusionability']"
                        :color="$candidate['historical_fusionability_color'] === 'gray' ? 'neutral' : ($candidate['historical_fusionability_color'] ?? 'neutral')"
                    />
                </div>

                <p class="mt-2 text-sm leading-6 text-c2me-text-muted">{{ $comparison_state['message'] }}</p>

                <h3 class="mt-4 text-sm font-semibold text-c2me-text">Incompatibilités actuelles</h3>

                @forelse ($current_incompatibilities as $incompatibility)
                    <article class="mt-2 rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm">
                        <div class="font-medium break-words text-c2me-text">{{ $incompatibility['description'] }}</div>
                        <p class="mt-1 font-mono text-xs break-all text-c2me-text-subtle">{{ $incompatibility['code'] }}</p>

                        @foreach ($incompatibility['values'] as $value)
                            <div class="mt-1 text-xs text-c2me-text-muted">
                                {{ $value['field'] }} : A {{ $value['left'] }} · B {{ $value['right'] }}
                            </div>
                        @endforeach
                    </article>
                @empty
                    <p class="mt-2 text-sm text-c2me-text-muted">Aucune incompatibilité actuelle identifiée.</p>
                @endforelse
            </x-c2me.info-card>
        </div>

        {{-- Fusion --}}
        <div @class(['space-y-6', 'hidden' => $activeTab !== 'fusion'])>
            <x-c2me.info-card
                title="Choisir la fiche à conserver"
                description="Sélectionnez explicitement la fiche qui sera conservée. L’autre fiche sera absorbée et archivée après confirmation dans l’assistant de fusion."
                icon="heroicon-o-arrows-pointing-in"
            >
                @if ($can_merge)
                    <fieldset class="space-y-4">
                        <legend class="sr-only">Fiche à conserver</legend>

                        <div class="grid gap-4 md:grid-cols-2">
                            @foreach ($sideLabels as $side => $label)
                                @php
                                    $client = $clients[$side];
                                    $isPreserved = $preserved_side === $side;
                                @endphp

                                <label
                                    wire:key="merge-choice-{{ $side }}-{{ $preserved_side }}"
                                    class="relative flex cursor-pointer gap-3 rounded-c2me-lg border p-4 transition focus-within:ring-2 focus-within:ring-c2me-focus focus-within:ring-offset-2 focus-within:ring-offset-c2me-surface {{ $isPreserved ? 'border-c2me-500 bg-c2me-50 dark:border-c2me-300 dark:bg-c2me-900' : 'border-c2me-border bg-c2me-surface hover:border-c2me-border-strong' }}"
                                >
                                    <input
                                        type="radio"
                                        name="preservedSide"
                                        value="{{ $side }}"
                                        wire:model.live="preservedSide"
                                        class="mt-1 h-4 w-4 border-c2me-border-strong text-c2me-600 focus:ring-c2me-focus"
                                    >

                                    <span class="min-w-0 flex-1 space-y-1">
                                        <span class="block text-xs font-semibold tracking-[0.12em] text-c2me-text-subtle uppercase">
                                            {{ $label }} · {{ $client['reference'] }}
                                        </span>
                                        <span class="block text-base font-semibold break-words text-c2me-text">
                                            {{ $client['display_name'] }}
                                        </span>
                                        <span class="block text-sm text-c2me-text-muted">
                                            {{ $client['type'] }}
                                        </span>
                                        <span class="mt-2 inline-flex">
                                            <x-c2me.status-badge
                                                :label="$isPreserved ? 'Fiche conservée' : 'Fiche absorbée'"
                                                :color="$isPreserved ? 'success' : 'warning'"
                                            />
                                        </span>
                                    </span>
                                </label>
                            @endforeach
                        </div>

                        @php
                            $preservedClient = $clients[$preserved_side];
                            $absorbedSide = $preserved_side === 'left' ? 'right' : 'left';
                            $absorbedClient = $clients[$absorbedSide];
                        @endphp

                        <p class="rounded-c2me-md border border-c2me-border bg-c2me-surface-muted p-3 text-sm leading-6 text-c2me-text-muted">
                            La fiche {{ $preservedClient['reference'] }} ({{ $preservedClient['display_name'] }}) sera conservée.
                            La fiche {{ $absorbedClient['reference'] }} ({{ $absorbedClient['display_name'] }}) sera absorbée puis archivée.
                        </p>

                        <div class="flex flex-col gap-3 border-t border-c2me-border pt-4 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-sm leading-6 text-c2me-text-muted">
                                Le préflight de l’assistant de fusion vérifiera les règles métier, les conflits et les arbitrages obligatoires avant toute confirmation.
                            </p>

                            <x-filament::button
                                tag="a"
                                :href="$merge_url"
                                icon="heroicon-o-arrow-right"
                                class="shrink-0"
                            >
                                Préparer la fusion
                            </x-filament::button>
                        </div>
                    </fieldset>
                @else
                    <p class="text-sm leading-6 text-c2me-text-muted">
                        La préparation de la fusion n’est pas disponible pour ce rapprochement dans son état actuel ou avec vos permissions.
                    </p>
                @endif
            </x-c2me.info-card>

            <x-c2me.info-card title="À savoir avant de préparer la fusion" icon="heroicon-o-information-circle">
                <ul class="list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                    <li>La fiche source est archivée et reliée à la fiche conservée : cette opération est irréversible.</li>
                    <li>Les documents et conditions commerciales restent rattachés à la fiche source archivée ; ils ne sont pas transférés automatiquement.</li>
                    <li>Les journaux d’activité historiques et les informations propres à la source restent sur la fiche source.</li>
                    <li>Aucune modification n’est effectuée depuis cet écran de comparaison.</li>
                </ul>
            </x-c2me.info-card>
        </div>
    </div>
</x-filament-panels::page>
