<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\AddClientNote;
use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Actions\ArchiveClientAddress;
use App\Domains\Clients\Actions\ArchiveClientContact;
use App\Domains\Clients\Actions\ArchiveClientEstablishment;
use App\Domains\Clients\Actions\CreateClientAddress;
use App\Domains\Clients\Actions\CreateClientCommercialCondition;
use App\Domains\Clients\Actions\CreateClientContact;
use App\Domains\Clients\Actions\CreateClientEstablishment;
use App\Domains\Clients\Actions\CreateClientInteraction;
use App\Domains\Clients\Actions\RestoreClient;
use App\Domains\Clients\Actions\RestoreClientAddress;
use App\Domains\Clients\Actions\RestoreClientContact;
use App\Domains\Clients\Actions\RestoreClientEstablishment;
use App\Domains\Clients\Actions\UpdateClientAddress;
use App\Domains\Clients\Actions\UpdateClientCommercialCondition;
use App\Domains\Clients\Actions\UpdateClientContact;
use App\Domains\Clients\Actions\UpdateClientEstablishment;
use App\Domains\Clients\Data\ClientActivityTimelineCategory;
use App\Domains\Clients\Data\ClientActivityTimelineEntry;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Services\ClientActivityTimelineReader;
use App\Domains\Clients\Services\ClientCommercialConditionPresenter;
use App\Domains\Clients\Services\ClientCustomFieldValuesPresenter;
use App\Filament\Pages\Clients\ClientActivityPresenter;
use App\Filament\Pages\Clients\ClientCommercialConditionFormSchema;
use App\Filament\Pages\Clients\ClientDossierPresenter;
use App\Filament\Pages\Clients\ClientFormErrors;
use App\Filament\Pages\Clients\Concerns\ManagesInseeEstablishmentLookup;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\View as SchemaView;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

class ViewClientPage extends Page
{
    use ManagesInseeEstablishmentLookup;
    use WithPagination;

    protected string $view = 'filament.pages.clients.view';

    protected static ?string $slug = 'clients/{client}/consultation';

    protected static bool $shouldRegisterNavigation = false;

    #[Url(as: 'tab', history: true)]
    public string $activeTab = 'general';

    #[Url(as: 'establishments_state', history: true)]
    public string $establishmentsState = 'active';

    #[Url(as: 'contacts_state', history: true)]
    public string $contactsState = 'active';

    #[Url(as: 'addresses_state', history: true)]
    public string $addressesState = 'active';

    #[Url(as: 'history_category', history: true)]
    public string $historyCategory = ClientActivityTimelineCategory::ALL;

    #[Url(as: 'history_from', history: true)]
    public string $historyFrom = '';

    #[Url(as: 'history_to', history: true)]
    public string $historyTo = '';

    public Client $record;

    public static function canAccess(): bool
    {
        return Auth::user()?->can('clients.clients.view') ?? false;
    }

    public function mount(int|string $client): void
    {
        $this->authorizeAccess();

        $this->record = Client::withArchived()
            ->with($this->clientRelations())
            ->findOrFail($client);

        $this->assertRecordArchivesAccessible();

        $this->establishmentsState = $this->normalizeArchiveState($this->establishmentsState);
        $this->contactsState = $this->normalizeArchiveState($this->contactsState);
        $this->addressesState = $this->normalizeArchiveState($this->addressesState);
        $this->assertArchiveStatesAllowed();
        $this->normalizeHistoryFilterState();

        if (! $this->canViewContacts() && in_array($this->activeTab, ['contacts', 'notes'], true)) {
            $this->activeTab = 'general';
        }

        if (! $this->canViewCommercialConditions() && $this->activeTab === 'commercial_conditions') {
            $this->activeTab = 'general';
        }
    }

    public function hydrate(): void
    {
        $this->authorizeRecordAccess();
        $this->normalizeHistoryFilterState();
    }

    public function updatedRecord(): void
    {
        $this->resetPage('page');
    }

    public function unmountAction(bool|string|null $cancelParentActions = null): void
    {
        parent::unmountAction($cancelParentActions);

        $this->resetInseeEstablishmentLookupState();
    }

    public function getTitle(): string
    {
        if ($this->record->type === 'company') {
            return $this->record->companyDetails?->legal_name
                ?: $this->record->companyDetails?->trade_name
                ?: $this->record->reference;
        }

        $details = $this->record->individualDetails;

        $name = trim(($details->first_name ?? '').' '.($details->last_name ?? ''));

        return $name !== '' ? $name : $this->record->reference;
    }

    public function getHeader(): ?View
    {
        $this->authorizeRecordAccess();

        return view('filament.pages.clients.partials.detail-header', [
            'client' => $this->record,
            'displayName' => $this->getTitle(),
            'typeLabel' => ClientDossierPresenter::typeLabel($this->record->type),
            'typeColor' => ClientDossierPresenter::typeColor($this->record->type),
            'statusLabel' => ClientDossierPresenter::statusLabel($this->record),
            'statusColor' => ClientDossierPresenter::statusColor($this->record),
            'isArchived' => $this->record->archived_at !== null,
            'archivedAt' => $this->record->archived_at,
            'canUpdateClient' => $this->canUpdateClient(),
            'canArchiveClient' => $this->canArchiveClient(),
            'canRestoreClient' => $this->canRestoreClient(),
            'canMergeClient' => $this->canMergeClient(),
        ]);
    }

    public function updatedActiveTab(string $tab): void
    {
        $this->resetPage('page');

        $allowedTabs = ['general', 'establishments', 'contacts', 'addresses', 'custom_fields', 'commercial_conditions', 'notes', 'history'];

        if (! in_array($tab, $allowedTabs, true)) {
            $this->activeTab = 'general';

            return;
        }

        if ($tab === 'contacts' && ! $this->canViewContacts()) {
            $this->activeTab = 'general';

            return;
        }

        if ($tab === 'notes' && ! $this->canViewNotes()) {
            $this->activeTab = 'general';

            return;
        }

        if ($tab === 'commercial_conditions' && ! $this->canViewCommercialConditions()) {
            $this->activeTab = 'general';
        }
    }

    public function updatedEstablishmentsState(string $state): void
    {
        $this->establishmentsState = $this->normalizeArchiveState($state);
        $this->assertArchiveStateAllowed($this->establishmentsState);
    }

    public function updatedContactsState(string $state): void
    {
        $this->contactsState = $this->normalizeArchiveState($state);
        $this->assertArchiveStateAllowed($this->contactsState);
    }

    public function updatedAddressesState(string $state): void
    {
        $this->addressesState = $this->normalizeArchiveState($state);
        $this->assertArchiveStateAllowed($this->addressesState);
    }

    public function updatedHistoryCategory(string $category): void
    {
        $this->historyCategory = ClientActivityTimelineCategory::normalize($category);
        $this->resetPage('page');
    }

    public function updatedHistoryFrom(string $from): void
    {
        $this->historyFrom = trim($from);
        $this->resetPage('page');
    }

    public function updatedHistoryTo(string $to): void
    {
        $this->historyTo = trim($to);
        $this->resetPage('page');
    }

    public function resetHistoryFilters(): void
    {
        $this->historyCategory = ClientActivityTimelineCategory::ALL;
        $this->historyFrom = '';
        $this->historyTo = '';
        $this->resetPage('page');
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        $this->authorizeRecordAccess();

        $activeTab = $this->activeTab;
        $historyPaginator = null;
        $historyGroups = [];
        $historyFilterError = null;
        $hasHistoryFilters = $this->hasHistoryFilters();

        if ($activeTab === 'history') {
            try {
                $historyPaginator = app(ClientActivityTimelineReader::class)->read(
                    actor: $this->actor(),
                    client: $this->record,
                    perPage: 25,
                    page: (int) $this->getPage('page'),
                    category: $this->historyCategory === ClientActivityTimelineCategory::ALL ? null : $this->historyCategory,
                    from: $this->historyFrom === '' ? null : $this->historyFrom,
                    to: $this->historyTo === '' ? null : $this->historyTo,
                );
            } catch (InvalidArgumentException $exception) {
                $historyFilterError = $exception->getMessage();
            }

            if ($historyPaginator !== null) {
                $historyEntries = collect($historyPaginator->items());
                $historyGroups = app(ClientActivityPresenter::class)->present(
                    $historyEntries,
                    $this->historyEstablishmentNames($historyEntries),
                    $this->historyDefaultCurrency(),
                );
            }
        }

        return [
            'client' => $this->record,
            'displayName' => ClientDossierPresenter::displayName($this->record),
            'typeLabel' => ClientDossierPresenter::typeLabel($this->record->type),
            'typeColor' => ClientDossierPresenter::typeColor($this->record->type),
            'statusLabel' => ClientDossierPresenter::statusLabel($this->record),
            'statusColor' => ClientDossierPresenter::statusColor($this->record),
            'canViewContacts' => $this->canViewContacts(),
            'canViewNotes' => $this->canViewNotes(),
            'canViewInteractions' => $this->canViewInteractions(),
            'canCreateInteraction' => $this->canCreateInteraction(),
            'canViewArchives' => $this->canViewArchives(),
            'canViewCommercialConditions' => $this->canViewCommercialConditions(),
            'canUpdateClient' => $this->canUpdateClient(),
            'canCreateContact' => $this->canCreateContact(),
            'canUpdateContact' => $this->canUpdateContact(),
            'canCreateCommercialCondition' => $this->canCreateCommercialCondition(),
            'canUpdateCommercialCondition' => $this->canUpdateCommercialCondition(),
            'canArchiveClient' => $this->canArchiveClient(),
            'canRestoreClient' => $this->canRestoreClient(),
            'canMergeClient' => $this->canMergeClient(),
            'isArchived' => $this->record->archived_at !== null,
            'archivedAt' => $this->record->archived_at,
            'activeTab' => $activeTab,
            'establishmentsState' => $this->establishmentsState,
            'contactsState' => $this->contactsState,
            'addressesState' => $this->addressesState,
            'commercialConditions' => $activeTab === 'commercial_conditions' && $this->canViewCommercialConditions()
                ? app(ClientCommercialConditionPresenter::class)->forClient($this->record)
                : null,
            'establishments' => $activeTab === 'establishments'
                ? $this->establishmentsForDisplay()
                : collect(),
            'contacts' => $activeTab === 'contacts' && $this->canViewContacts()
                ? $this->contactsForDisplay()
                : collect(),
            'directAddresses' => $activeTab === 'addresses'
                ? $this->directAddressesForDisplay()
                : collect(),
            'establishmentAddresses' => $activeTab === 'addresses'
                ? $this->establishmentAddressesForDisplay()
                : collect(),
            'historyPaginator' => $historyPaginator,
            'historyGroups' => $historyGroups,
            'historyFilterError' => $historyFilterError,
            'hasHistoryFilters' => $hasHistoryFilters,
            'notes' => $activeTab === 'notes' && $this->canViewNotes()
                ? $this->record->notes->sortByDesc('noted_at')->values()
                : collect(),
            'customFields' => $activeTab === 'custom_fields'
                ? app(ClientCustomFieldValuesPresenter::class)->forClient($this->record)
                : [],
        ];
    }

    /**
     * @param  iterable<int, ClientActivityTimelineEntry>  $entries
     * @return array<int, string>
     */
    private function historyEstablishmentNames(iterable $entries): array
    {
        $establishmentIds = [];

        foreach ($entries as $entry) {
            $context = $entry->log?->context;

            if (! is_array($context)) {
                continue;
            }

            foreach (['client_establishment_id', 'previous_client_establishment_id'] as $key) {
                $value = $context[$key] ?? null;

                if (is_int($value) && $value > 0) {
                    $establishmentIds[$value] = $value;
                } elseif (is_string($value) && ctype_digit($value) && (int) $value > 0) {
                    $establishmentIds[(int) $value] = (int) $value;
                }
            }
        }

        if ($establishmentIds === []) {
            return [];
        }

        $query = $this->canViewArchives()
            ? ClientEstablishment::withArchived()
            : ClientEstablishment::query();

        return $query
            ->where('client_id', $this->record->getKey())
            ->whereIn('id', array_values($establishmentIds))
            ->orderBy('id')
            ->get(['id', 'name'])
            ->mapWithKeys(static fn (ClientEstablishment $establishment): array => [
                (int) $establishment->getKey() => trim((string) $establishment->name) ?: 'Établissement sans nom',
            ])
            ->all();
    }

    private function historyDefaultCurrency(): string
    {
        if (! $this->canViewCommercialConditions()) {
            return 'EUR';
        }

        if ($this->record->relationLoaded('commercialConditions')) {
            $condition = $this->record->getRelation('commercialConditions');
            $currency = $condition instanceof ClientCommercialCondition ? $condition->currency : null;
        } else {
            $currency = $this->record->commercialConditions()->value('currency');
        }

        return is_string($currency) && trim($currency) !== '' ? trim($currency) : 'EUR';
    }

    /**
     * @return Collection<int, ClientEstablishment>
     */
    private function establishmentsForDisplay(): Collection
    {
        $query = ClientEstablishment::withArchived()
            ->where('client_id', $this->record->getKey());

        $this->applyArchiveState($query, $this->establishmentsState);

        return $query
            ->with(['addresses.types'])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, ClientContact>
     */
    private function contactsForDisplay(): Collection
    {
        $establishmentIds = ($this->canViewArchives()
            ? ClientEstablishment::withArchived()
            : ClientEstablishment::query())
            ->where('client_id', $this->record->getKey())
            ->select('id');

        $query = ClientContact::withArchived()
            ->where(function (Builder $query) use ($establishmentIds): void {
                $query->where('client_id', $this->record->getKey())
                    ->orWhereIn('client_establishment_id', $establishmentIds);
            });

        $this->applyArchiveState($query, $this->contactsState);

        return $query
            ->with([
                'methods',
                'functions',
                'establishment' => fn ($query) => $query->withArchived(),
            ])
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, ClientAddress>
     */
    private function directAddressesForDisplay(): Collection
    {
        $query = ClientAddress::withArchived()
            ->where('client_id', $this->record->getKey());

        $this->applyArchiveState($query, $this->addressesState);

        return $query
            ->with(['types', 'typeAssignments.addressType'])
            ->orderBy('label')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, ClientAddress>
     */
    private function establishmentAddressesForDisplay(): Collection
    {
        $establishmentIds = ($this->canViewArchives()
            ? ClientEstablishment::withArchived()
            : ClientEstablishment::query())
            ->where('client_id', $this->record->getKey())
            ->select('id');

        $query = ClientAddress::withArchived()
            ->whereIn('client_establishment_id', $establishmentIds);

        $this->applyArchiveState($query, $this->addressesState);

        return $query
            ->with([
                'types',
                'typeAssignments.addressType',
                'establishment' => fn ($query) => $query->withArchived(),
            ])
            ->orderBy('label')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Builder<*>  $query
     */
    private function applyArchiveState(Builder $query, string $state): void
    {
        $state = $this->normalizeArchiveState($state);
        $this->assertArchiveStateAllowed($state);

        if ($state === 'active') {
            $query->whereNull('archived_at');

            return;
        }

        if ($state === 'archived') {
            $query->whereNotNull('archived_at');
        }
    }

    private function normalizeArchiveState(string $state): string
    {
        return in_array($state, ['active', 'archived', 'all'], true) ? $state : 'active';
    }

    private function normalizeHistoryFilterState(): void
    {
        $this->historyCategory = ClientActivityTimelineCategory::normalize($this->historyCategory);
        $this->historyFrom = trim($this->historyFrom);
        $this->historyTo = trim($this->historyTo);
    }

    private function hasHistoryFilters(): bool
    {
        return $this->historyCategory !== ClientActivityTimelineCategory::ALL
            || $this->historyFrom !== ''
            || $this->historyTo !== '';
    }

    private function assertArchiveStatesAllowed(): void
    {
        $this->assertArchiveStateAllowed($this->establishmentsState);
        $this->assertArchiveStateAllowed($this->contactsState);
        $this->assertArchiveStateAllowed($this->addressesState);
    }

    private function assertArchiveStateAllowed(string $state): void
    {
        if ($state !== 'active' && ! $this->canViewArchives()) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les archives.');
        }
    }

    private function authorizeAccess(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    private function authorizeRecordAccess(): void
    {
        $this->authorizeAccess();

        if (! isset($this->record)) {
            abort(403);
        }

        $this->assertRecordArchivesAccessible();
    }

    private function assertRecordArchivesAccessible(): void
    {
        if ($this->record->archived_at !== null) {
            abort_unless($this->canViewArchives(), 403);
        }
    }

    private function canViewArchives(): bool
    {
        return Auth::user()?->can('clients.archives.view') ?? false;
    }

    protected function createEstablishmentAction(): Action
    {
        return Action::make('createEstablishment')
            ->label('Ajouter un établissement')
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->canUpdateClient())
            ->modalHeading('Ajouter un établissement')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema($this->establishmentSchema())
            ->beforeFormFilled(function (): void {
                $this->resetInseeEstablishmentLookupState();
            })
            ->action(function (array $data): void {
                try {
                    app(CreateClientEstablishment::class)->handle($this->actor(), $this->record, $data);
                } catch (ValidationException $exception) {
                    $this->rethrowActionValidation($exception, ['client_id' => 'name']);
                }

                $this->resetInseeEstablishmentLookupState();
                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Établissement créé');
    }

    protected function editEstablishmentAction(): Action
    {
        return Action::make('editEstablishment')
            ->label('Modifier l’établissement')
            ->icon('heroicon-o-pencil-square')
            ->visible(function (array $arguments): bool {
                $establishment = $this->findEstablishmentForLifecycle($arguments);

                return $establishment instanceof ClientEstablishment
                    && $this->canEditEstablishment($establishment);
            })
            ->modalHeading('Modifier l’établissement')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema($this->establishmentSchema())
            ->beforeFormFilled(function (): void {
                $this->resetInseeEstablishmentLookupState();
            })
            ->fillForm(function (array $arguments): array {
                $establishment = $this->resolveEstablishmentArgument($arguments);

                return [
                    'name' => $establishment->name,
                    'siret' => $establishment->siret,
                    'is_head_office' => $establishment->is_head_office,
                ];
            })
            ->action(function (array $data, array $arguments): void {
                try {
                    app(UpdateClientEstablishment::class)->handle(
                        $this->actor(),
                        $this->record,
                        $this->establishmentIdArgument($arguments),
                        $data,
                    );
                } catch (ValidationException $exception) {
                    $this->rethrowActionValidation($exception, ['client_id' => 'name', 'id' => 'name']);
                }

                $this->resetInseeEstablishmentLookupState();
                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Établissement modifié');
    }

    protected function createContactAction(): Action
    {
        return Action::make('createContact')
            ->label('Ajouter un contact')
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->canCreateContact())
            ->modalHeading('Ajouter un contact')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema($this->contactSchema())
            ->fillForm(fn (): array => [
                'methods' => [],
                'is_primary' => false,
            ])
            ->action(function (array $data): void {
                try {
                    app(CreateClientContact::class)->handle($this->actor(), $this->record, $data);
                } catch (ValidationException $exception) {
                    $this->rethrowActionValidation($exception, [
                        'client_id' => 'client_establishment_id',
                    ]);
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Contact créé');
    }

    protected function editContactAction(): Action
    {
        return Action::make('editContact')
            ->label('Modifier le contact')
            ->icon('heroicon-o-pencil-square')
            ->visible(function (array $arguments): bool {
                $contact = $this->findContactForLifecycle($arguments);

                return $contact instanceof ClientContact
                    && $this->canEditContact($contact);
            })
            ->modalHeading('Modifier le contact')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema($this->contactSchema())
            ->fillForm(function (array $arguments): array {
                $contact = $this->resolveContactArgument($arguments);

                return [
                    'client_establishment_id' => $contact->client_establishment_id,
                    'title' => $contact->title,
                    'first_name' => $contact->first_name,
                    'last_name' => $contact->last_name,
                    'job_title' => $contact->job_title,
                    'is_primary' => $contact->is_primary,
                    'methods' => $contact->methods->map(fn ($method): array => [
                        'id' => $method->getKey(),
                        'channel' => $method->channel,
                        'type' => $method->type,
                        'value' => $method->value,
                        'is_primary' => $method->is_primary,
                    ])->all(),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                try {
                    app(UpdateClientContact::class)->handle(
                        $this->actor(),
                        $this->record,
                        $this->contactIdArgument($arguments),
                        $data,
                    );
                } catch (ValidationException $exception) {
                    $this->rethrowActionValidation($exception, [
                        'client_id' => 'client_establishment_id',
                        'id' => 'client_establishment_id',
                    ]);
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Contact modifié');
    }

    protected function createAddressAction(): Action
    {
        return Action::make('createAddress')
            ->label('Ajouter une adresse')
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->canUpdateClient())
            ->modalHeading('Ajouter une adresse')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema($this->addressSchema())
            ->fillForm(fn (): array => [
                'country_code' => 'FR',
                'country' => 'France',
                'types' => [],
            ])
            ->action(function (array $data): void {
                try {
                    app(CreateClientAddress::class)->handle($this->actor(), $this->record, $data);
                } catch (ValidationException $exception) {
                    $this->rethrowActionValidation($exception, [
                        'client_id' => 'client_establishment_id',
                    ]);
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Adresse créée');
    }

    protected function editAddressAction(): Action
    {
        return Action::make('editAddress')
            ->label('Modifier l’adresse')
            ->icon('heroicon-o-pencil-square')
            ->visible(function (array $arguments): bool {
                $address = $this->findAddressForLifecycle($arguments);

                return $address instanceof ClientAddress
                    && $this->canEditAddress($address);
            })
            ->modalHeading('Modifier l’adresse')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema($this->addressSchema())
            ->fillForm(function (array $arguments): array {
                $address = $this->resolveAddressArgument($arguments);

                return [
                    'client_establishment_id' => $address->client_establishment_id,
                    'label' => $address->label,
                    'line_1' => $address->line_1,
                    'line_2' => $address->line_2,
                    'line_3' => $address->line_3,
                    'postal_code' => $address->postal_code,
                    'city' => $address->city,
                    'region' => $address->region,
                    'country_code' => $address->country_code,
                    'country' => $address->country,
                    'types' => $address->typeAssignments
                        ->filter(fn ($assignment): bool => $assignment->addressType?->is_active === true)
                        ->map(fn ($assignment): array => [
                            'id' => $assignment->getKey(),
                            'client_address_type_id' => $assignment->client_address_type_id,
                            'is_primary' => $assignment->is_primary,
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                try {
                    app(UpdateClientAddress::class)->handle(
                        $this->actor(),
                        $this->record,
                        $this->addressIdArgument($arguments),
                        $data,
                    );
                } catch (ValidationException $exception) {
                    $this->rethrowActionValidation($exception, [
                        'client_id' => 'client_establishment_id',
                        'id' => 'client_establishment_id',
                    ]);
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Adresse modifiée');
    }

    protected function addNoteAction(): Action
    {
        return Action::make('addNote')
            ->label('Ajouter une note')
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->canCreateNote())
            ->modalHeading('Ajouter une note')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema([
                Textarea::make('content')
                    ->label('Contenu')
                    ->required()
                    ->rows(5)
                    ->columnSpanFull(),
                DateTimePicker::make('noted_at')
                    ->label('Date de la note')
                    ->default(now())
                    ->seconds(false),
            ])
            ->fillForm(fn (): array => [
                'noted_at' => now(),
            ])
            ->action(function (array $data): void {
                $this->createNote($data);
            })
            ->successNotificationTitle('Note ajoutée');
    }

    /**
     * Server-side guard of the note creation, also reachable by a direct
     * Livewire call: the permission is re-checked before any write.
     *
     * @param  array<string, mixed>  $data
     */
    public function createNote(array $data): void
    {
        $this->authorizeRecordAccess();

        abort_unless($this->canCreateNote(), 403);

        try {
            app(AddClientNote::class)->handle($this->actor(), $this->record, $data);
        } catch (ValidationException $exception) {
            $this->rethrowActionValidation($exception);
        }

        $this->refreshClientRecord();
    }

    protected function createInteractionAction(): Action
    {
        return Action::make('createInteraction')
            ->label('Ajouter une interaction')
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->canCreateInteraction())
            ->modalHeading('Ajouter une interaction commerciale')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema($this->interactionSchema())
            ->fillForm(fn (): array => [
                'occurred_at' => now(),
            ])
            ->action(function (array $data): void {
                $this->createInteraction($data);
            })
            ->successNotificationTitle('Interaction enregistrée');
    }

    /**
     * Server-side guard of the interaction creation, also reachable by a direct
     * Livewire call. Contact data is never accepted without contacts.view.
     *
     * @param  array<string, mixed>  $data
     */
    public function createInteraction(array $data): void
    {
        $this->authorizeRecordAccess();

        abort_unless($this->canCreateInteraction(), 403);

        if (! $this->canViewContacts()) {
            abort_if(filled($data['contact_id'] ?? null), 403);

            unset($data['contact_id']);
        }

        try {
            app(CreateClientInteraction::class)->handle($this->actor(), $this->record, $data);
        } catch (ValidationException $exception) {
            $this->rethrowActionValidation($exception);
        }

        $this->refreshClientRecord();
    }

    /**
     * @return array<int, mixed>
     */
    private function interactionSchema(): array
    {
        $schema = [
            Select::make('category')
                ->label('Type d’interaction')
                ->options(ClientInteraction::CATEGORY_LABELS)
                ->required()
                ->native(false),
            TextInput::make('title')
                ->label('Titre')
                ->required()
                ->maxLength(255),
            Textarea::make('description')
                ->label('Description')
                ->rows(4)
                ->columnSpanFull(),
            DateTimePicker::make('occurred_at')
                ->label('Date et heure')
                ->required()
                ->seconds(false),
        ];

        if ($this->canViewContacts()) {
            $schema[] = Select::make('contact_id')
                ->label('Contact associé')
                ->options(fn (): array => $this->interactionContactOptions())
                ->placeholder('Aucun contact')
                ->searchable()
                ->native(false);
        }

        return $schema;
    }

    /**
     * @return array<int, string>
     */
    private function interactionContactOptions(): array
    {
        $establishmentIds = ClientEstablishment::query()
            ->where('client_id', $this->record->getKey())
            ->select('id');

        return ClientContact::query()
            ->where(function (Builder $query) use ($establishmentIds): void {
                $query->where('client_id', $this->record->getKey())
                    ->orWhereIn('client_establishment_id', $establishmentIds);
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (ClientContact $contact): array => [
                $contact->getKey() => $this->interactionContactLabel($contact),
            ])
            ->all();
    }

    private function interactionContactLabel(ClientContact $contact): string
    {
        $name = trim(sprintf(
            '%s %s %s',
            (string) ($contact->title ?? ''),
            (string) ($contact->first_name ?? ''),
            (string) ($contact->last_name ?? ''),
        ));

        return $name !== '' ? $name : 'Contact #'.$contact->getKey();
    }

    protected function createCommercialConditionAction(): Action
    {
        return Action::make('createCommercialCondition')
            ->label('Définir les conditions commerciales')
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->canCreateCommercialCondition())
            ->modalHeading('Définir les conditions commerciales')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema(ClientCommercialConditionFormSchema::schema(
                fn (): array => $this->commercialConditionBillingAddressOptions(),
            ))
            ->fillForm(fn (): array => ClientCommercialConditionFormSchema::defaults())
            ->action(function (array $data): void {
                $this->createCommercialCondition($data);
            })
            ->successNotificationTitle('Conditions commerciales créées');
    }

    protected function updateCommercialConditionAction(): Action
    {
        return Action::make('updateCommercialCondition')
            ->label('Modifier les conditions commerciales')
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (): bool => $this->canUpdateCommercialCondition())
            ->modalHeading('Modifier les conditions commerciales')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema(ClientCommercialConditionFormSchema::schema(
                fn (): array => $this->commercialConditionBillingAddressOptions(),
            ))
            ->fillForm(function (): array {
                $condition = $this->commercialCondition();

                if (! $condition instanceof ClientCommercialCondition) {
                    return ClientCommercialConditionFormSchema::defaults();
                }

                $data = ClientCommercialConditionFormSchema::recordData($condition);
                $billingAddress = $condition->billing_address_id === null
                    ? null
                    : ClientAddress::withArchived()->find($condition->billing_address_id);
                $billingAddressEstablishment = $billingAddress?->client_establishment_id === null
                    ? null
                    : ClientEstablishment::withArchived()->find($billingAddress->client_establishment_id);
                $billingAddressUnavailable = $billingAddress?->archived_at !== null
                    || $billingAddressEstablishment?->archived_at !== null;

                if ($billingAddressUnavailable && $billingAddress instanceof ClientAddress) {
                    $data['archived_billing_address_id'] = $billingAddress->getKey();
                    $data['billing_address_id'] = null;
                } elseif (! $billingAddress instanceof ClientAddress) {
                    $data['billing_address_id'] = null;
                }

                return $data;
            })
            ->action(function (array $data): void {
                $this->updateCommercialCondition($data);
            })
            ->successNotificationTitle('Conditions commerciales modifiées');
    }

    /**
     * Server-side guard of commercial condition creation, also reachable by a
     * direct Livewire call.
     *
     * @param  array<string, mixed>  $data
     */
    public function createCommercialCondition(array $data): void
    {
        $this->authorizeRecordAccess();

        abort_unless($this->canCreateCommercialCondition(), 403);
        abort_if($this->commercialCondition() !== null, 403);

        try {
            app(CreateClientCommercialCondition::class)->handle(
                $this->actor(),
                $this->record,
                $this->normalizeCommercialConditionData($data),
            );
        } catch (ValidationException $exception) {
            $this->rethrowActionValidation($exception);
        }

        $this->refreshClientRecord();
    }

    /**
     * Server-side guard of commercial condition updates, also reachable by a
     * direct Livewire call. The condition is always resolved from the current
     * client, never from client-provided identifiers.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateCommercialCondition(array $data): void
    {
        $this->authorizeRecordAccess();

        abort_unless($this->canUpdateCommercialCondition(), 403);

        $condition = $this->commercialCondition();

        abort_unless($condition instanceof ClientCommercialCondition, 404);

        try {
            app(UpdateClientCommercialCondition::class)->handle(
                $this->actor(),
                $this->record,
                $condition->getKey(),
                $this->normalizeCommercialConditionUpdateData($data),
            );
        } catch (ValidationException $exception) {
            $this->rethrowActionValidation($exception);
        }

        $this->refreshClientRecord();
    }

    protected function archiveClientAction(): Action
    {
        return Action::make('archiveClient')
            ->label('Archiver')
            ->icon('heroicon-o-archive-box')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Archiver ce client ?')
            ->modalDescription('Le client sera conservé et retiré des listes actives. Ses données associées ne seront pas archivées automatiquement.')
            ->modalSubmitActionLabel('Archiver')
            ->visible(fn (): bool => $this->canArchiveClient())
            ->action(function (): void {
                $this->authorizeRecordAccess();

                try {
                    app(ArchiveClient::class)->handle($this->actor(), $this->record);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Archivage impossible')
                        ->body($exception->getMessage())
                        ->send();

                    return;
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Client archivé');
    }

    protected function restoreClientAction(): Action
    {
        return Action::make('restoreClient')
            ->label('Restaurer')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Restaurer ce client ?')
            ->modalDescription('Le client sera replacé dans les listes actives. Ses établissements, contacts et adresses archivés individuellement ne seront pas restaurés automatiquement.')
            ->modalSubmitActionLabel('Restaurer')
            ->visible(fn (): bool => $this->canRestoreClient())
            ->action(function (): void {
                $this->authorizeRecordAccess();

                try {
                    app(RestoreClient::class)->handle($this->actor(), $this->record);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Restauration impossible')
                        ->body($exception->getMessage())
                        ->send();

                    return;
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Client restauré');
    }

    protected function archiveEstablishmentAction(): Action
    {
        return Action::make('archiveEstablishment')
            ->label('Archiver')
            ->icon('heroicon-o-archive-box')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Archiver cet établissement ?')
            ->modalDescription('L’établissement sera conservé et retiré des listes actives. Ses contacts et adresses ne seront pas archivés automatiquement.')
            ->modalSubmitActionLabel('Archiver')
            ->visible(function (array $arguments): bool {
                $establishment = $this->findEstablishmentForLifecycle($arguments);

                return $establishment instanceof ClientEstablishment
                    && $this->canArchiveEstablishment($establishment);
            })
            ->action(function (array $arguments): void {
                $this->authorizeRecordAccess();

                try {
                    app(ArchiveClientEstablishment::class)->handle(
                        $this->actor(),
                        $this->resolveEstablishmentForLifecycle($arguments),
                    );
                } catch (ValidationException $exception) {
                    $this->notifyValidationFailure('Archivage impossible', $exception);

                    return;
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Établissement archivé');
    }

    protected function restoreEstablishmentAction(): Action
    {
        return Action::make('restoreEstablishment')
            ->label('Restaurer')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Restaurer cet établissement ?')
            ->modalDescription('L’établissement sera replacé dans les listes actives. Ses contacts et adresses archivés individuellement ne seront pas restaurés automatiquement.')
            ->modalSubmitActionLabel('Restaurer')
            ->visible(function (array $arguments): bool {
                $establishment = $this->findEstablishmentForLifecycle($arguments);

                return $establishment instanceof ClientEstablishment
                    && $this->canRestoreEstablishment($establishment);
            })
            ->action(function (array $arguments): void {
                $this->authorizeRecordAccess();

                try {
                    app(RestoreClientEstablishment::class)->handle(
                        $this->actor(),
                        $this->resolveEstablishmentForLifecycle($arguments),
                    );
                } catch (ValidationException $exception) {
                    $this->notifyValidationFailure('Restauration impossible', $exception);

                    return;
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Établissement restauré');
    }

    protected function archiveContactAction(): Action
    {
        return Action::make('archiveContact')
            ->label('Archiver')
            ->icon('heroicon-o-archive-box')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Archiver ce contact ?')
            ->modalDescription('Le contact sera conservé et retiré des listes actives. Ses moyens de communication ne seront pas supprimés.')
            ->modalSubmitActionLabel('Archiver')
            ->visible(function (array $arguments): bool {
                $contact = $this->findContactForLifecycle($arguments);

                return $contact instanceof ClientContact
                    && $this->canArchiveContact($contact);
            })
            ->action(function (array $arguments): void {
                $this->authorizeRecordAccess();

                try {
                    app(ArchiveClientContact::class)->handle(
                        $this->actor(),
                        $this->resolveContactForLifecycle($arguments),
                    );
                } catch (ValidationException $exception) {
                    $this->notifyValidationFailure('Archivage impossible', $exception);

                    return;
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Contact archivé');
    }

    protected function restoreContactAction(): Action
    {
        return Action::make('restoreContact')
            ->label('Restaurer')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Restaurer ce contact ?')
            ->modalDescription('Le contact sera replacé dans les listes actives. Les autres entités archivées ne seront pas restaurées automatiquement.')
            ->modalSubmitActionLabel('Restaurer')
            ->visible(function (array $arguments): bool {
                $contact = $this->findContactForLifecycle($arguments);

                return $contact instanceof ClientContact
                    && $this->canRestoreContact($contact);
            })
            ->action(function (array $arguments): void {
                $this->authorizeRecordAccess();

                try {
                    app(RestoreClientContact::class)->handle(
                        $this->actor(),
                        $this->resolveContactForLifecycle($arguments),
                    );
                } catch (ValidationException $exception) {
                    $this->notifyValidationFailure('Restauration impossible', $exception);

                    return;
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Contact restauré');
    }

    protected function archiveAddressAction(): Action
    {
        return Action::make('archiveAddress')
            ->label('Archiver')
            ->icon('heroicon-o-archive-box')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Archiver cette adresse ?')
            ->modalDescription('L’adresse sera conservée et retirée des listes actives. Ses types et liaisons ne seront pas supprimés.')
            ->modalSubmitActionLabel('Archiver')
            ->visible(function (array $arguments): bool {
                $address = $this->findAddressForLifecycle($arguments);

                return $address instanceof ClientAddress
                    && $this->canArchiveAddress($address);
            })
            ->action(function (array $arguments): void {
                $this->authorizeRecordAccess();

                try {
                    app(ArchiveClientAddress::class)->handle(
                        $this->actor(),
                        $this->resolveAddressForLifecycle($arguments),
                    );
                } catch (ValidationException $exception) {
                    $this->notifyValidationFailure('Archivage impossible', $exception);

                    return;
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Adresse archivée');
    }

    protected function restoreAddressAction(): Action
    {
        return Action::make('restoreAddress')
            ->label('Restaurer')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Restaurer cette adresse ?')
            ->modalDescription('L’adresse sera replacée dans les listes actives. Les autres entités archivées ne seront pas restaurées automatiquement.')
            ->modalSubmitActionLabel('Restaurer')
            ->visible(function (array $arguments): bool {
                $address = $this->findAddressForLifecycle($arguments);

                return $address instanceof ClientAddress
                    && $this->canRestoreAddress($address);
            })
            ->action(function (array $arguments): void {
                $this->authorizeRecordAccess();

                try {
                    app(RestoreClientAddress::class)->handle(
                        $this->actor(),
                        $this->resolveAddressForLifecycle($arguments),
                    );
                } catch (ValidationException $exception) {
                    $this->notifyValidationFailure('Restauration impossible', $exception);

                    return;
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Adresse restaurée');
    }

    /**
     * @return array<int, mixed>
     */
    private function establishmentSchema(): array
    {
        return [
            Grid::make(2)->schema([
                TextInput::make('name')
                    ->label('Nom de l’établissement')
                    ->maxLength(255),
                TextInput::make('siret')
                    ->label('SIRET')
                    ->maxLength(20),
                Toggle::make('is_head_office')
                    ->label('Siège social'),
            ]),
            SchemaView::make('filament.pages.clients.partials.insee-establishment-lookup')
                ->columnSpanFull()
                ->viewData(static fn (ViewClientPage $livewire): array => [
                    'inseeEstablishmentLookup' => [
                        'status' => $livewire->inseeEstablishmentLookupStatus,
                        'message' => $livewire->inseeEstablishmentLookupMessage,
                        'suggestion' => $livewire->inseeEstablishmentSuggestion,
                    ],
                    'inseeEstablishmentComparisonRows' => $livewire->inseeEstablishmentComparisonRows(),
                    'inseeEstablishmentPendingReplacements' => $livewire->inseeEstablishmentPendingReplacements,
                    'inseeEstablishmentApplicationResult' => $livewire->inseeEstablishmentApplicationResult,
                    'inseeEstablishmentFieldLabels' => $livewire->inseeEstablishmentFieldLabels(),
                    'canUseInseeEstablishmentLookup' => $livewire->canUseInseeEstablishmentLookup(),
                ]),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function contactSchema(): array
    {
        return [
            Grid::make(2)->schema([
                Select::make('client_establishment_id')
                    ->label('Rattachement')
                    ->options(fn (): array => $this->establishmentOptions())
                    ->placeholder('Client (direct)')
                    ->native(false),
                TextInput::make('title')
                    ->label('Civilité')
                    ->maxLength(30),
                TextInput::make('first_name')
                    ->label('Prénom')
                    ->maxLength(100),
                TextInput::make('last_name')
                    ->label('Nom')
                    ->required()
                    ->maxLength(100),
                TextInput::make('job_title')
                    ->label('Fonction')
                    ->maxLength(150),
                Toggle::make('is_primary')
                    ->label('Contact principal'),
            ]),
            Repeater::make('methods')
                ->label('Moyens de communication')
                ->schema([
                    Hidden::make('id'),
                    Select::make('channel')
                        ->label('Canal')
                        ->options([
                            'email' => 'E-mail',
                            'phone' => 'Téléphone',
                            'fax' => 'Fax',
                            'website' => 'Site internet',
                            'other' => 'Autre',
                        ])
                        ->required()
                        ->native(false),
                    TextInput::make('type')
                        ->label('Type')
                        ->maxLength(40),
                    TextInput::make('value')
                        ->label('Valeur')
                        ->required()
                        ->maxLength(255),
                    Toggle::make('is_primary')
                        ->label('Principal'),
                ])
                ->columns(4)
                ->defaultItems(0)
                ->addActionLabel('Ajouter un moyen de communication')
                ->deletable(false)
                ->reorderable(false),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function addressSchema(): array
    {
        return [
            Grid::make(2)->schema([
                Select::make('client_establishment_id')
                    ->label('Rattachement')
                    ->options(fn (): array => $this->establishmentOptions())
                    ->placeholder('Client (direct)')
                    ->native(false),
                TextInput::make('label')
                    ->label('Libellé')
                    ->maxLength(100),
                TextInput::make('line_1')
                    ->label('Ligne 1')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                TextInput::make('line_2')
                    ->label('Ligne 2')
                    ->maxLength(255)
                    ->columnSpanFull(),
                TextInput::make('line_3')
                    ->label('Ligne 3')
                    ->maxLength(255)
                    ->columnSpanFull(),
                TextInput::make('postal_code')
                    ->label('Code postal')
                    ->maxLength(20),
                TextInput::make('city')
                    ->label('Ville')
                    ->maxLength(150),
                TextInput::make('region')
                    ->label('Région')
                    ->maxLength(150),
                TextInput::make('country_code')
                    ->label('Code pays')
                    ->default('FR')
                    ->maxLength(2),
                TextInput::make('country')
                    ->label('Pays')
                    ->default('France')
                    ->maxLength(100),
            ]),
            Repeater::make('types')
                ->label('Types d’adresse')
                ->schema([
                    Hidden::make('id'),
                    Select::make('client_address_type_id')
                        ->label('Type')
                        ->options(fn (): array => ClientAddressType::query()
                            ->where('is_active', true)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->required()
                        ->native(false),
                    Toggle::make('is_primary')
                        ->label('Adresse principale pour ce type'),
                ])
                ->columns(2)
                ->defaultItems(0)
                ->addActionLabel('Ajouter un type d’adresse')
                ->reorderable(false),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function establishmentOptions(): array
    {
        return $this->record->establishments
            ->mapWithKeys(fn (ClientEstablishment $establishment): array => [
                $establishment->getKey() => $establishment->name ?: 'Établissement #'.$establishment->getKey(),
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function resolveEstablishmentArgument(array $arguments): ClientEstablishment
    {
        return $this->record->establishments()
            ->whereKey($this->establishmentIdArgument($arguments))
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function resolveContactArgument(array $arguments): ClientContact
    {
        return $this->record->allContacts()
            ->with('methods')
            ->whereKey($this->contactIdArgument($arguments))
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function resolveAddressArgument(array $arguments): ClientAddress
    {
        return $this->record->allAddresses()
            ->with(['typeAssignments.addressType'])
            ->whereKey($this->addressIdArgument($arguments))
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function establishmentIdArgument(array $arguments): int
    {
        return (int) ($arguments['establishment'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function contactIdArgument(array $arguments): int
    {
        return (int) ($arguments['contact'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function addressIdArgument(array $arguments): int
    {
        return (int) ($arguments['address'] ?? 0);
    }

    /**
     * @param  array<string, string>  $fieldMap
     */
    private function rethrowActionValidation(ValidationException $exception, array $fieldMap = []): never
    {
        $index = array_key_last($this->mountedActions);
        $statePath = is_int($index) ? "mountedActions.{$index}.data" : 'data';

        ClientFormErrors::rethrow($exception, $statePath, $fieldMap);
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function refreshClientRecord(): void
    {
        $client = Client::withArchived()
            ->with($this->clientRelations())
            ->whereKey($this->record->getKey())
            ->first();

        if (! $client instanceof Client) {
            abort(404);
        }

        if ($client->archived_at !== null && ! (Auth::user()?->can('clients.archives.view') ?? false)) {
            $this->redirect(ClientsPage::getUrl());

            return;
        }

        $this->record = $client;
    }

    /**
     * @return array<int, string>
     */
    private function clientRelations(): array
    {
        $relations = [
            'companyDetails',
            'individualDetails',
            'establishments.addresses.types',
            'addresses.types',
        ];

        if ($this->canViewNotes()) {
            $relations[] = 'notes.user';
        }

        if ($this->canViewCommercialConditions()) {
            $relations[] = 'commercialConditions';
        }

        if ($this->canViewContacts()) {
            $relations = array_merge($relations, [
                'allContacts.methods',
                'allContacts.functions',
                'allContacts.establishment',
            ]);
        }

        return $relations;
    }

    private function canViewContacts(): bool
    {
        return Auth::user()?->can('clients.contacts.view') ?? false;
    }

    private function canViewNotes(): bool
    {
        return Auth::user()?->can('clients.contacts.view') ?? false;
    }

    private function canViewInteractions(): bool
    {
        return Auth::user()?->can('clients.interactions.view') ?? false;
    }

    private function canCreateInteraction(): bool
    {
        return $this->canViewInteractions()
            && ! $this->clientIsReadOnly()
            && (Auth::user()?->can('clients.interactions.create') ?? false);
    }

    private function canViewCommercialConditions(): bool
    {
        return Auth::user()?->can('clients.conditions_commerciales.view') ?? false;
    }

    private function canCreateCommercialCondition(): bool
    {
        return $this->canViewCommercialConditions()
            && $this->commercialCondition() === null
            && ! $this->clientIsReadOnly()
            && (Auth::user()?->can('clients.conditions_commerciales.create') ?? false);
    }

    private function canUpdateCommercialCondition(): bool
    {
        return $this->canViewCommercialConditions()
            && $this->commercialCondition() instanceof ClientCommercialCondition
            && ! $this->clientIsReadOnly()
            && (Auth::user()?->can('clients.conditions_commerciales.update') ?? false);
    }

    private function commercialCondition(): ?ClientCommercialCondition
    {
        return $this->record->commercialConditions;
    }

    /**
     * @return array<int|string, string>
     */
    private function commercialConditionBillingAddressOptions(): array
    {
        $establishmentIds = ClientEstablishment::query()
            ->where('client_id', $this->record->getKey())
            ->select('id');

        return ClientAddress::query()
            ->where(function (Builder $query) use ($establishmentIds): void {
                $query->where('client_id', $this->record->getKey())
                    ->orWhereIn('client_establishment_id', $establishmentIds);
            })
            ->orderBy('label')
            ->orderBy('line_1')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (ClientAddress $address): array => [
                $address->getKey() => $this->commercialConditionAddressLabel($address),
            ])
            ->all();
    }

    private function commercialConditionAddressLabel(ClientAddress $address): string
    {
        $title = trim((string) ($address->label ?: $address->line_1));
        $location = trim((string) $address->postal_code.' '.(string) $address->city);
        $parts = array_values(array_filter(
            [$title, $location],
            static fn (string $part): bool => $part !== '',
        ));

        return $parts === [] ? 'Adresse #'.$address->getKey() : implode(' — ', $parts);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeCommercialConditionData(array $data): array
    {
        unset($data['archived_billing_address_id'], $data['clear_archived_billing_address']);

        return $this->normalizeCommercialConditionDiscountPair($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeCommercialConditionUpdateData(array $data): array
    {
        $archivedBillingAddressId = (int) ($data['archived_billing_address_id'] ?? 0);
        $clearArchivedBillingAddress = (bool) ($data['clear_archived_billing_address'] ?? false);

        unset($data['archived_billing_address_id'], $data['clear_archived_billing_address']);

        if ($archivedBillingAddressId > 0
            && ! $clearArchivedBillingAddress
            && array_key_exists('billing_address_id', $data)
            && $data['billing_address_id'] === null) {
            unset($data['billing_address_id']);
        }

        return $this->normalizeCommercialConditionDiscountPair($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeCommercialConditionDiscountPair(array $data): array
    {
        if (array_key_exists('discount_type', $data) || array_key_exists('discount_value', $data)) {
            $data['discount_type'] = $data['discount_type'] ?? null;
            $data['discount_value'] = $data['discount_value'] ?? null;
        }

        return $data;
    }

    private function canCreateNote(): bool
    {
        return $this->canViewNotes() && $this->canUpdateClient();
    }

    private function canMergeClient(): bool
    {
        return $this->record->archived_at === null
            && ! $this->isMergedClient()
            && (Auth::user()?->can('clients.clients.merge') ?? false);
    }

    private function canUpdateClient(): bool
    {
        return $this->record->archived_at === null
            && ! $this->isMergedClient()
            && (Auth::user()?->can('clients.clients.update') ?? false);
    }

    private function canCreateContact(): bool
    {
        return $this->record->archived_at === null
            && ! $this->isMergedClient()
            && (Auth::user()?->can('clients.contacts.create') ?? false);
    }

    private function canUpdateContact(): bool
    {
        return $this->record->archived_at === null
            && ! $this->isMergedClient()
            && (Auth::user()?->can('clients.contacts.update') ?? false);
    }

    public function canEditEstablishment(ClientEstablishment $establishment): bool
    {
        return $establishment->archived_at === null && $this->canUpdateClient();
    }

    public function canEditContact(ClientContact $contact): bool
    {
        return $contact->archived_at === null
            && $this->canUpdateContact()
            && ! $this->contactParentIsReadOnly($contact);
    }

    public function canEditAddress(ClientAddress $address): bool
    {
        return $address->archived_at === null
            && $this->canUpdateClient()
            && ! $this->addressParentIsReadOnly($address);
    }

    public function canArchiveEstablishment(ClientEstablishment $establishment): bool
    {
        return (Auth::user()?->can('clients.clients.archive') ?? false)
            && $establishment->archived_at === null
            && ! $this->clientIsReadOnly();
    }

    public function canRestoreEstablishment(ClientEstablishment $establishment): bool
    {
        return $this->canViewArchives()
            && (Auth::user()?->can('clients.clients.restore') ?? false)
            && $establishment->archived_at !== null
            && ! $this->clientIsReadOnly();
    }

    public function canArchiveContact(ClientContact $contact): bool
    {
        return (Auth::user()?->can('clients.contacts.archive') ?? false)
            && $contact->archived_at === null
            && ! $this->contactParentIsReadOnly($contact);
    }

    public function canRestoreContact(ClientContact $contact): bool
    {
        return $this->canViewArchives()
            && (Auth::user()?->can('clients.contacts.restore') ?? false)
            && $contact->archived_at !== null
            && ! $this->contactParentIsReadOnly($contact);
    }

    public function canArchiveAddress(ClientAddress $address): bool
    {
        return (Auth::user()?->can('clients.clients.archive') ?? false)
            && $address->archived_at === null
            && ! $this->addressParentIsReadOnly($address);
    }

    public function canRestoreAddress(ClientAddress $address): bool
    {
        return $this->canViewArchives()
            && (Auth::user()?->can('clients.clients.restore') ?? false)
            && $address->archived_at !== null
            && ! $this->addressParentIsReadOnly($address);
    }

    private function clientIsReadOnly(): bool
    {
        return $this->record->archived_at !== null || $this->isMergedClient();
    }

    private function contactParentIsReadOnly(ClientContact $contact): bool
    {
        if ($this->clientIsReadOnly()) {
            return true;
        }

        return $this->establishmentIsArchived($this->contactEstablishment($contact));
    }

    private function addressParentIsReadOnly(ClientAddress $address): bool
    {
        if ($this->clientIsReadOnly()) {
            return true;
        }

        return $this->establishmentIsArchived($this->addressEstablishment($address));
    }

    private function contactEstablishment(ClientContact $contact): ?ClientEstablishment
    {
        if ($contact->client_establishment_id === null) {
            return null;
        }

        if ($contact->relationLoaded('establishment')
            && $contact->establishment instanceof ClientEstablishment) {
            return $contact->establishment;
        }

        return ClientEstablishment::withArchived()->find($contact->client_establishment_id);
    }

    private function addressEstablishment(ClientAddress $address): ?ClientEstablishment
    {
        if ($address->client_establishment_id === null) {
            return null;
        }

        if ($address->relationLoaded('establishment')
            && $address->establishment instanceof ClientEstablishment) {
            return $address->establishment;
        }

        return ClientEstablishment::withArchived()->find($address->client_establishment_id);
    }

    private function establishmentIsArchived(?ClientEstablishment $establishment): bool
    {
        return $establishment?->archived_at !== null;
    }

    private function notifyValidationFailure(string $title, ValidationException $exception): void
    {
        Notification::make()
            ->danger()
            ->title($title)
            ->body($exception->getMessage())
            ->send();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function findEstablishmentForLifecycle(array $arguments): ?ClientEstablishment
    {
        return ClientEstablishment::withArchived()
            ->whereKey($this->establishmentIdArgument($arguments))
            ->where('client_id', $this->record->getKey())
            ->first();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function resolveEstablishmentForLifecycle(array $arguments): ClientEstablishment
    {
        return ClientEstablishment::withArchived()
            ->whereKey($this->establishmentIdArgument($arguments))
            ->where('client_id', $this->record->getKey())
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function findContactForLifecycle(array $arguments): ?ClientContact
    {
        return $this->contactLifecycleQuery()
            ->whereKey($this->contactIdArgument($arguments))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function resolveContactForLifecycle(array $arguments): ClientContact
    {
        return $this->contactLifecycleQuery()
            ->whereKey($this->contactIdArgument($arguments))
            ->firstOrFail();
    }

    /**
     * @return Builder<ClientContact>
     */
    private function contactLifecycleQuery(): Builder
    {
        $establishmentIds = ClientEstablishment::withArchived()
            ->where('client_id', $this->record->getKey())
            ->select('id');

        return ClientContact::withArchived()
            ->where(function (Builder $query) use ($establishmentIds): void {
                $query->where('client_id', $this->record->getKey())
                    ->orWhereIn('client_establishment_id', $establishmentIds);
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function findAddressForLifecycle(array $arguments): ?ClientAddress
    {
        return $this->addressLifecycleQuery()
            ->whereKey($this->addressIdArgument($arguments))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function resolveAddressForLifecycle(array $arguments): ClientAddress
    {
        return $this->addressLifecycleQuery()
            ->whereKey($this->addressIdArgument($arguments))
            ->firstOrFail();
    }

    /**
     * @return Builder<ClientAddress>
     */
    private function addressLifecycleQuery(): Builder
    {
        $establishmentIds = ClientEstablishment::withArchived()
            ->where('client_id', $this->record->getKey())
            ->select('id');

        return ClientAddress::withArchived()
            ->where(function (Builder $query) use ($establishmentIds): void {
                $query->where('client_id', $this->record->getKey())
                    ->orWhereIn('client_establishment_id', $establishmentIds);
            });
    }

    private function canArchiveClient(): bool
    {
        return (Auth::user()?->can('clients.clients.archive') ?? false)
            && $this->record->archived_at === null
            && ! $this->isMergedClient();
    }

    private function canRestoreClient(): bool
    {
        $actor = Auth::user();

        return $actor !== null
            && $actor->can('clients.clients.restore')
            && $actor->can('clients.archives.view')
            && $this->record->archived_at !== null
            && ! $this->isMergedClient();
    }

    private function isMergedClient(): bool
    {
        return $this->record->merged_into_client_id !== null
            || $this->record->merged_at !== null;
    }
}
