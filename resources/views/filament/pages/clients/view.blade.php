<x-filament-panels::page>
    @php
        $tabs = [
            'general' => 'Général',
            'establishments' => 'Établissements',
            'contacts' => 'Contacts',
            'addresses' => 'Adresses',
            'custom_fields' => 'Champs personnalisés',
        ];
        if ($canViewNotes) {
            $tabs['notes'] = 'Notes';
        }
        if ($canViewCommercialConditions) {
            $tabs['commercial_conditions'] = 'Conditions commerciales';
        }
        $tabs['history'] = 'Historique';
        $activeTab = in_array($activeTab, array_keys($tabs), true) ? $activeTab : 'general';
        if ($activeTab === 'contacts' && ! $canViewContacts) {
            $activeTab = 'general';
        }
        if ($activeTab === 'notes' && ! $canViewNotes) {
            $activeTab = 'general';
        }
        if ($activeTab === 'commercial_conditions' && ! $canViewCommercialConditions) {
            $activeTab = 'general';
        }

        $tabIcons = [
            'general' => 'heroicon-o-identification',
            'establishments' => 'heroicon-o-building-office-2',
            'contacts' => 'heroicon-o-user-group',
            'addresses' => 'heroicon-o-map-pin',
            'custom_fields' => 'heroicon-o-adjustments-horizontal',
            'notes' => 'heroicon-o-pencil-square',
            'commercial_conditions' => 'heroicon-o-banknotes',
            'history' => 'heroicon-o-clock',
        ];
        $tabItems = [];
        foreach ($tabs as $key => $label) {
            if ($key === 'contacts' && ! $canViewContacts) {
                continue;
            }

            $tabItems[] = [
                'key' => $key,
                'label' => $label,
                'icon' => $tabIcons[$key] ?? null,
                'active' => $activeTab === $key,
                'wireClick' => "\$set('activeTab', '{$key}')",
            ];
        }

        $company = $client->companyDetails;
        $individual = $client->individualDetails;
        $websiteUrl = \App\Filament\Pages\Clients\ClientDossierPresenter::websiteUrl($company?->website);
        $primaryDirectAddresses = $client->addresses;
        $primaryEstablishmentAddresses = $client->establishments->flatMap(fn ($establishment) => $establishment->addresses);
        $allAddresses = $primaryDirectAddresses->concat($primaryEstablishmentAddresses);
        $primaryAddress = $allAddresses->first(
            fn ($address) => $address->types->contains(fn ($type) => $type->pivot->is_primary),
        );
        $address = $primaryAddress ?? $primaryDirectAddresses->first() ?? $primaryEstablishmentAddresses->first();
    @endphp

    <div class="c2me-client-detail space-y-6">
        <x-c2me.page-tabs :items="$tabItems" label="Onglets du client" />

        @if ($activeTab === 'general')
            <div class="grid gap-6 xl:grid-cols-3">
                <div class="space-y-6 xl:col-span-2">
                    <x-c2me.info-card title="Identification" icon="heroicon-o-identification">
                        @if ($company)
                            <x-c2me.info-grid
                                :columns="2"
                                empty-value="Non renseigné"
                                :items="[
                                    ['label' => 'Référence', 'value' => $client->reference],
                                    ['label' => 'Type de client', 'value' => $typeLabel],
                                    ['label' => 'Raison sociale', 'value' => $company->legal_name],
                                    ['label' => 'Nom commercial', 'value' => $company->trade_name],
                                    ['label' => 'SIREN', 'value' => $company->siren],
                                    ['label' => 'N° de TVA intracommunautaire', 'value' => $company->vat_number],
                                ]"
                            />
                        @elseif ($individual)
                            <x-c2me.info-grid
                                :columns="2"
                                empty-value="Non renseigné"
                                :items="[
                                    ['label' => 'Référence', 'value' => $client->reference],
                                    ['label' => 'Type de client', 'value' => $typeLabel],
                                    ['label' => 'Civilité', 'value' => $individual->title],
                                    ['label' => 'Prénom', 'value' => $individual->first_name],
                                    ['label' => 'Nom', 'value' => $individual->last_name],
                                ]"
                            />
                        @else
                            <x-c2me.info-grid
                                :columns="2"
                                empty-value="Non renseigné"
                                :items="[
                                    ['label' => 'Référence', 'value' => $client->reference],
                                    ['label' => 'Type de client', 'value' => $typeLabel],
                                ]"
                            />
                        @endif
                    </x-c2me.info-card>

                    @if ($company)
                        <x-c2me.info-card title="Informations légales" icon="heroicon-o-building-library">
                            <x-c2me.info-grid
                                :columns="2"
                                empty-value="Non renseigné"
                                :items="[
                                    ['label' => 'Forme juridique', 'value' => $company->legal_form],
                                    ['label' => 'Code APE', 'value' => $company->ape_code],
                                    [
                                        'label' => 'Capital social',
                                        'value' => $company->share_capital
                                            ? number_format((float) $company->share_capital, 2, ',', ' ').' €'
                                            : null,
                                    ],
                                    [
                                        'label' => 'Date de création',
                                        'value' => $company->incorporation_date?->format('d/m/Y'),
                                    ],
                                ]"
                            />

                            <div class="mt-5 border-t border-c2me-border pt-4">
                                <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                    Site internet
                                </p>
                                <p class="mt-1 text-sm leading-6 font-medium break-words text-c2me-text">
                                    @if ($websiteUrl)
                                        <a
                                            href="{{ $websiteUrl }}"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="text-c2me-700 underline decoration-c2me-300 underline-offset-2 hover:text-c2me-800 dark:text-c2me-300 dark:hover:text-c2me-200"
                                        >
                                            {{ $company->website }}
                                        </a>
                                    @elseif (filled($company->website))
                                        {{ $company->website }}
                                    @else
                                        <span class="font-normal text-c2me-text-subtle">Non renseigné</span>
                                    @endif
                                </p>
                            </div>
                        </x-c2me.info-card>
                    @endif
                </div>

                <div class="space-y-6">
                    <x-c2me.info-card title="Coordonnées principales" icon="heroicon-o-phone">
                        @if ($canViewContacts)
                            @php
                                $methods = $client->allContacts->flatMap(fn ($contact) => $contact->methods);
                                $phone = $methods->first(fn ($method) => $method->channel === 'phone' && $method->is_primary)?->value
                                    ?? $methods->firstWhere('channel', 'phone')?->value;
                                $email = $methods->first(fn ($method) => $method->channel === 'email' && $method->is_primary)?->value
                                    ?? $methods->firstWhere('channel', 'email')?->value;
                            @endphp

                            <x-c2me.info-grid
                                :columns="1"
                                empty-value="Non renseigné"
                                :items="[
                                    ['label' => 'Téléphone', 'value' => $phone],
                                    ['label' => 'E-mail', 'value' => $email],
                                ]"
                            />
                        @endif

                        <div @class([
                            'border-t border-c2me-border pt-4',
                            'mt-5' => $canViewContacts,
                        ])>
                            <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                Adresse principale
                            </p>
                            <div class="mt-1 space-y-0.5 text-sm leading-6 font-medium text-c2me-text">
                                @if ($address)
                                    @foreach (\App\Filament\Pages\Clients\ClientDossierPresenter::addressLines($address) as $line)
                                        <div class="break-words">{{ $line }}</div>
                                    @endforeach
                                @else
                                    <span class="font-normal text-c2me-text-subtle">Non renseignée</span>
                                @endif
                            </div>
                        </div>
                    </x-c2me.info-card>
                </div>
            </div>
        @elseif ($activeTab === 'establishments')
            <div class="space-y-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    @include('filament.pages.clients.partials.archive-state-filter', [
                        'state' => $establishmentsState,
                        'property' => 'establishmentsState',
                        'canViewArchives' => $canViewArchives,
                    ])

                    @if ($canUpdateClient && $client->type === 'company')
                        <x-filament::button
                            size="sm"
                            icon="heroicon-o-plus"
                            wire:click="mountAction('createEstablishment')"
                        >
                            Ajouter un établissement
                        </x-filament::button>
                    @endif
                </div>

                @forelse ($establishments as $establishment)
                    <article
                        wire:key="client-establishment-{{ $establishment->getKey() }}"
                        class="rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4 shadow-c2me-xs sm:p-5"
                    >
                        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                            <div class="min-w-0 space-y-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-base font-semibold break-words text-c2me-text">
                                        {{ $establishment->name ?: 'Établissement sans nom' }}
                                    </h3>

                                    @if ($establishment->is_head_office)
                                        <x-c2me.status-badge label="Siège social" color="success" />
                                    @endif

                                    @if ($establishment->archived_at !== null)
                                        <x-c2me.status-badge label="Archivé" color="warning" />
                                    @endif
                                </div>

                                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                                    <div>
                                        <dt class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                            SIRET
                                        </dt>
                                        <dd class="mt-1 font-medium break-words text-c2me-text">
                                            {{ $establishment->siret ?: 'Non renseigné' }}
                                        </dd>
                                    </div>

                                    @if ($establishment->archived_at !== null)
                                        <div>
                                            <dt class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                                Archivage
                                            </dt>
                                            <dd class="mt-1 font-medium text-c2me-text">
                                                {{ $establishment->archived_at->format('d/m/Y H:i') }}
                                            </dd>
                                        </div>
                                    @endif
                                </dl>

                                @if ($establishment->addresses->isNotEmpty())
                                    <div class="space-y-2 border-t border-c2me-border pt-3">
                                        <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                            Adresses
                                        </p>

                                        <ul class="space-y-2">
                                            @foreach ($establishment->addresses as $establishmentAddress)
                                                <li class="space-y-1 text-sm leading-6 text-c2me-text-muted">
                                                    <div class="break-words text-c2me-text">
                                                        {{ implode(', ', \App\Filament\Pages\Clients\ClientDossierPresenter::addressLines($establishmentAddress)) }}
                                                    </div>

                                                    @if ($establishmentAddress->types->isNotEmpty())
                                                        <div class="flex flex-wrap items-center gap-2">
                                                            @foreach ($establishmentAddress->types as $type)
                                                                <x-c2me.status-badge
                                                                    :label="$type->name.($type->pivot->is_primary ? ' · Principale' : '')"
                                                                    :color="$type->pivot->is_primary ? 'success' : 'neutral'"
                                                                />
                                                            @endforeach
                                                        </div>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                            </div>

                            <x-c2me.action-group align="end" class="shrink-0">
                                @if ($this->canEditEstablishment($establishment))
                                    <x-filament::button
                                        size="sm"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-pencil-square"
                                        wire:click="mountAction('editEstablishment', { establishment: {{ $establishment->getKey() }} })"
                                    >
                                        Modifier
                                    </x-filament::button>
                                @endif

                                @if ($this->canArchiveEstablishment($establishment))
                                    <x-filament::button
                                        size="sm"
                                        color="danger"
                                        outlined
                                        icon="heroicon-o-archive-box"
                                        wire:click="mountAction('archiveEstablishment', { establishment: {{ $establishment->getKey() }} })"
                                    >
                                        Archiver
                                    </x-filament::button>
                                @endif

                                @if ($this->canRestoreEstablishment($establishment))
                                    <x-filament::button
                                        size="sm"
                                        color="success"
                                        outlined
                                        icon="heroicon-o-arrow-uturn-left"
                                        wire:click="mountAction('restoreEstablishment', { establishment: {{ $establishment->getKey() }} })"
                                    >
                                        Restaurer
                                    </x-filament::button>
                                @endif
                            </x-c2me.action-group>
                        </div>
                    </article>
                @empty
                    <x-c2me.empty-state
                        icon="heroicon-o-building-office-2"
                        title="Aucun établissement"
                        description="Aucun établissement renseigné pour ce client."
                    />
                @endforelse
            </div>
        @elseif ($activeTab === 'contacts' && $canViewContacts)
            <div class="space-y-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    @include('filament.pages.clients.partials.archive-state-filter', [
                        'state' => $contactsState,
                        'property' => 'contactsState',
                        'canViewArchives' => $canViewArchives,
                    ])

                    @if ($canCreateContact)
                        <x-filament::button
                            size="sm"
                            icon="heroicon-o-plus"
                            wire:click="mountAction('createContact')"
                        >
                            Ajouter un contact
                        </x-filament::button>
                    @endif
                </div>

                @forelse ($contacts as $contact)
                    <article
                        wire:key="client-contact-{{ $contact->getKey() }}"
                        class="rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4 shadow-c2me-xs sm:p-5"
                    >
                        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                            <div class="min-w-0 space-y-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-base font-semibold break-words text-c2me-text">
                                        {{ \App\Filament\Pages\Clients\ClientDossierPresenter::contactDisplayName($contact) }}
                                    </h3>

                                    @if ($contact->is_primary)
                                        <x-c2me.status-badge label="Principal" color="success" />
                                    @endif

                                    @if ($contact->archived_at !== null)
                                        <x-c2me.status-badge label="Archivé" color="warning" />
                                    @endif
                                </div>

                                @if (filled($contact->job_title))
                                    <p class="text-sm text-c2me-text-muted">{{ $contact->job_title }}</p>
                                @endif

                                @if ($contact->establishment)
                                    <div class="flex flex-wrap items-center gap-2 text-sm text-c2me-text-muted">
                                        <span class="font-medium text-c2me-text">
                                            {{ $contact->establishment->name ?: 'Établissement' }}
                                        </span>

                                        @if ($contact->establishment->archived_at !== null)
                                            <x-c2me.status-badge label="Établissement archivé" color="warning" />
                                        @endif
                                    </div>
                                @endif

                                @if ($contact->archived_at !== null)
                                    <p class="text-xs text-c2me-text-subtle">
                                        Archivé le {{ $contact->archived_at->format('d/m/Y H:i') }}
                                    </p>
                                @endif

                                @if ($contact->methods->isNotEmpty())
                                    <div class="space-y-2 border-t border-c2me-border pt-3">
                                        <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                            Moyens de communication
                                        </p>

                                        <ul class="grid gap-2 sm:grid-cols-2">
                                            @foreach ($contact->methods as $method)
                                                @php
                                                    $methodUrl = \App\Filament\Pages\Clients\ClientDossierPresenter::contactMethodUrl($method);
                                                @endphp

                                                <li class="flex flex-wrap items-baseline gap-x-2 text-sm">
                                                    <span class="text-c2me-text-subtle">
                                                        {{ \App\Filament\Pages\Clients\ClientDossierPresenter::contactMethodLabel((string) $method->channel) }} :
                                                    </span>

                                                    @if ($methodUrl)
                                                        <a
                                                            href="{{ $methodUrl }}"
                                                            class="font-medium break-all text-c2me-700 underline decoration-c2me-300 underline-offset-2 hover:text-c2me-800 dark:text-c2me-300 dark:hover:text-c2me-200"
                                                        >
                                                            {{ $method->value }}
                                                        </a>
                                                    @else
                                                        <span class="font-medium break-all text-c2me-text">
                                                            {{ $method->value }}
                                                        </span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif

                                @if ($contact->functions->isNotEmpty())
                                    <div class="flex flex-wrap items-center gap-2 border-t border-c2me-border pt-3">
                                        @foreach ($contact->functions as $function)
                                            <x-c2me.status-badge :label="$function->name" color="neutral" />
                                        @endforeach
                                    </div>
                                @endif
                            </div>

                            <x-c2me.action-group align="end" class="shrink-0">
                                @if ($this->canEditContact($contact))
                                    <x-filament::button
                                        size="sm"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-pencil-square"
                                        wire:click="mountAction('editContact', { contact: {{ $contact->getKey() }} })"
                                    >
                                        Modifier
                                    </x-filament::button>
                                @endif

                                @if ($this->canArchiveContact($contact))
                                    <x-filament::button
                                        size="sm"
                                        color="danger"
                                        outlined
                                        icon="heroicon-o-archive-box"
                                        wire:click="mountAction('archiveContact', { contact: {{ $contact->getKey() }} })"
                                    >
                                        Archiver
                                    </x-filament::button>
                                @endif

                                @if ($this->canRestoreContact($contact))
                                    <x-filament::button
                                        size="sm"
                                        color="success"
                                        outlined
                                        icon="heroicon-o-arrow-uturn-left"
                                        wire:click="mountAction('restoreContact', { contact: {{ $contact->getKey() }} })"
                                    >
                                        Restaurer
                                    </x-filament::button>
                                @endif
                            </x-c2me.action-group>
                        </div>
                    </article>
                @empty
                    <x-c2me.empty-state
                        icon="heroicon-o-user-group"
                        title="Aucun contact"
                        description="Aucun contact renseigné pour ce client."
                    />
                @endforelse
            </div>
        @elseif ($activeTab === 'addresses')
            <div class="space-y-6">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    @include('filament.pages.clients.partials.archive-state-filter', [
                        'state' => $addressesState,
                        'property' => 'addressesState',
                        'canViewArchives' => $canViewArchives,
                    ])

                    @if ($canUpdateClient)
                        <x-filament::button
                            size="sm"
                            icon="heroicon-o-plus"
                            wire:click="mountAction('createAddress')"
                        >
                            Ajouter une adresse
                        </x-filament::button>
                    @endif
                </div>

                <div class="space-y-4">
                    <h3 class="text-base font-semibold text-c2me-text">Adresses du client</h3>

                    @forelse ($directAddresses as $address)
                        @include('filament.pages.clients.partials.address-card', [
                            'address' => $address,
                            'showEstablishment' => false,
                        ])
                    @empty
                        <x-c2me.empty-state
                            icon="heroicon-o-map-pin"
                            title="Aucune adresse"
                            description="Aucune adresse directement rattachée au client."
                        />
                    @endforelse
                </div>

                @if ($establishmentAddresses->isNotEmpty())
                    <div class="space-y-4">
                        <h3 class="text-base font-semibold text-c2me-text">Adresses des établissements</h3>

                        @foreach ($establishmentAddresses as $address)
                            @include('filament.pages.clients.partials.address-card', [
                                'address' => $address,
                                'showEstablishment' => true,
                            ])
                        @endforeach
                    </div>
                @endif
            </div>
        @elseif ($activeTab === 'custom_fields')
            @if ($customFields === [])
                <x-c2me.empty-state
                    icon="heroicon-o-adjustments-horizontal"
                    title="Aucun champ personnalisé"
                    description="Aucun champ personnalisé défini pour ce client."
                />
            @else
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($customFields as $field)
                        <article
                            wire:key="client-custom-field-{{ $field['definition']->getKey() }}"
                            class="flex min-w-0 flex-col rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4 shadow-c2me-xs sm:p-5"
                        >
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <h3 class="text-sm font-semibold break-words text-c2me-text">
                                        {{ $field['label'] }}

                                        @if ($field['is_required'])
                                            <span class="text-rose-600 dark:text-rose-400" aria-label="Champ obligatoire">*</span>
                                        @endif
                                    </h3>

                                    @if (filled($field['description']))
                                        <p class="mt-1 text-xs leading-5 text-c2me-text-muted">
                                            {{ $field['description'] }}
                                        </p>
                                    @endif
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <x-c2me.status-badge :label="$field['type_label']" color="neutral" />

                                    @if ($field['is_historical'])
                                        <x-c2me.status-badge label="Historique" color="warning" />
                                    @endif
                                </div>
                            </div>

                            <div class="mt-3 border-t border-c2me-border pt-3">
                                <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                    Valeur
                                </p>
                                <p class="mt-1 text-sm leading-6 font-medium break-words whitespace-pre-line text-c2me-text">
                                    @if ($field['url'])
                                        <a
                                            href="{{ $field['url'] }}"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="text-c2me-700 underline decoration-c2me-300 underline-offset-2 hover:text-c2me-800 dark:text-c2me-300 dark:hover:text-c2me-200"
                                        >{{ $field['display_value'] }}</a>
                                    @else
                                        {{ $field['display_value'] }}
                                    @endif
                                </p>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        @elseif ($activeTab === 'commercial_conditions' && $canViewCommercialConditions)
            @if ($commercialConditions === null)
                <x-c2me.empty-state
                    icon="heroicon-o-banknotes"
                    title="Aucune condition commerciale"
                    description="Aucune condition commerciale n’a encore été définie pour ce client. Les conditions de règlement, de facturation et les remises pourront être définies ici."
                >
                    @if ($canCreateCommercialCondition)
                        <x-slot:action>
                            <x-filament::button
                                size="sm"
                                icon="heroicon-o-plus"
                                wire:click="mountAction('createCommercialCondition')"
                            >
                                Définir les conditions commerciales
                            </x-filament::button>
                        </x-slot:action>
                    @endif
                </x-c2me.empty-state>
            @else
                @php
                    $billingAddress = $commercialConditions['billing_address'];
                @endphp

                <div class="space-y-4">
                    @if ($canUpdateCommercialCondition)
                        <div class="flex justify-end">
                            <x-filament::button
                                size="sm"
                                color="gray"
                                outlined
                                icon="heroicon-o-pencil-square"
                                wire:click="mountAction('updateCommercialCondition')"
                            >
                                Modifier les conditions
                            </x-filament::button>
                        </div>
                    @endif

                    <div class="grid gap-6 lg:grid-cols-2">
                        <x-c2me.info-card title="Règlement" icon="heroicon-o-credit-card">
                            <x-c2me.info-grid
                                :columns="1"
                                empty-value="Non renseigné"
                                :items="[
                                    ['label' => 'Délai de paiement', 'value' => $commercialConditions['payment_term_days']],
                                    ['label' => 'Mode de calcul de l’échéance', 'value' => $commercialConditions['payment_due_rule']],
                                    ['label' => 'Mode de paiement', 'value' => \App\Filament\Pages\Clients\ClientDossierPresenter::paymentMethodLabel($commercialConditions['payment_method'])],
                                ]"
                            />
                        </x-c2me.info-card>

                        <x-c2me.info-card title="Adresse de facturation" icon="heroicon-o-map-pin">
                            @if ($billingAddress)
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="text-sm font-semibold break-words text-c2me-text">
                                        {{ $billingAddress->label ?: 'Adresse de facturation' }}
                                    </p>

                                    @if ($commercialConditions['billing_address_archived'])
                                        <x-c2me.status-badge label="Archivée" color="warning" />
                                    @elseif ($commercialConditions['billing_address_establishment_archived'])
                                        <x-c2me.status-badge label="Établissement archivé" color="warning" />
                                    @endif
                                </div>

                                <div class="mt-2 space-y-0.5 text-sm leading-6 text-c2me-text">
                                    @foreach (\App\Filament\Pages\Clients\ClientDossierPresenter::addressLines($billingAddress) as $line)
                                        <div class="break-words">{{ $line }}</div>
                                    @endforeach
                                </div>
                            @elseif ($commercialConditions['billing_address_missing'])
                                <p class="text-sm leading-6 text-c2me-text-muted">
                                    Adresse de facturation indisponible.
                                </p>
                            @else
                                <p class="text-sm leading-6 text-c2me-text-muted">Non renseignée.</p>
                            @endif
                        </x-c2me.info-card>

                        <x-c2me.info-card title="Pénalités et indemnités" icon="heroicon-o-exclamation-triangle">
                            <x-c2me.info-grid
                                :columns="1"
                                empty-value="Non renseigné"
                                :items="[
                                    ['label' => 'Taux des pénalités de retard', 'value' => $commercialConditions['late_payment_penalty_rate']],
                                    ['label' => 'Indemnité forfaitaire de recouvrement', 'value' => $commercialConditions['recovery_fee_amount']],
                                ]"
                            />
                        </x-c2me.info-card>

                        <x-c2me.info-card title="Remises et conditions tarifaires" icon="heroicon-o-tag">
                            <x-c2me.info-grid
                                :columns="1"
                                empty-value="Non renseignée"
                                :items="[
                                    ['label' => 'Type de remise', 'value' => $commercialConditions['discount_type']],
                                    ['label' => 'Valeur de la remise', 'value' => $commercialConditions['discount_value'] ?? 'Non renseignée'],
                                    ['label' => 'Catégorie tarifaire', 'value' => $commercialConditions['pricing_category']],
                                ]"
                            />
                        </x-c2me.info-card>

                        <x-c2me.info-card title="Devise" icon="heroicon-o-currency-euro">
                            <x-c2me.info-grid
                                :columns="1"
                                empty-value="Non renseigné"
                                :items="[
                                    ['label' => 'Devise de facturation', 'value' => $commercialConditions['currency']],
                                ]"
                            />
                        </x-c2me.info-card>

                        <x-c2me.info-card title="Notes de facturation" icon="heroicon-o-document-text">
                            @if (filled($commercialConditions['billing_notes']))
                                <p class="leading-6 break-words whitespace-pre-line text-c2me-text">
                                    {{ $commercialConditions['billing_notes'] }}
                                </p>
                            @else
                                <p class="leading-6 text-c2me-text-muted">Non renseignées.</p>
                            @endif
                        </x-c2me.info-card>

                        <x-c2me.info-card title="Notes commerciales" icon="heroicon-o-chat-bubble-left-right" class="lg:col-span-2">
                            @if (filled($commercialConditions['commercial_notes']))
                                <p class="leading-6 break-words whitespace-pre-line text-c2me-text">
                                    {{ $commercialConditions['commercial_notes'] }}
                                </p>
                            @else
                                <p class="leading-6 text-c2me-text-muted">Non renseignées.</p>
                            @endif
                        </x-c2me.info-card>
                    </div>
                </div>
            @endif
        @elseif ($activeTab === 'notes')
            <div class="space-y-4">
                @if ($canUpdateClient && $canViewNotes)
                    <div class="flex justify-end">
                        <x-filament::button
                            size="sm"
                            icon="heroicon-o-plus"
                            wire:click="mountAction('addNote')"
                        >
                            Ajouter une note
                        </x-filament::button>
                    </div>
                @endif

                @forelse ($notes as $note)
                    <article
                        wire:key="client-note-{{ $note->getKey() }}"
                        class="rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4 shadow-c2me-xs sm:p-5"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-c2me-text-subtle">
                            <span class="font-medium text-c2me-text-muted">
                                {{ $note->user?->name ?: 'Utilisateur inconnu' }}
                            </span>
                            <span>{{ $note->noted_at?->format('d/m/Y H:i') }}</span>
                        </div>

                        <p class="mt-3 text-sm leading-6 break-words whitespace-pre-line text-c2me-text">
                            {{ $note->content }}
                        </p>
                    </article>
                @empty
                    <x-c2me.empty-state
                        icon="heroicon-o-pencil-square"
                        title="Aucune note"
                        description="Aucune note renseignée."
                    />
                @endforelse
            </div>
        @elseif ($activeTab === 'history')
            <div class="mb-4 rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4 shadow-c2me-xs sm:p-5">
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <div class="min-w-0">
                        <label for="history-category" class="block text-xs font-medium tracking-wide text-c2me-text-muted uppercase">
                            Catégorie
                        </label>
                        <select
                            id="history-category"
                            wire:model.live="historyCategory"
                            class="mt-1 w-full rounded-c2me-md border border-c2me-border-strong bg-c2me-surface px-3 py-2 text-sm text-c2me-text shadow-c2me-xs focus:border-c2me-focus focus:ring-2 focus:ring-c2me-focus focus:outline-none dark:bg-c2me-surface-subtle dark:text-c2me-text"
                        >
                            @foreach (\App\Domains\Clients\Data\ClientActivityTimelineCategory::options() as $value => $label)
                                <option value="{{ $value }}" @selected($historyCategory === (string) $value)>
                                    {{ $label }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="min-w-0">
                        <label for="history-from" class="block text-xs font-medium tracking-wide text-c2me-text-muted uppercase">
                            Date de début
                        </label>
                        <input
                            id="history-from"
                            type="date"
                            wire:model.live="historyFrom"
                            class="mt-1 w-full rounded-c2me-md border border-c2me-border-strong bg-c2me-surface px-3 py-2 text-sm text-c2me-text shadow-c2me-xs focus:border-c2me-focus focus:ring-2 focus:ring-c2me-focus focus:outline-none dark:bg-c2me-surface-subtle dark:text-c2me-text"
                        >
                    </div>

                    <div class="min-w-0">
                        <label for="history-to" class="block text-xs font-medium tracking-wide text-c2me-text-muted uppercase">
                            Date de fin
                        </label>
                        <input
                            id="history-to"
                            type="date"
                            wire:model.live="historyTo"
                            class="mt-1 w-full rounded-c2me-md border border-c2me-border-strong bg-c2me-surface px-3 py-2 text-sm text-c2me-text shadow-c2me-xs focus:border-c2me-focus focus:ring-2 focus:ring-c2me-focus focus:outline-none dark:bg-c2me-surface-subtle dark:text-c2me-text"
                        >
                    </div>

                    <div class="flex items-end">
                        <x-filament::button
                            size="sm"
                            color="gray"
                            outlined
                            icon="heroicon-o-x-mark"
                            wire:click="resetHistoryFilters"
                        >
                            Réinitialiser les filtres
                        </x-filament::button>
                    </div>
                </div>
            </div>

            @if ($canCreateInteraction)
                <div class="mb-4 flex justify-end">
                    <x-filament::button
                        size="sm"
                        icon="heroicon-o-plus"
                        wire:click="mountAction('createInteraction')"
                    >
                        Ajouter une interaction
                    </x-filament::button>
                </div>
            @endif

            @if ($historyFilterError !== null)
                <x-c2me.empty-state
                    icon="heroicon-o-exclamation-triangle"
                    title="Filtres invalides"
                    :description="$historyFilterError"
                />
            @elseif ($historyPaginator !== null && $historyPaginator->total() === 0)
                <x-c2me.empty-state
                    icon="heroicon-o-clock"
                    title="Aucun événement"
                    :description="$hasHistoryFilters ? 'Aucun événement ne correspond aux filtres sélectionnés.' : 'Aucun événement enregistré.'"
                />
            @elseif ($historyPaginator !== null && count($historyPaginator->items()) === 0)
                <x-c2me.empty-state
                    icon="heroicon-o-exclamation-circle"
                    title="Page indisponible"
                    description="Cette page de l’historique ne contient aucun événement."
                >
                    <x-slot:action>
                        <x-filament::button
                            size="sm"
                            icon="heroicon-o-arrow-uturn-left"
                            wire:click="gotoPage({{ $historyPaginator->lastPage() }}, '{{ $historyPaginator->getPageName() }}')"
                        >
                            Revenir à la dernière page
                        </x-filament::button>
                    </x-slot:action>
                </x-c2me.empty-state>
            @else
                <div class="space-y-6">
                    @foreach ($historyGroups as $group)
                        <section wire:key="client-history-day-{{ $group['date_key'] }}" class="space-y-3">
                            <h3 class="text-xs font-semibold tracking-[0.12em] text-c2me-text-subtle uppercase">
                                {{ $group['date_label'] }}
                            </h3>

                            <div class="space-y-3">
                                @foreach ($group['entries'] as $entry)
                                    <article
                                        wire:key="client-history-{{ $entry['id'] }}"
                                        class="rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4 shadow-c2me-xs sm:p-5"
                                    >
                                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                            <div class="min-w-0 space-y-2">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <x-c2me.status-badge
                                                        :label="$entry['category_label']"
                                                        :color="$entry['category_color']"
                                                        :icon="$entry['icon']"
                                                    />

                                                    <h4 class="text-sm font-semibold break-words text-c2me-text">
                                                        {{ $entry['action_label'] }}
                                                    </h4>

                                                    @if (filled($entry['subject_label']))
                                                        <span class="text-sm break-words text-c2me-text-muted">
                                                            {{ $entry['subject_label'] }}
                                                        </span>
                                                    @endif
                                                </div>

                                                <p class="text-xs text-c2me-text-subtle">
                                                    Par {{ $entry['actor_label'] }}
                                                </p>
                                            </div>

                                            <p class="shrink-0 text-xs text-c2me-text-subtle">
                                                {{ $entry['occurred_at_label'] }}
                                            </p>
                                        </div>

                                        @if ($entry['is_note'])
                                            <p class="mt-3 text-sm leading-6 break-words whitespace-pre-line text-c2me-text">
                                                {{ $entry['content'] }}
                                            </p>

                                            @if (filled($entry['created_at_label']))
                                                <p class="mt-2 text-xs text-c2me-text-subtle">
                                                    {{ $entry['created_at_label'] }}
                                                </p>
                                            @endif
                                        @elseif ($entry['is_interaction'])
                                            @if (filled($entry['content']))
                                                <p class="mt-3 text-sm leading-6 break-words whitespace-pre-line text-c2me-text">
                                                    {{ $entry['content'] }}
                                                </p>
                                            @endif

                                            @if (filled($entry['contact_label']))
                                                <p class="mt-2 text-xs text-c2me-text-subtle">
                                                    Contact : {{ $entry['contact_label'] }}
                                                </p>
                                            @endif
                                        @else
                                            @if (filled($entry['summary']))
                                                <p class="mt-3 text-sm leading-6 text-c2me-text-muted">
                                                    {{ $entry['summary'] }}
                                                </p>
                                            @endif

                                            @if ($entry['changes'] !== [])
                                                <dl class="mt-3 divide-y divide-c2me-border overflow-hidden rounded-c2me-md border border-c2me-border bg-c2me-surface-muted">
                                                    @foreach ($entry['changes'] as $change)
                                                        <div class="flex flex-col gap-1 px-3 py-2 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                                                            <dt class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                                                                {{ $change['label'] }}
                                                            </dt>
                                                            <dd class="text-sm break-words text-c2me-text">
                                                                @if ($change['is_change'])
                                                                    <span class="text-c2me-text-muted">Avant :</span>
                                                                    <span>{{ $change['before'] ?? 'Non renseigné' }}</span>
                                                                    <span aria-hidden="true" class="mx-1 text-c2me-text-subtle">→</span>
                                                                    <span class="sr-only">Après :</span>
                                                                    <span class="font-medium">{{ $change['after'] ?? 'Non renseigné' }}</span>
                                                                @else
                                                                    <span class="font-medium">{{ $change['after'] ?? 'Non renseigné' }}</span>
                                                                @endif
                                                            </dd>
                                                        </div>
                                                    @endforeach
                                                </dl>
                                            @endif
                                        @endif
                                    </article>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>

                @if ($historyPaginator !== null && $historyPaginator->hasPages())
                    <div class="flex justify-center pt-2">
                        <x-filament::pagination :paginator="$historyPaginator" />
                    </div>
                @endif
            @endif
        @endif
    </div>
</x-filament-panels::page>
