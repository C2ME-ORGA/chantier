<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\AddClientNote;
use App\Domains\Clients\Actions\CreateClientAddress;
use App\Domains\Clients\Actions\CreateClientContact;
use App\Domains\Clients\Actions\CreateClientEstablishment;
use App\Domains\Clients\Actions\UpdateClientAddress;
use App\Domains\Clients\Actions\UpdateClientContact;
use App\Domains\Clients\Actions\UpdateClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Filament\Pages\Clients\ClientFormErrors;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

class ViewClientPage extends Page
{
    protected string $view = 'filament.pages.clients.view';

    protected static ?string $slug = 'clients/{client}/consultation';

    protected static bool $shouldRegisterNavigation = false;

    #[Url(as: 'tab', history: true)]
    public string $activeTab = 'general';

    public Client $record;

    public function mount(int|string $client): void
    {
        abort_unless(Auth::user()?->can('clients.clients.view'), 403);

        $this->record = Client::query()->with($this->clientRelations())->findOrFail($client);

        if (! $this->canViewContacts() && $this->activeTab === 'contacts') {
            $this->activeTab = 'general';
        }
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

    public function updatedActiveTab(string $tab): void
    {
        $allowedTabs = ['general', 'establishments', 'contacts', 'addresses', 'notes'];

        if (! in_array($tab, $allowedTabs, true)) {
            $this->activeTab = 'general';

            return;
        }

        if ($tab === 'contacts' && ! $this->canViewContacts()) {
            $this->activeTab = 'general';
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        return [
            'client' => $this->record,
            'canViewContacts' => $this->canViewContacts(),
            'canUpdateClient' => $this->canUpdateClient(),
            'canCreateContact' => $this->canCreateContact(),
            'canUpdateContact' => $this->canUpdateContact(),
            'activeTab' => $this->activeTab,
        ];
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
            ->action(function (array $data): void {
                try {
                    app(CreateClientEstablishment::class)->handle($this->actor(), $this->record, $data);
                } catch (ValidationException $exception) {
                    $this->rethrowActionValidation($exception, ['client_id' => 'name']);
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Établissement créé');
    }

    protected function editEstablishmentAction(): Action
    {
        return Action::make('editEstablishment')
            ->label('Modifier l’établissement')
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (): bool => $this->canUpdateClient())
            ->modalHeading('Modifier l’établissement')
            ->modalSubmitActionLabel('Enregistrer')
            ->schema($this->establishmentSchema())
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
            ->visible(fn (): bool => $this->canUpdateContact())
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
            ->visible(fn (): bool => $this->canUpdateClient())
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
            ->visible(fn (): bool => $this->canUpdateClient())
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
                try {
                    app(AddClientNote::class)->handle($this->actor(), $this->record, $data);
                } catch (ValidationException $exception) {
                    $this->rethrowActionValidation($exception);
                }

                $this->refreshClientRecord();
            })
            ->successNotificationTitle('Note ajoutée');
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
        $client = Client::query()
            ->with($this->clientRelations())
            ->whereKey($this->record->getKey())
            ->first();

        if (! $client instanceof Client) {
            abort(404);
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
            'notes.user',
        ];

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

    private function canUpdateClient(): bool
    {
        return Auth::user()?->can('clients.clients.update') ?? false;
    }

    private function canCreateContact(): bool
    {
        return Auth::user()?->can('clients.contacts.create') ?? false;
    }

    private function canUpdateContact(): bool
    {
        return Auth::user()?->can('clients.contacts.update') ?? false;
    }
}
