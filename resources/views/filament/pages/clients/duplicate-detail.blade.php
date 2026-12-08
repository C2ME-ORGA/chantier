<x-filament-panels::page>
    <div class="space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <div class="text-sm text-gray-500 dark:text-gray-400">Candidat #{{ $candidate['id'] }}</div>
                <h2 class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">Comparaison de doublons</h2>

                <div class="mt-2 flex flex-wrap items-center gap-2">
                    @if ($candidate['show_score'])
                        <x-filament::badge color="info">Score : {{ $candidate['score'] }}</x-filament::badge>
                        <x-filament::badge :color="$candidate['level_color']">Niveau : {{ $candidate['level'] }}</x-filament::badge>
                    @endif
                    <x-filament::badge :color="$candidate['status_color']">Statut : {{ $candidate['status'] }}</x-filament::badge>
                    <x-filament::badge color="gray">Détection : {{ $candidate['detected_at'] }}</x-filament::badge>
                    <x-filament::badge :color="$candidate['historical_fusionability_color']">
                        Fusionabilité historique : {{ $candidate['historical_fusionability'] }}
                    </x-filament::badge>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                @if ($can_merge)
                    <x-filament::button
                        tag="a"
                        href="{{ $merge_url }}"
                        color="primary"
                        icon="heroicon-o-arrows-right-left"
                    >
                        Fusionner ces fiches
                    </x-filament::button>
                @endif

                @if ($can_dismiss)
                    <x-filament::button
                        color="danger"
                        icon="heroicon-o-x-mark"
                        wire:click="mountAction('dismissCandidate')"
                    >
                        Rejeter cette proposition
                    </x-filament::button>
                @endif

                <x-filament::button tag="a" href="{{ $list_url }}" color="gray" outlined icon="heroicon-o-arrow-left">
                    Retour à la liste
                </x-filament::button>
            </div>
        </div>

        @if ($is_merged)
            <div class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">
                {{ $comparison_state['message'] }}
            </div>
        @endif

        <div class="grid gap-6 md:grid-cols-2">
            @foreach (['left' => 'Client A', 'right' => 'Client B'] as $side => $label)
                @php
                    $client = $clients[$side];
                @endphp

                <x-filament::section :heading="$label">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold">{{ $client['reference'] }}</span>
                        <x-filament::badge color="info">{{ $client['type'] }}</x-filament::badge>
                        @if ($client['archived'])
                            <x-filament::badge color="warning">Archivé</x-filament::badge>
                        @endif
                        @if ($client['merged'])
                            <x-filament::badge color="danger">Fusionné</x-filament::badge>
                        @endif
                    </div>

                    <div class="mt-2 text-lg font-medium">{{ $client['display_name'] }}</div>

                    @if ($client['merged'])
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                            Ce client est fusionné@if ($client['merged_into_reference']) vers {{ $client['merged_into_reference'] }}@endif.
                        </p>
                    @endif

                    <dl class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @foreach ($client['details'] as $detail)
                            <div>
                                <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $detail['label'] }}</dt>
                                <dd class="font-medium">{{ $detail['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>

                    @if ($client['url'])
                        <div class="mt-4">
                            <x-filament::button
                                tag="a"
                                href="{{ $client['url'] }}"
                                size="sm"
                                color="gray"
                                outlined
                                icon="heroicon-o-arrow-top-right-on-square"
                            >
                                Ouvrir la fiche
                            </x-filament::button>
                        </div>
                    @endif
                </x-filament::section>
            @endforeach
        </div>

        @if ($is_comparable)
            <x-filament::section heading="Comparaison des champs">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-white/10">
                            <th class="py-2 text-left font-medium">Champ</th>
                            <th class="py-2 text-left font-medium">Client A</th>
                            <th class="py-2 text-left font-medium">Client B</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($fields as $field)
                            <tr class="border-b border-gray-100 align-top last:border-0 dark:border-white/5">
                                <td class="py-3 pr-4">
                                    <div class="font-medium">{{ $field['label'] }}</div>
                                    <x-filament::badge :color="$field['state_color']" class="mt-1">
                                        {{ $field['state_label'] }}
                                    </x-filament::badge>
                                </td>
                                <td class="py-3 pr-4">{{ $field['left'] }}</td>
                                <td class="py-3">{{ $field['right'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="py-3 text-gray-500 dark:text-gray-400">Aucun champ comparable.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </x-filament::section>

            <x-filament::section heading="Établissements">
                @if ($section_states['establishments'])
                    <div class="mb-4">
                        <x-filament::badge :color="$section_states['establishments']['color']">
                            Comparaison : {{ $section_states['establishments']['label'] }}
                        </x-filament::badge>
                    </div>
                @endif

                <div class="grid gap-6 md:grid-cols-2">
                    @foreach (['left' => 'Client A', 'right' => 'Client B'] as $side => $label)
                        <div>
                            <h3 class="font-medium">{{ $label }}</h3>

                            @forelse ($establishments[$side] as $establishment)
                                <div class="mt-3 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                                    <div class="flex flex-wrap items-center gap-2 font-medium">
                                        {{ $establishment['name'] }}
                                        @if ($establishment['archived'])
                                            <x-filament::badge color="warning">Archivé</x-filament::badge>
                                        @endif
                                    </div>
                                    <div class="text-gray-500 dark:text-gray-400">SIRET : {{ $establishment['siret'] }}</div>
                                    <div>{{ $establishment['address'] }}</div>
                                </div>
                            @empty
                                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucun établissement renseigné.</p>
                            @endforelse
                        </div>
                    @endforeach
                </div>
            </x-filament::section>

            <x-filament::section heading="Adresses">
                @if ($section_states['addresses'])
                    <div class="mb-4">
                        <x-filament::badge :color="$section_states['addresses']['color']">
                            Comparaison : {{ $section_states['addresses']['label'] }}
                        </x-filament::badge>
                    </div>
                @endif

                <div class="grid gap-6 md:grid-cols-2">
                    @foreach (['left' => 'Client A', 'right' => 'Client B'] as $side => $label)
                        <div>
                            <h3 class="font-medium">{{ $label }}</h3>

                            @forelse ($addresses[$side] as $address)
                                <div class="mt-3 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                                    <div class="flex flex-wrap items-center gap-2 font-medium">
                                        {{ $address['label'] }}
                                        @if ($address['archived'])
                                            <x-filament::badge color="warning">Archivé</x-filament::badge>
                                        @endif
                                    </div>
                                    <div class="text-gray-500 dark:text-gray-400">{{ $address['types'] }}</div>
                                    <div>{{ $address['address'] }}</div>
                                    <div class="text-gray-500 dark:text-gray-400">{{ $address['owner'] }}</div>
                                </div>
                            @empty
                                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucune adresse renseignée.</p>
                            @endforelse
                        </div>
                    @endforeach
                </div>
            </x-filament::section>

            <x-filament::section heading="Contacts">
                @if (! $contacts['visible'])
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $contacts['message'] }}</p>
                @else
                    @if ($section_states['contacts'])
                        <div class="mb-4">
                            <x-filament::badge :color="$section_states['contacts']['color']">
                                Comparaison : {{ $section_states['contacts']['label'] }}
                            </x-filament::badge>
                        </div>
                    @endif

                    <div class="grid gap-6 md:grid-cols-2">
                        @foreach (['left' => 'Client A', 'right' => 'Client B'] as $side => $label)
                            <div>
                                <h3 class="font-medium">{{ $label }}</h3>

                                @forelse ($contacts[$side] as $contact)
                                    <div class="mt-3 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                                        <div class="flex flex-wrap items-center gap-2 font-medium">
                                            {{ $contact['name'] }}
                                            @if ($contact['archived'])
                                                <x-filament::badge color="warning">Archivé</x-filament::badge>
                                            @endif
                                        </div>

                                        @if ($contact['job_title'])
                                            <div class="text-gray-500 dark:text-gray-400">{{ $contact['job_title'] }}</div>
                                        @endif

                                        <div class="text-gray-500 dark:text-gray-400">{{ $contact['owner'] }}</div>

                                        @foreach ($contact['methods'] as $method)
                                            <div class="mt-1">
                                                {{ $method['channel'] }}@if ($method['type']) ({{ $method['type'] }})@endif : {{ $method['value'] }}
                                            </div>
                                        @endforeach
                                    </div>
                                @empty
                                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucun contact renseigné.</p>
                                @endforelse
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-filament::section>
        @endif

        <x-filament::section heading="Pourquoi ces clients ont-ils été détectés comme doublons ?">
            @if (! $reasons['available'])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $reasons['message'] }}</p>
            @else
                <div class="flex flex-wrap items-center gap-2">
                    <x-filament::badge :color="$reasons['fusionability_color']">
                        Fusionabilité historique : {{ $reasons['fusionability'] }}
                    </x-filament::badge>
                </div>

                @if ($reasons['blocking_reasons'])
                    <div class="mt-4">
                        <h3 class="font-medium">Motifs bloquants</h3>
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                            @foreach ($reasons['blocking_reasons'] as $reason)
                                <li>{{ $reason }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($reasons['explanations'])
                    <div class="mt-4">
                        <h3 class="font-medium">Explications</h3>
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                            @foreach ($reasons['explanations'] as $explanation)
                                <li>{{ $explanation }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="mt-6">
                    <h3 class="font-medium">Signaux conservés</h3>

                    @forelse ($reasons['retained_signals'] as $signal)
                        <div class="mt-2 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">{{ $signal['description'] }}</span>
                                <x-filament::badge color="gray">{{ $signal['category'] }}</x-filament::badge>
                                <x-filament::badge color="info">{{ $signal['strength'] }}</x-filament::badge>
                            </div>
                            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $signal['code'] }}</div>

                            @if ($signal['values'])
                                <dl class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    @foreach ($signal['values'] as $value)
                                        <div>
                                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $value['field'] }}</dt>
                                            <dd>A : {{ $value['left'] }} · B : {{ $value['right'] }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                            @endif
                        </div>
                    @empty
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucun signal conservé.</p>
                    @endforelse
                </div>

                <div class="mt-6">
                    <h3 class="font-medium">Contributions au score</h3>

                    @forelse ($reasons['contributions'] as $contribution)
                        <div class="mt-2 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                            <div class="font-medium">{{ $contribution['family'] }}</div>
                            <div class="text-gray-500 dark:text-gray-400">{{ $contribution['explanation'] }}</div>
                            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                Score retenu : {{ $contribution['score'] }} / plafond {{ $contribution['cap'] }} — brut : {{ $contribution['raw_score'] }}
                            </div>

                            @if ($contribution['included'])
                                <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    Signaux inclus : {{ implode(', ', $contribution['included']) }}
                                </div>
                            @endif

                            @if ($contribution['ignored'])
                                <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    Signaux ignorés : {{ implode(', ', $contribution['ignored']) }}
                                </div>
                            @endif
                        </div>
                    @empty
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucune contribution enregistrée.</p>
                    @endforelse
                </div>

                <div class="mt-6">
                    <h3 class="font-medium">Signaux ignorés</h3>

                    @forelse ($reasons['ignored_signals'] as $signal)
                        <div class="mt-2 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">{{ $signal['description'] }}</span>
                                <x-filament::badge color="gray">{{ $signal['category'] }}</x-filament::badge>
                                <x-filament::badge color="info">{{ $signal['strength'] }}</x-filament::badge>
                            </div>
                            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $signal['code'] }}</div>

                            @if ($signal['values'])
                                <dl class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    @foreach ($signal['values'] as $value)
                                        <div>
                                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $value['field'] }}</dt>
                                            <dd>A : {{ $value['left'] }} · B : {{ $value['right'] }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                            @endif
                        </div>
                    @empty
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucun signal ignoré.</p>
                    @endforelse
                </div>

                <div class="mt-6">
                    <h3 class="font-medium">Incompatibilités historiques</h3>

                    @forelse ($reasons['incompatibilities'] as $incompatibility)
                        <div class="mt-2 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                            <div class="font-medium">{{ $incompatibility['description'] }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $incompatibility['code'] }}</div>

                            @foreach ($incompatibility['values'] as $value)
                                <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    {{ $value['field'] }} : A {{ $value['left'] }} · B {{ $value['right'] }}
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucune incompatibilité historique enregistrée.</p>
                    @endforelse
                </div>
            @endif
        </x-filament::section>

        <x-filament::section heading="Évaluation actuelle">
            <div class="flex flex-wrap items-center gap-2">
                <x-filament::badge :color="$comparison_state['color']">{{ $comparison_state['label'] }}</x-filament::badge>
                <x-filament::badge :color="$candidate['historical_fusionability_color']">
                    Fusionabilité historique : {{ $candidate['historical_fusionability'] }}
                </x-filament::badge>
            </div>

            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ $comparison_state['message'] }}</p>

            <h3 class="mt-4 font-medium">Incompatibilités actuelles</h3>

            @forelse ($current_incompatibilities as $incompatibility)
                <div class="mt-2 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                    <div class="font-medium">{{ $incompatibility['description'] }}</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $incompatibility['code'] }}</div>

                    @foreach ($incompatibility['values'] as $value)
                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ $value['field'] }} : A {{ $value['left'] }} · B {{ $value['right'] }}
                        </div>
                    @endforeach
                </div>
            @empty
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Aucune incompatibilité actuelle identifiée.</p>
            @endforelse

            <p class="mt-4 text-sm text-amber-600 dark:text-amber-400">
                Une comparaison possible ne constitue pas une autorisation de fusion. Aucune fusion n’est disponible dans cette étape.
            </p>
        </x-filament::section>
    </div>
</x-filament-panels::page>
