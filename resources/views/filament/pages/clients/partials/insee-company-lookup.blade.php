@if ($canUseInseeLookup)
    @php
        $status = $inseeLookup['status'] ?? 'idle';
        $message = $inseeLookup['message'] ?? null;
        $company = $inseeLookup['company'] ?? null;
        $establishments = $inseeLookup['establishments'] ?? [];
        $selectedSiret = $inseeLookup['selected_siret'] ?? null;
        $comparisonRows = $inseeComparisonRows ?? [];
        $pendingReplacements = $inseePendingReplacements ?? [];
        $applicationResult = $inseeApplicationResult ?? null;
        $fieldLabels = $inseeFieldLabels ?? [];

        $administrativeStatuses = [
            'A' => ['label' => 'Actif (A)', 'color' => 'success'],
            'F' => ['label' => 'Fermé (F)', 'color' => 'danger'],
        ];

        $formatAdministrativeStatus = static function (?string $value) use ($administrativeStatuses): string {
            if ($value === null || trim($value) === '') {
                return 'Non renseigné';
            }

            return $administrativeStatuses[$value]['label'] ?? $value;
        };
    @endphp

    <div class="mt-2 space-y-4 rounded-c2me-lg border border-c2me-border bg-c2me-surface-muted p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-sm font-semibold text-c2me-text">Recherche dans le répertoire Sirene de l’INSEE</p>
                <p class="mt-1 text-sm leading-6 text-c2me-text-muted">
                    Lancez une recherche explicite à partir du SIREN saisi. Les informations proposées ne sont jamais appliquées automatiquement au formulaire.
                </p>
            </div>

            <x-filament::button
                type="button"
                wire:click="searchInseeCompany"
                wire:loading.attr="disabled"
                wire:target="searchInseeCompany"
                size="sm"
                color="gray"
                outlined
                icon="heroicon-o-magnifying-glass"
            >
                Rechercher dans l’INSEE
            </x-filament::button>
        </div>

        @if ($status === 'loading')
            <p role="status" class="rounded-c2me-md border border-c2me-border bg-c2me-surface px-3 py-2 text-sm text-c2me-text-muted">
                Recherche en cours dans le répertoire Sirene de l’INSEE…
            </p>
        @elseif (filled($message))
            <p role="status" class="rounded-c2me-md border border-c2me-border bg-c2me-surface px-3 py-2 text-sm text-c2me-text">
                {{ $message }}
            </p>
        @endif

        @if ($status === 'found' && is_array($company))
            <div class="space-y-4">
                <div class="rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold break-words text-c2me-text">Entreprise proposée par l’INSEE</h3>
                            <p class="mt-1 text-sm text-c2me-text-muted">
                                Proposition provenant du répertoire Sirene. Aucune donnée n’est appliquée ni enregistrée automatiquement.
                            </p>
                        </div>
                        <x-c2me.status-badge label="Proposition INSEE" color="info" />
                    </div>

                    <x-c2me.info-grid
                        class="mt-4"
                        :columns="2"
                        empty-value="Non renseigné"
                        :items="[
                            ['label' => 'Raison sociale', 'value' => $company['legal_name'] ?? null],
                            ['label' => 'Nom commercial', 'value' => $company['trade_name'] ?? null],
                            ['label' => 'SIREN', 'value' => $company['siren'] ?? null],
                            ['label' => 'Code APE', 'value' => $company['ape_code'] ?? null],
                            ['label' => 'Code de forme juridique', 'value' => $company['legal_form_code'] ?? null],
                            ['label' => 'Statut administratif de l’unité légale', 'value' => $formatAdministrativeStatus($company['legal_unit_administrative_status'] ?? null)],
                            ['label' => 'Date de création', 'value' => $company['incorporation_date'] ?? null],
                        ]"
                    />
                </div>

                @if ($comparisonRows !== [])
                    <div class="rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="text-base font-semibold text-c2me-text">Informations à reprendre dans le formulaire</h3>
                                <p class="mt-1 text-sm text-c2me-text-muted">
                                    Choisissez la décision pour chaque champ. Aucune valeur n’est appliquée tant que vous ne validez pas, et l’application ne sauvegarde jamais en base de données.
                                </p>
                            </div>
                            <x-c2me.status-badge label="Comparaison INSEE" color="info" />
                        </div>

                        <div class="mt-4 overflow-x-auto">
                            <table class="min-w-full divide-y divide-c2me-border text-left text-sm">
                                <thead>
                                    <tr class="text-xs font-medium uppercase text-c2me-text-subtle">
                                        <th scope="col" class="py-2 pr-4">Champ</th>
                                        <th scope="col" class="py-2 pr-4">Valeur actuelle</th>
                                        <th scope="col" class="py-2 pr-4">Proposition INSEE</th>
                                        <th scope="col" class="py-2">Décision</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-c2me-border">
                                    @foreach ($comparisonRows as $row)
                                        <tr wire:key="insee-comparison-{{ $row['field'] }}">
                                            <th scope="row" class="py-3 pr-4 align-top font-medium text-c2me-text">
                                                {{ $row['label'] }}
                                            </th>
                                            <td class="py-3 pr-4 align-top text-c2me-text">
                                                {{ $row['current'] }}
                                            </td>
                                            <td class="py-3 pr-4 align-top text-c2me-text">
                                                {{ $row['proposed'] }}
                                            </td>
                                            <td class="py-3 align-top">
                                                @if ($row['has_proposal'])
                                                    <label class="sr-only" for="insee-decision-{{ $row['field'] }}">
                                                        Décision pour {{ $row['label'] }}
                                                    </label>
                                                    <select
                                                        id="insee-decision-{{ $row['field'] }}"
                                                        wire:change="setInseeFieldDecision('{{ $row['field'] }}', $event.target.value)"
                                                        wire:loading.attr="disabled"
                                                        wire:target="setInseeFieldDecision"
                                                        class="fi-input w-full min-w-40 rounded-c2me-md border border-c2me-border bg-c2me-surface px-2 py-1 text-sm text-c2me-text"
                                                    >
                                                        <option value="keep" @selected($row['decision'] === 'keep')>Conserver</option>
                                                        <option value="complete_if_empty" @selected($row['decision'] === 'complete_if_empty')>Compléter si vide</option>
                                                        <option value="replace" @selected($row['decision'] === 'replace')>Remplacer</option>
                                                    </select>
                                                @else
                                                    <span class="inline-flex items-center rounded-full border border-c2me-border bg-c2me-surface-muted px-2.5 py-0.5 text-xs font-medium text-c2me-text-muted">
                                                        Proposition absente — conservé
                                                    </span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        @if ($pendingReplacements === [])
                            <div class="mt-4 flex flex-wrap items-center gap-3 border-t border-c2me-border pt-4">
                                <x-filament::button
                                    type="button"
                                    wire:click="applyInseeCompanySuggestion"
                                    wire:loading.attr="disabled"
                                    wire:target="applyInseeCompanySuggestion"
                                    size="sm"
                                    icon="heroicon-o-check"
                                >
                                    Appliquer les informations sélectionnées
                                </x-filament::button>
                                <p class="text-sm text-c2me-text-muted">
                                    Seuls le formulaire est modifié ; aucune donnée n’est enregistrée en base avant l’enregistrement habituel.
                                </p>
                            </div>
                        @else
                            <div
                                role="alert"
                                class="mt-4 space-y-3 rounded-c2me-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
                            >
                                <div>
                                    <p class="font-semibold">Confirmation des remplacements</p>
                                    <p class="mt-1">Les informations suivantes vont être remplacées :</p>
                                </div>

                                <ul class="list-disc space-y-1 pl-5">
                                    @foreach ($pendingReplacements as $replacement)
                                        <li>
                                            {{ $replacement['label'] }} : <strong>{{ $replacement['current'] }}</strong> → <strong>{{ $replacement['proposed'] }}</strong>
                                        </li>
                                    @endforeach
                                </ul>

                                <p>Confirmer l’application de ces modifications ?</p>

                                <div class="flex flex-wrap items-center gap-2">
                                    <x-filament::button
                                        type="button"
                                        wire:click="confirmInseeCompanySuggestionApplication"
                                        wire:loading.attr="disabled"
                                        wire:target="confirmInseeCompanySuggestionApplication"
                                        size="sm"
                                        color="warning"
                                        icon="heroicon-o-check"
                                    >
                                        Confirmer l’application
                                    </x-filament::button>

                                    <x-filament::button
                                        type="button"
                                        wire:click="cancelInseeCompanySuggestionApplication"
                                        wire:loading.attr="disabled"
                                        wire:target="cancelInseeCompanySuggestionApplication"
                                        size="sm"
                                        color="gray"
                                        outlined
                                    >
                                        Annuler
                                    </x-filament::button>
                                </div>
                            </div>
                        @endif
                    </div>
                @endif

                @if (is_array($applicationResult))
                    <div class="rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4">
                        <h3 class="text-base font-semibold text-c2me-text">Résultat de l’application des informations INSEE</h3>

                        <div class="mt-3 space-y-2 text-sm text-c2me-text">
                            <p>
                                <span class="font-medium">Champs appliqués :</span>
                                @if (($applicationResult['applied_fields'] ?? []) === [])
                                    Aucun champ appliqué.
                                @else
                                    {{ collect($applicationResult['applied_fields'])->map(fn (string $field): string => $fieldLabels[$field] ?? $field)->implode(', ') }}
                                @endif
                            </p>

                            <p>
                                <span class="font-medium">Champs conservés :</span>
                                @if (($applicationResult['kept_fields'] ?? []) === [])
                                    Aucun champ conservé.
                                @else
                                    {{ collect($applicationResult['kept_fields'])->map(fn (string $field): string => $fieldLabels[$field] ?? $field)->implode(', ') }}
                                @endif
                            </p>

                            @if (($applicationResult['ignored_fields'] ?? []) !== [])
                                <div>
                                    <span class="font-medium">Champs ignorés :</span>
                                    <ul class="mt-1 list-disc space-y-1 pl-5 text-c2me-text-muted">
                                        @foreach ($applicationResult['ignored_fields'] as $field => $reason)
                                            @php
                                                $reasonLabel = match ($reason) {
                                                    \App\Domains\Clients\Data\InseeSuggestionApplicationResult::REASON_FIELD_NOT_ALLOWED => 'champ non autorisé',
                                                    \App\Domains\Clients\Data\InseeSuggestionApplicationResult::REASON_PROPOSAL_MISSING => 'proposition absente',
                                                    \App\Domains\Clients\Data\InseeSuggestionApplicationResult::REASON_DECISION_INVALID => 'décision invalide',
                                                    default => (string) $reason,
                                                };
                                            @endphp
                                            <li>{{ $fieldLabels[$field] ?? $field }} — {{ $reasonLabel }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

                <div class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold text-c2me-text">Établissements associés</h3>
                            <p class="mt-1 text-sm text-c2me-text-muted">
                                Sélectionnez au besoin un établissement. Cette sélection reste temporaire et ne crée ni établissement ni adresse.
                            </p>
                        </div>

                        @if ($selectedSiret !== null)
                            <x-c2me.status-badge :label="'SIRET sélectionné : '.$selectedSiret" color="success" />
                        @endif
                    </div>

                    @if ($selectedSiret !== null)
                        <p role="status" class="rounded-c2me-md border border-c2me-border bg-c2me-surface px-3 py-2 text-sm text-c2me-text">
                            SIRET de l’établissement sélectionné : <strong>{{ $selectedSiret }}</strong>. La sélection est conservée temporairement et aucune donnée n’est enregistrée.
                        </p>
                    @endif

                    @if ($establishments === [])
                        <x-c2me.empty-state
                            icon="heroicon-o-building-storefront"
                            title="Aucun établissement disponible"
                            description="Aucun établissement associé à ce SIREN n’est affiché. Vous pouvez poursuivre la saisie manuelle."
                        />
                    @else
                        <div class="space-y-3">
                            @foreach ($establishments as $establishment)
                                @php
                                    $establishmentSiret = $establishment['siret'];
                                    $isSelected = $selectedSiret === $establishmentSiret;
                                    $establishmentStatus = $establishment['administrative_status'] ?? null;
                                    $establishmentStatusLabel = $formatAdministrativeStatus($establishmentStatus);
                                    $establishmentStatusColor = $establishmentStatus !== null
                                        ? ($administrativeStatuses[$establishmentStatus]['color'] ?? 'neutral')
                                        : 'neutral';
                                @endphp

                                <article
                                    wire:key="insee-establishment-{{ $establishmentSiret }}"
                                    @class([
                                        'rounded-c2me-lg border p-4 transition',
                                        'border-c2me-600 bg-c2me-50 ring-2 ring-c2me-200' => $isSelected,
                                        'border-c2me-border bg-c2me-surface' => ! $isSelected,
                                    ])
                                    aria-labelledby="insee-establishment-name-{{ $establishmentSiret }}"
                                >
                                    <div class="flex flex-wrap items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <h4 id="insee-establishment-name-{{ $establishmentSiret }}" class="text-sm font-semibold break-words text-c2me-text">
                                                {{ $establishment['name'] ?? 'Établissement sans désignation' }}
                                            </h4>
                                            <p class="mt-1 text-sm text-c2me-text-muted">SIRET {{ $establishmentSiret }}</p>
                                        </div>

                                        <div class="flex flex-wrap items-center gap-2">
                                            @if ($establishment['is_head_office'])
                                                <x-c2me.status-badge label="Siège social" color="primary" />
                                            @endif

                                            <x-c2me.status-badge :label="$establishmentStatusLabel" :color="$establishmentStatusColor" />
                                        </div>
                                    </div>

                                    <x-c2me.info-grid
                                        class="mt-3"
                                        :columns="2"
                                        empty-value="Non renseigné"
                                        :items="[
                                            ['label' => 'SIRET', 'value' => $establishmentSiret],
                                            ['label' => 'Code APE', 'value' => $establishment['ape_code'] ?? null],
                                            ['label' => 'État administratif', 'value' => $establishmentStatusLabel],
                                            ['label' => 'Adresse proposée', 'value' => $establishment['address'] ?? null],
                                        ]"
                                    />

                                    <div class="mt-3">
                                        @if ($isSelected)
                                            <x-c2me.status-badge label="Établissement sélectionné" color="success" />
                                        @else
                                            <x-filament::button
                                                type="button"
                                                wire:click="selectInseeEstablishment('{{ $establishmentSiret }}')"
                                                wire:loading.attr="disabled"
                                                wire:target="selectInseeEstablishment"
                                                size="sm"
                                                color="gray"
                                                outlined
                                                icon="heroicon-o-check-circle"
                                            >
                                                Sélectionner cet établissement
                                            </x-filament::button>
                                        @endif
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        @endif
    </div>
@endif
