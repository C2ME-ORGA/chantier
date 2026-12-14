<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Normalizers\PhoneNormalizer;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use App\Filament\Pages\Clients\ClientDossierPresenter;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ClientsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.clients.list';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationLabel = 'Clients';

    protected static string|\UnitEnum|null $navigationGroup = 'Gestion commerciale';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'clients';

    public static function canAccess(): bool
    {
        return Auth::user()?->can('clients.clients.view') ?? false;
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.clients.partials.list-header');
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('Nouveau client')
                ->icon('heroicon-o-plus')
                ->url(CreateClientPage::getUrl())
                ->visible(fn (): bool => Auth::user()?->can('clients.clients.create') ?? false),
        ];
    }

    public function table(Table $table): Table
    {
        $canViewContacts = Auth::user()?->can('clients.contacts.view') ?? false;

        $relations = [
            'companyDetails',
            'individualDetails',
            'establishments',
            'allAddresses.typeAssignments',
        ];

        if ($canViewContacts) {
            $relations[] = 'allContacts.methods';
        }

        $columns = [
            TextColumn::make('reference')
                ->label('Référence')
                ->searchable()
                ->sortable()
                ->weight('bold')
                ->color('primary')
                ->url(fn (Client $record): string => ViewClientPage::getUrl(['client' => $record->getKey()])),
            TextColumn::make('type')
                ->label('Type')
                ->badge()
                ->grow(false)
                ->formatStateUsing(fn (?string $state): string => ClientDossierPresenter::typeLabel($state))
                ->color(fn (?string $state): string => ClientDossierPresenter::typeColor($state))
                ->sortable(),
            TextColumn::make('archive_state')
                ->label('État')
                ->badge()
                ->grow(false)
                ->state(fn (Client $record): string => ClientDossierPresenter::statusLabel($record))
                ->color(fn (Client $record): string => ClientDossierPresenter::statusColor($record)),
            TextColumn::make('display_name')
                ->label('Client')
                ->state(fn (Client $record): string => ClientDossierPresenter::listDisplayName($record))
                ->weight('medium')
                ->wrap()
                ->searchable(query: function (Builder $query, string $search): Builder {
                    return $query->where(function (Builder $query) use ($search): void {
                        $query->whereHas('companyDetails', fn (Builder $q): Builder => $q
                            ->where('legal_name', 'like', "%{$search}%")
                            ->orWhere('trade_name', 'like', "%{$search}%"))
                            ->orWhereHas('individualDetails', fn (Builder $q): Builder => $q
                                ->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%"));
                    });
                }),
            TextColumn::make('companyDetails.siren')
                ->label('SIREN')
                ->visibleFrom('lg')
                ->searchable(query: function (Builder $query, string $search): Builder {
                    try {
                        $normalizedSearch = (new SirenNormalizer)->normalize($search);
                    } catch (InvalidArgumentException) {
                        $normalizedSearch = null;
                    }

                    return $query->whereHas('companyDetails', function (Builder $details) use ($search, $normalizedSearch): void {
                        $details->where(function (Builder $q) use ($search, $normalizedSearch): void {
                            $q->where('siren', 'like', "%{$search}%");

                            if ($normalizedSearch !== null) {
                                $q->orWhere('siren', 'like', "%{$normalizedSearch}%");
                            }
                        });
                    });
                })
                ->placeholder('—')
                ->toggleable()
                ->visibleFrom('lg'),
            TextColumn::make('establishment_siret')
                ->label('SIRET')
                ->visibleFrom('xl')
                ->state(fn (Client $record): ?string => data_get($record->establishments->firstWhere('is_head_office', true), 'siret')
                    ?? $record->establishments->first()?->siret)
                ->searchable(query: function (Builder $query, string $search): Builder {
                    try {
                        $normalizedSearch = (new SiretNormalizer)->normalize($search);
                    } catch (InvalidArgumentException) {
                        $normalizedSearch = null;
                    }

                    return $query->whereHas('establishments', function (Builder $q) use ($search, $normalizedSearch): void {
                        $q->where(function (Builder $q) use ($search, $normalizedSearch): void {
                            $q->where('siret', 'like', "%{$search}%");

                            if ($normalizedSearch !== null) {
                                $q->orWhere('siret', 'like', "%{$normalizedSearch}%");
                            }
                        });
                    });
                })
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('main_city')
                ->label('Ville')
                ->state(fn (Client $record): ?string => data_get(
                    $record->allAddresses->first(fn ($address) => $address->typeAssignments->contains(fn ($assignment) => $assignment->is_primary)),
                    'city',
                ) ?? data_get($record->allAddresses->first(), 'city'))
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('allAddresses', fn (Builder $q): Builder => $q->where('city', 'like', "%{$search}%")))
                ->placeholder('—')
                ->visibleFrom('md')
                ->wrap(),
        ];

        if ($canViewContacts) {
            $columns[] = TextColumn::make('primary_phone')
                ->label('Téléphone')
                ->state(fn (Client $record): ?string => data_get(
                    $record->allContacts->flatMap(fn ($contact) => $contact->methods)->first(fn ($method) => $method->channel === 'phone' && $method->is_primary),
                    'value',
                ) ?? data_get(
                    $record->allContacts->flatMap(fn ($contact) => $contact->methods)->firstWhere('channel', 'phone'),
                    'value',
                ))
                ->searchable(query: function (Builder $query, string $search): Builder {
                    $normalizedSearch = (new PhoneNormalizer)->normalize($search);

                    return $query->whereHas('allContacts.methods', function (Builder $q) use ($search, $normalizedSearch): Builder {
                        return $q
                            ->where('channel', 'phone')
                            ->where(function (Builder $q) use ($search, $normalizedSearch): void {
                                $q->where('value', 'like', "%{$search}%");

                                if ($normalizedSearch !== '') {
                                    $q->orWhere('value', 'like', "%{$normalizedSearch}%");
                                }
                            });
                    });
                })
                ->placeholder('—')
                ->toggleable()
                ->visibleFrom('lg');

            $columns[] = TextColumn::make('primary_email')
                ->label('E-mail')
                ->state(fn (Client $record): ?string => data_get(
                    $record->allContacts->flatMap(fn ($contact) => $contact->methods)->first(fn ($method) => $method->channel === 'email' && $method->is_primary),
                    'value',
                ) ?? data_get(
                    $record->allContacts->flatMap(fn ($contact) => $contact->methods)->firstWhere('channel', 'email'),
                    'value',
                ))
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('allContacts.methods', fn (Builder $q): Builder => $q->where('channel', 'email')->where('value', 'like', "%{$search}%")))
                ->placeholder('—')
                ->toggleable()
                ->visibleFrom('lg')
                ->wrap();
        }

        $canViewArchives = self::canViewArchives();

        return $table
            ->query(Client::query()->with($relations))
            ->columns($columns)
            ->filters([
                SelectFilter::make('archive_state')
                    ->label('État du client')
                    ->options($canViewArchives
                        ? [
                            'active' => 'Actifs',
                            'archived' => 'Archivés',
                            'all' => 'Tous',
                        ]
                        : [
                            'active' => 'Actifs',
                        ])
                    ->default('active')
                    ->query(function (Builder $query, array $data) use ($canViewArchives): Builder {
                        $state = $data['value'] ?? 'active';

                        if (! is_string($state) || ! in_array($state, ['active', 'archived', 'all'], true)) {
                            throw new AuthorizationException('État de consultation invalide.');
                        }

                        if ($state !== 'active' && ! $canViewArchives) {
                            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les archives clients.');
                        }

                        return match ($state) {
                            'archived' => $query->withoutGlobalScope('active')->whereNotNull('archived_at'),
                            'all' => $query->withoutGlobalScope('active'),
                            default => $query,
                        };
                    }),
                SelectFilter::make('type')
                    ->label('Type de client')
                    ->options([
                        'company' => 'Entreprise',
                        'individual' => 'Particulier',
                    ]),
            ], FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns([
                'default' => 1,
                'sm' => 2,
            ])
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->label('Filtres')
                ->icon('heroicon-o-funnel'))
            ->searchPlaceholder('Rechercher un client…')
            ->stackedOnMobile()
            ->recordActions([
                Action::make('view')
                    ->label('Consulter')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Client $record): string => ViewClientPage::getUrl(['client' => $record->getKey()])),
                Action::make('archive')
                    ->label('Archiver')
                    ->icon('heroicon-o-archive-box')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Archiver ce client ?')
                    ->modalDescription('Le client sera conservé et retiré des listes actives. Ses données associées ne seront pas archivées automatiquement.')
                    ->modalSubmitActionLabel('Archiver')
                    ->visible(fn (Client $record): bool => self::canArchiveClient($record))
                    ->action(function (Client $record): void {
                        try {
                            app(ArchiveClient::class)->handle($this->actor(), $record);
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->danger()
                                ->title('Archivage impossible')
                                ->body($exception->getMessage())
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title('Client archivé')
                            ->send();

                        $this->flushCachedTableRecords();
                    }),
            ])
            ->recordActionsColumnLabel('Actions')
            ->defaultSort('reference')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Aucun client')
            ->emptyStateDescription('Aucun client ne correspond à votre recherche ou à vos filtres.')
            ->emptyStateIcon('heroicon-o-building-office-2');
    }

    private static function canViewArchives(): bool
    {
        return Auth::user()?->can('clients.archives.view') ?? false;
    }

    private static function canArchiveClient(Client $client): bool
    {
        return (Auth::user()?->can('clients.clients.archive') ?? false)
            && $client->archived_at === null
            && ! self::isMerged($client);
    }

    private static function isMerged(Client $client): bool
    {
        return $client->merged_into_client_id !== null || $client->merged_at !== null;
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
