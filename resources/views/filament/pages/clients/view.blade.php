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
        $company = $client->companyDetails;
        $individual = $client->individualDetails;
        $websiteUrl = null;
        if (is_string($company?->website) && filter_var($company->website, FILTER_VALIDATE_URL)) {
            $websiteScheme = strtolower((string) parse_url($company->website, PHP_URL_SCHEME));
            if (in_array($websiteScheme, ['http', 'https'], true)) {
                $websiteUrl = $company->website;
            }
        }
        $primaryDirectAddresses = $client->addresses;
        $primaryEstablishmentAddresses = $client->establishments->flatMap(fn ($establishment) => $establishment->addresses);
        $allAddresses = $primaryDirectAddresses->concat($primaryEstablishmentAddresses);
        $primaryAddress = $allAddresses->first(
            fn ($address) => $address->types->contains(fn ($type) => $type->pivot->is_primary),
        );
        $address = $primaryAddress ?? $primaryDirectAddresses->first() ?? $primaryEstablishmentAddresses->first();
    @endphp

    <div class="space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <div class="text-sm text-gray-500 dark:text-gray-400">{{ $client->reference }}</div>
                <h2 class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $this->getTitle() }}</h2>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <x-filament::badge color="info">
                        {{ $client->type === 'company' ? 'Entreprise' : 'Particulier' }}
                    </x-filament::badge>

                    @if ($isArchived)
                        <x-filament::badge color="warning">Archivé</x-filament::badge>
                    @endif
                </div>

                @if ($isArchived && $archivedAt)
                    <div class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        Archivé le {{ $archivedAt->format('d/m/Y H:i') }}
                    </div>
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-3">
                @if ($canUpdateClient)
                    <x-filament::button
                        tag="a"
                        href="{{ \App\Filament\Pages\EditClientPage::getUrl(['client' => $client->getKey()]) }}"
                        icon="heroicon-o-pencil-square"
                    >
                        Modifier
                    </x-filament::button>
                @endif

                @if ($canArchiveClient)
                    <x-filament::button
                        color="danger"
                        icon="heroicon-o-archive-box"
                        wire:click="mountAction('archiveClient')"
                    >
                        Archiver
                    </x-filament::button>
                @endif

                @if ($canRestoreClient)
                    <x-filament::button
                        color="success"
                        icon="heroicon-o-arrow-uturn-left"
                        wire:click="mountAction('restoreClient')"
                    >
                        Restaurer
                    </x-filament::button>
                @endif

                @if ($canMergeClient)
                    <x-filament::button
                        tag="a"
                        href="{{ \App\Filament\Pages\ClientMergePage::getUrl(['target' => $client->getKey()]) }}"
                        color="gray"
                        outlined
                        icon="heroicon-o-arrows-right-left"
                    >
                        Fusionner cette fiche
                    </x-filament::button>
                @endif

                <x-filament::button
                    tag="a"
                    href="{{ \App\Filament\Pages\ClientsPage::getUrl() }}"
                    color="gray"
                    outlined
                    icon="heroicon-o-arrow-left"
                >
                    Retour à la liste
                </x-filament::button>
            </div>
        </div>

        <div class="border-b border-gray-200 dark:border-white/10">
            <nav class="-mb-px flex flex-wrap gap-5" aria-label="Onglets client">
                @foreach ($tabs as $key => $label)
                    @if ($key !== 'contacts' || $canViewContacts)
                        <button
                            type="button"
                            wire:click="$set('activeTab', '{{ $key }}')"
                            @class([
                                'whitespace-nowrap border-b-2 px-1 pb-3 text-sm font-medium transition-colors',
                                'border-primary-600 text-primary-600 dark:border-primary-400 dark:text-primary-400' => $activeTab === $key,
                                'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 dark:text-gray-400' => $activeTab !== $key,
                            ])
                            @if ($activeTab === $key) aria-current="page" @endif
                        >
                            {{ $label }}
                        </button>
                    @endif
                @endforeach
            </nav>
        </div>

        @if ($activeTab === 'general')
            <div class="grid gap-6 md:grid-cols-2">
                <x-filament::section heading="Identification">
                    <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div><dt class="text-sm text-gray-500">Référence</dt><dd class="font-medium">{{ $client->reference }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Type</dt><dd class="font-medium">{{ $client->type === 'company' ? 'Entreprise' : 'Particulier' }}</dd></div>
                        @if ($company)
                            <div><dt class="text-sm text-gray-500">Raison sociale</dt><dd class="font-medium">{{ $company->legal_name }}</dd></div>
                            <div><dt class="text-sm text-gray-500">Nom commercial</dt><dd class="font-medium">{{ $company->trade_name ?: '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">SIREN</dt><dd class="font-medium">{{ $company->siren ?: '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">N° TVA</dt><dd class="font-medium">{{ $company->vat_number ?: '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">Forme juridique</dt><dd class="font-medium">{{ $company->legal_form ?: '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">Code APE</dt><dd class="font-medium">{{ $company->ape_code ?: '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">Capital social</dt><dd class="font-medium">{{ $company->share_capital ? number_format((float) $company->share_capital, 2, ',', ' ').' €' : '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">Date de création</dt><dd class="font-medium">{{ $company->incorporation_date?->format('d/m/Y') ?: '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">Site internet</dt><dd class="font-medium">@if ($websiteUrl)<a class="text-primary-600 underline" href="{{ $websiteUrl }}" target="_blank" rel="noopener noreferrer">{{ $company->website }}</a>@elseif ($company->website){{ $company->website }}@else — @endif</dd></div>
                        @elseif ($individual)
                            <div><dt class="text-sm text-gray-500">Civilité</dt><dd class="font-medium">{{ $individual->title ?: '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">Prénom</dt><dd class="font-medium">{{ $individual->first_name }}</dd></div>
                            <div><dt class="text-sm text-gray-500">Nom</dt><dd class="font-medium">{{ $individual->last_name }}</dd></div>
                        @endif
                    </dl>
                </x-filament::section>

                <x-filament::section heading="Coordonnées principales">
                    @php
                        $methods = $canViewContacts ? $client->allContacts->flatMap(fn ($contact) => $contact->methods) : collect();
                        $phone = $methods->first(fn ($method) => $method->channel === 'phone' && $method->is_primary)?->value
                            ?? $methods->firstWhere('channel', 'phone')?->value;
                        $email = $methods->first(fn ($method) => $method->channel === 'email' && $method->is_primary)?->value
                            ?? $methods->firstWhere('channel', 'email')?->value;
                    @endphp
                    <dl class="space-y-4">
                        @if ($canViewContacts)
                            <div><dt class="text-sm text-gray-500">Téléphone</dt><dd class="font-medium">{{ $phone ?: '—' }}</dd></div>
                            <div><dt class="text-sm text-gray-500">E-mail</dt><dd class="font-medium">{{ $email ?: '—' }}</dd></div>
                        @endif
                        <div>
                            <dt class="text-sm text-gray-500">Adresse</dt>
                            <dd class="font-medium">
                                @if ($address)
                                    {{ $address->line_1 }}<br>
                                    @if ($address->line_2){{ $address->line_2 }}<br>@endif
                                    @if ($address->line_3){{ $address->line_3 }}<br>@endif
                                    {{ $address->postal_code }} {{ $address->city }}<br>
                                    {{ $address->country }}
                                @else
                                    —
                                @endif
                            </dd>
                        </div>
                    </dl>
                </x-filament::section>
            </div>
        @elseif ($activeTab === 'establishments')
            <x-filament::section heading="Établissements">
                @include('filament.pages.clients.partials.archive-state-filter', [
                    'state' => $establishmentsState,
                    'property' => 'establishmentsState',
                    'canViewArchives' => $canViewArchives,
                ])

                @if ($canUpdateClient && $client->type === 'company')
                    <div class="mb-4 flex justify-end">
                        <x-filament::button
                            size="sm"
                            icon="heroicon-o-plus"
                            wire:click="mountAction('createEstablishment')"
                        >
                            Ajouter un établissement
                        </x-filament::button>
                    </div>
                @endif

                @forelse ($establishments as $establishment)
                    <div class="border-b border-gray-200 py-4 last:border-0 dark:border-white/10">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <div class="flex flex-wrap items-center gap-2 font-medium">
                                    {{ $establishment->name ?: 'Établissement sans nom' }}
                                    @if ($establishment->is_head_office)<x-filament::badge color="success">Siège social</x-filament::badge>@endif
                                    @if ($establishment->archived_at !== null)
                                        <x-filament::badge color="warning">Archivé</x-filament::badge>
                                    @endif
                                </div>
                                <div class="mt-1 text-sm text-gray-500">SIRET : {{ $establishment->siret ?: '—' }}</div>
                                @if ($establishment->archived_at !== null)
                                    <div class="text-sm text-gray-500">Archivé le {{ $establishment->archived_at->format('d/m/Y H:i') }}</div>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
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
                            </div>
                        </div>

                        @foreach ($establishment->addresses as $address)
                            <div class="mt-2 text-sm">
                                {{ $address->line_1 }}, {{ $address->postal_code }} {{ $address->city }} — {{ $address->country }}
                                @foreach ($address->types as $type)
                                    <span class="text-gray-500">({{ $type->name }}{{ $type->pivot->is_primary ? ', principale' : '' }})</span>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                @empty
                    <p class="text-sm text-gray-500">Aucun établissement renseigné.</p>
                @endforelse
            </x-filament::section>
        @elseif ($activeTab === 'contacts' && $canViewContacts)
            <x-filament::section heading="Contacts">
                @include('filament.pages.clients.partials.archive-state-filter', [
                    'state' => $contactsState,
                    'property' => 'contactsState',
                    'canViewArchives' => $canViewArchives,
                ])

                @if ($canCreateContact)
                    <div class="mb-4 flex justify-end">
                        <x-filament::button
                            size="sm"
                            icon="heroicon-o-plus"
                            wire:click="mountAction('createContact')"
                        >
                            Ajouter un contact
                        </x-filament::button>
                    </div>
                @endif

                @forelse ($contacts as $contact)
                    <div class="border-b border-gray-200 py-4 last:border-0 dark:border-white/10">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div class="font-medium">
                                    {{ trim(($contact->title ? $contact->title.' ' : '').($contact->first_name ? $contact->first_name.' ' : '').$contact->last_name) }}
                                    @if ($contact->is_primary)<x-filament::badge color="success">Principal</x-filament::badge>@endif
                                    @if ($contact->archived_at !== null)
                                        <x-filament::badge color="warning">Archivé</x-filament::badge>
                                    @endif
                                </div>
                                @if ($contact->job_title)<div class="text-sm text-gray-500">{{ $contact->job_title }}</div>@endif
                                @if ($contact->establishment)
                                    <div class="text-sm text-gray-500">
                                        {{ $contact->establishment->name ?: 'Établissement' }}
                                        @if ($contact->establishment->archived_at !== null)
                                            <x-filament::badge color="warning">Établissement archivé</x-filament::badge>
                                        @endif
                                    </div>
                                @endif
                                @if ($contact->archived_at !== null)
                                    <div class="text-sm text-gray-500">Archivé le {{ $contact->archived_at->format('d/m/Y H:i') }}</div>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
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
                            </div>
                        </div>

                        <div class="mt-2 flex flex-wrap gap-4 text-sm">
                            @foreach ($contact->methods as $method)
                                <span>{{ $method->channel === 'email' ? 'E-mail' : ($method->channel === 'phone' ? 'Téléphone' : ucfirst($method->channel)) }} : {{ $method->value }}</span>
                            @endforeach
                        </div>
                        @if ($contact->functions->isNotEmpty())
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach ($contact->functions as $function)
                                    <x-filament::badge>{{ $function->name }}</x-filament::badge>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-gray-500">Aucun contact renseigné.</p>
                @endforelse
            </x-filament::section>
        @elseif ($activeTab === 'addresses')
            <x-filament::section heading="Adresses du client">
                @include('filament.pages.clients.partials.archive-state-filter', [
                    'state' => $addressesState,
                    'property' => 'addressesState',
                    'canViewArchives' => $canViewArchives,
                ])

                @if ($canUpdateClient)
                    <div class="mb-4 flex justify-end">
                        <x-filament::button
                            size="sm"
                            icon="heroicon-o-plus"
                            wire:click="mountAction('createAddress')"
                        >
                            Ajouter une adresse
                        </x-filament::button>
                    </div>
                @endif

                @forelse ($directAddresses as $address)
                    <div class="border-b border-gray-200 py-4 last:border-0 dark:border-white/10">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div class="font-medium">
                                    {{ $address->label ?: 'Adresse' }}
                                    @if ($address->archived_at !== null)
                                        <x-filament::badge color="warning">Archivé</x-filament::badge>
                                    @endif
                                </div>
                                <div class="text-sm">{{ $address->line_1 }}</div>
                                @if ($address->line_2)<div class="text-sm">{{ $address->line_2 }}</div>@endif
                                @if ($address->line_3)<div class="text-sm">{{ $address->line_3 }}</div>@endif
                                <div class="text-sm">{{ $address->postal_code }} {{ $address->city }} — {{ $address->country }}</div>
                                @if ($address->archived_at !== null)
                                    <div class="text-sm text-gray-500">Archivé le {{ $address->archived_at->format('d/m/Y H:i') }}</div>
                                @endif
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @foreach ($address->types as $type)
                                        <x-filament::badge color="{{ $type->pivot->is_primary ? 'success' : 'gray' }}">
                                            {{ $type->name }}{{ $type->pivot->is_primary ? ' · Principale' : '' }}
                                        </x-filament::badge>
                                    @endforeach
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                                @if ($this->canEditAddress($address))
                                    <x-filament::button
                                        size="sm"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-pencil-square"
                                        wire:click="mountAction('editAddress', { address: {{ $address->getKey() }} })"
                                    >
                                        Modifier
                                    </x-filament::button>
                                @endif

                                @if ($this->canArchiveAddress($address))
                                    <x-filament::button
                                        size="sm"
                                        color="danger"
                                        outlined
                                        icon="heroicon-o-archive-box"
                                        wire:click="mountAction('archiveAddress', { address: {{ $address->getKey() }} })"
                                    >
                                        Archiver
                                    </x-filament::button>
                                @endif

                                @if ($this->canRestoreAddress($address))
                                    <x-filament::button
                                        size="sm"
                                        color="success"
                                        outlined
                                        icon="heroicon-o-arrow-uturn-left"
                                        wire:click="mountAction('restoreAddress', { address: {{ $address->getKey() }} })"
                                    >
                                        Restaurer
                                    </x-filament::button>
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">Aucune adresse directement rattachée au client.</p>
                @endforelse

                @if ($establishmentAddresses->isNotEmpty())
                    <div class="mt-6">
                        <h3 class="font-medium">Adresses des établissements</h3>
                        @foreach ($establishmentAddresses as $address)
                            <div class="mt-3 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <div class="font-medium">
                                            {{ $address->establishment?->name ?: 'Établissement' }}
                                            @if ($address->establishment?->archived_at !== null)
                                                <x-filament::badge color="warning">Établissement archivé</x-filament::badge>
                                            @endif
                                            @if ($address->archived_at !== null)
                                                <x-filament::badge color="warning">Archivé</x-filament::badge>
                                            @endif
                                        </div>
                                        {{ $address->line_1 }}, {{ $address->postal_code }} {{ $address->city }} — {{ $address->country }}
                                        @foreach ($address->types as $type)
                                            <span class="text-gray-500"> · {{ $type->name }}{{ $type->pivot->is_primary ? ' (principale)' : '' }}</span>
                                        @endforeach
                                        @if ($address->archived_at !== null)
                                            <div class="text-gray-500">Archivé le {{ $address->archived_at->format('d/m/Y H:i') }}</div>
                                        @endif
                                    </div>

                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($this->canEditAddress($address))
                                            <x-filament::button
                                                size="sm"
                                                color="gray"
                                                outlined
                                                icon="heroicon-o-pencil-square"
                                                wire:click="mountAction('editAddress', { address: {{ $address->getKey() }} })"
                                            >
                                                Modifier
                                            </x-filament::button>
                                        @endif

                                        @if ($this->canArchiveAddress($address))
                                            <x-filament::button
                                                size="sm"
                                                color="danger"
                                                outlined
                                                icon="heroicon-o-archive-box"
                                                wire:click="mountAction('archiveAddress', { address: {{ $address->getKey() }} })"
                                            >
                                                Archiver
                                            </x-filament::button>
                                        @endif

                                        @if ($this->canRestoreAddress($address))
                                            <x-filament::button
                                                size="sm"
                                                color="success"
                                                outlined
                                                icon="heroicon-o-arrow-uturn-left"
                                                wire:click="mountAction('restoreAddress', { address: {{ $address->getKey() }} })"
                                            >
                                                Restaurer
                                            </x-filament::button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-filament::section>
        @elseif ($activeTab === 'custom_fields')
            <x-filament::section heading="Champs personnalisés">
                @if ($customFields === [])
                    <p class="text-sm text-gray-500">Aucun champ personnalisé défini pour ce client.</p>
                @else
                    <dl class="grid gap-4 md:grid-cols-2">
                        @foreach ($customFields as $field)
                            <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <dt class="font-medium">
                                            {{ $field['label'] }}
                                            @if ($field['is_required'])
                                                <span class="text-danger-600" aria-label="Champ obligatoire">*</span>
                                            @endif
                                        </dt>
                                        @if ($field['description'])
                                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $field['description'] }}</p>
                                        @endif
                                    </div>

                                    <div class="flex flex-wrap items-center gap-2">
                                        <x-filament::badge color="gray">{{ $field['type_label'] }}</x-filament::badge>
                                        @if ($field['is_historical'])
                                            <x-filament::badge color="warning">Historique</x-filament::badge>
                                        @endif
                                    </div>
                                </div>

                                <dd class="mt-2 whitespace-pre-line text-sm font-medium">
                                    @if ($field['url'])
                                        <a
                                            class="text-primary-600 underline"
                                            href="{{ $field['url'] }}"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                        >{{ $field['display_value'] }}</a>
                                    @else
                                        {{ $field['display_value'] }}
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </x-filament::section>
        @elseif ($activeTab === 'commercial_conditions' && $canViewCommercialConditions)
            <x-filament::section heading="Conditions commerciales">
                @if ($commercialConditions === null)
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                Aucune condition commerciale n’a encore été définie pour ce client.
                            </p>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                Les conditions de règlement, de facturation et les remises pourront être définies ici.
                            </p>
                        </div>

                        @if ($canCreateCommercialCondition)
                            <x-filament::button
                                size="sm"
                                icon="heroicon-o-plus"
                                wire:click="mountAction('createCommercialCondition')"
                            >
                                Définir les conditions commerciales
                            </x-filament::button>
                        @endif
                    </div>
                @else
                    @php
                        $billingAddress = $commercialConditions['billing_address'];
                    @endphp

                    @if ($canUpdateCommercialCondition)
                        <div class="mb-4 flex justify-end">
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

                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                            <h3 class="font-medium">Règlement</h3>
                            <dl class="mt-3 space-y-3 text-sm">
                                <div>
                                    <dt class="text-gray-500">Délai de paiement</dt>
                                    <dd class="font-medium">{{ $commercialConditions['payment_term_days'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500">Mode de calcul de l’échéance</dt>
                                    <dd class="font-medium">{{ $commercialConditions['payment_due_rule'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500">Mode de paiement</dt>
                                    <dd class="font-medium">{{ $commercialConditions['payment_method'] }}</dd>
                                </div>
                            </dl>
                        </div>

                        <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                            <h3 class="font-medium">Adresse de facturation</h3>
                            <div class="mt-3 text-sm">
                                @if ($billingAddress)
                                    <div class="font-medium">
                                        {{ $billingAddress->label ?: 'Adresse de facturation' }}
                                        @if ($commercialConditions['billing_address_archived'])
                                            <x-filament::badge color="warning">Archivée</x-filament::badge>
                                        @elseif ($commercialConditions['billing_address_establishment_archived'])
                                            <x-filament::badge color="warning">Établissement archivé</x-filament::badge>
                                        @endif
                                    </div>
                                    <div>{{ $billingAddress->line_1 }}</div>
                                    @if ($billingAddress->line_2)
                                        <div>{{ $billingAddress->line_2 }}</div>
                                    @endif
                                    @if ($billingAddress->line_3)
                                        <div>{{ $billingAddress->line_3 }}</div>
                                    @endif
                                    <div>{{ trim((string) $billingAddress->postal_code.' '.(string) $billingAddress->city) }}</div>
                                    @if ($billingAddress->country)
                                        <div>{{ $billingAddress->country }}</div>
                                    @endif
                                @elseif ($commercialConditions['billing_address_missing'])
                                    <p class="text-gray-500">
                                        Adresse de facturation indisponible (identifiant #{{ $commercialConditions['billing_address_id'] }}).
                                    </p>
                                @else
                                    <p class="text-gray-500">Non renseignée.</p>
                                @endif
                            </div>
                        </div>

                        <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                            <h3 class="font-medium">Pénalités et indemnités</h3>
                            <dl class="mt-3 space-y-3 text-sm">
                                <div>
                                    <dt class="text-gray-500">Taux des pénalités de retard</dt>
                                    <dd class="font-medium">{{ $commercialConditions['late_payment_penalty_rate'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500">Indemnité forfaitaire de recouvrement</dt>
                                    <dd class="font-medium">{{ $commercialConditions['recovery_fee_amount'] }}</dd>
                                </div>
                            </dl>
                        </div>

                        <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                            <h3 class="font-medium">Remises et conditions tarifaires</h3>
                            <dl class="mt-3 space-y-3 text-sm">
                                <div>
                                    <dt class="text-gray-500">Type de remise</dt>
                                    <dd class="font-medium">{{ $commercialConditions['discount_type'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500">Valeur de la remise</dt>
                                    <dd class="font-medium">{{ $commercialConditions['discount_value'] ?? 'Non renseignée' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500">Catégorie tarifaire</dt>
                                    <dd class="font-medium">{{ $commercialConditions['pricing_category'] }}</dd>
                                </div>
                            </dl>
                        </div>

                        <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                            <h3 class="font-medium">Devise</h3>
                            <div class="mt-3 text-sm">
                                <span class="font-medium">{{ $commercialConditions['currency'] }}</span>
                            </div>
                        </div>

                        <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                            <h3 class="font-medium">Notes de facturation</h3>
                            <div class="mt-3 text-sm">
                                @if (filled($commercialConditions['billing_notes']))
                                    <p class="whitespace-pre-line">{{ $commercialConditions['billing_notes'] }}</p>
                                @else
                                    <p class="text-gray-500">Non renseignées.</p>
                                @endif
                            </div>
                        </div>

                        <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10 md:col-span-2">
                            <h3 class="font-medium">Notes commerciales</h3>
                            <div class="mt-3 text-sm">
                                @if (filled($commercialConditions['commercial_notes']))
                                    <p class="whitespace-pre-line">{{ $commercialConditions['commercial_notes'] }}</p>
                                @else
                                    <p class="text-gray-500">Non renseignées.</p>
                                @endif
                            </div>
                        </div>
                    </div>
                @endif
            </x-filament::section>
        @elseif ($activeTab === 'notes')
            <x-filament::section heading="Notes">
                @if ($canUpdateClient && $canViewNotes)
                    <div class="mb-4 flex justify-end">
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
                    <div class="border-b border-gray-200 py-4 last:border-0 dark:border-white/10">
                        <div class="flex flex-wrap justify-between gap-2 text-sm text-gray-500">
                            <span>{{ $note->user?->name ?: 'Utilisateur inconnu' }}</span>
                            <span>{{ $note->noted_at?->format('d/m/Y H:i') }}</span>
                        </div>
                        <p class="mt-2 whitespace-pre-line">{{ $note->content }}</p>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">Aucune note renseignée.</p>
                @endforelse
            </x-filament::section>
        @elseif ($activeTab === 'history')
            <x-filament::section heading="Historique">
                @forelse ($history as $entry)
                    @if ($entry->note)
                        <div class="border-b border-gray-200 py-4 last:border-0 dark:border-white/10">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-filament::badge color="gray">{{ $entry->category }}</x-filament::badge>
                                    <span class="font-medium">Note ajoutée</span>
                                    <span class="text-sm text-gray-500 dark:text-gray-400">{{ $entry->subjectLabel }}</span>
                                </div>
                                <div class="text-sm text-gray-500 dark:text-gray-400">
                                    {{ $entry->note->noted_at?->format('d/m/Y H:i') }}
                                </div>
                            </div>

                            <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                {{ $entry->note->user?->name ?: 'Utilisateur inconnu' }}
                            </div>

                            <p class="mt-2 whitespace-pre-line">{{ $entry->note->content }}</p>

                            @if ($entry->note->created_at && $entry->note->noted_at && ! $entry->note->created_at->equalTo($entry->note->noted_at))
                                <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    Créée le {{ $entry->note->created_at->format('d/m/Y H:i') }}
                                </div>
                            @endif
                        </div>
                    @else
                        @php
                            $log = $entry->log;
                            $actionLabel = match ($log->action) {
                                'archived' => 'Archivage',
                                'restored' => 'Restauration',
                                'client.created' => 'Création du client',
                                'client.updated' => 'Modification du client',
                                'client_establishment.created' => 'Création d’un établissement',
                                'client_establishment.updated' => 'Modification d’un établissement',
                                'client_contact.created' => 'Création d’un contact',
                                'client_contact.updated' => 'Modification d’un contact',
                                'client_address.created' => 'Création d’une adresse',
                                'client_address.updated' => 'Modification d’une adresse',
                                'client_commercial_condition.created' => 'Création des conditions commerciales',
                                'client_commercial_condition.updated' => 'Modification des conditions commerciales',
                                default => $log->action,
                            };
                        @endphp
                        <div class="border-b border-gray-200 py-4 last:border-0 dark:border-white/10">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-filament::badge color="gray">{{ $entry->category }}</x-filament::badge>
                                    <span class="font-medium">{{ $actionLabel }}</span>
                                    <span class="text-sm text-gray-500 dark:text-gray-400">{{ $entry->subjectLabel }}</span>
                                </div>
                                <div class="text-sm text-gray-500 dark:text-gray-400">
                                    {{ $log->occurred_at?->format('d/m/Y H:i') }}
                                </div>
                            </div>

                            <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                {{ $log->actor?->name ?: 'Utilisateur inconnu' }}
                            </div>

                            @if (filled($log->context))
                                <div class="mt-1 flex flex-wrap gap-3 text-xs text-gray-500 dark:text-gray-400">
                                    @foreach ($log->context as $key => $value)
                                        <span>{{ $key }} : {{ is_scalar($value) || $value === null ? ($value ?? '—') : json_encode($value) }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                @empty
                    <p class="text-sm text-gray-500">Aucun événement enregistré.</p>
                @endforelse
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
