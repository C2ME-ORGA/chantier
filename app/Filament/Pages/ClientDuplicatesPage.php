<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\DismissClientDuplicateCandidate;
use App\Domains\Clients\Actions\RunClientDuplicateDetection;
use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientDuplicateCandidatePersistenceResult;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Services\ClientDuplicateCandidateReasonsBuilder;
use App\Domains\Clients\Services\ClientDuplicateDetectionProfileProvider;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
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
use Throwable;
use UnexpectedValueException;

class ClientDuplicatesPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.clients.duplicates';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-square-2-stack';

    protected static ?string $navigationLabel = 'Doublons clients';

    protected static string|\UnitEnum|null $navigationGroup = 'Gestion commerciale';

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'clients/doublons';

    public static function canAccess(): bool
    {
        $actor = Auth::user();

        return $actor instanceof User
            && $actor->can('clients.doublons.view')
            && $actor->can('clients.clients.view');
    }

    public function getTitle(): string
    {
        return 'Doublons clients';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.clients.partials.duplicates-header');
    }

    public function mount(): void
    {
        $this->authorizeAccess();
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('detectDuplicates')
                ->label('Lancer une détection')
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->modalHeading('Lancer une détection de doublons ?')
                ->modalDescription('Cette opération recherche des propositions de doublons. Elle ne fusionne aucun client, ne modifie pas les fiches et laisse les propositions déjà rejetées dans leur état.')
                ->modalSubmitActionLabel('Lancer la détection')
                ->schema($this->canViewArchives() ? [
                    Toggle::make('include_archived')
                        ->label('Inclure les clients archivés')
                        ->helperText('Cette option nécessite l’autorisation de consultation des archives.')
                        ->default(false),
                ] : [])
                ->visible(fn (): bool => $this->canDetectDuplicates())
                ->action(function (array $data = []): void {
                    $this->runDuplicateDetection($data);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $canViewArchives = $this->canViewArchives();
        $canViewContacts = $this->canViewContacts();

        return $table
            ->query(fn (): Builder => $this->candidateQuery())
            ->columns([
                TextColumn::make('client_a')
                    ->label('Client A')
                    ->state(fn (ClientDuplicateCandidate $record): string => $this->clientReference($record->client))
                    ->description(fn (ClientDuplicateCandidate $record): ?string => $this->clientIdentity($record->client))
                    ->weight('bold')
                    ->color('primary')
                    ->wrap()
                    ->url(fn (ClientDuplicateCandidate $record): ?string => $this->clientUrl($record->client))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $this->applyClientSearch($query, $search)),
                TextColumn::make('client_b')
                    ->label('Client B')
                    ->state(fn (ClientDuplicateCandidate $record): string => $this->clientReference($record->candidateClient))
                    ->description(fn (ClientDuplicateCandidate $record): ?string => $this->clientIdentity($record->candidateClient))
                    ->weight('bold')
                    ->color('primary')
                    ->wrap()
                    ->url(fn (ClientDuplicateCandidate $record): ?string => $this->clientUrl($record->candidateClient)),
                ...($canViewContacts ? [
                    TextColumn::make('score')
                        ->label('Score')
                        ->state(fn (ClientDuplicateCandidate $record): string => $this->formatScore($record->score))
                        ->wrap()
                        ->sortable(query: function (Builder $query, string $direction): Builder {
                            $direction = $direction === 'desc' ? 'desc' : 'asc';

                            return $query
                                ->orderByRaw('score IS NULL')
                                ->orderBy('score', $direction)
                                ->orderByDesc('id');
                        }),
                    TextColumn::make('level')
                        ->label('Niveau')
                        ->badge()
                        ->state(fn (ClientDuplicateCandidate $record): string => $this->levelValue($record))
                        ->formatStateUsing(fn (string $state): string => $this->levelLabel($state))
                        ->color(fn (string $state): string => $this->levelColor($state)),
                ] : []),
                TextColumn::make('fusionability')
                    ->label('Fusionabilité')
                    ->badge()
                    ->state(fn (ClientDuplicateCandidate $record): string => $this->fusionabilityValue($record))
                    ->formatStateUsing(fn (string $state): string => $this->fusionabilityLabel($state))
                    ->color(fn (string $state): string => $this->fusionabilityColor($state)),
                TextColumn::make('status')
                    ->label('Statut')
                    ->badge()
                    ->state(fn (ClientDuplicateCandidate $record): string => $this->statusValue($record))
                    ->formatStateUsing(fn (string $state): string => $this->statusLabel($state))
                    ->color(fn (string $state): string => $state === ClientDuplicateCandidateStatus::Dismissed->value ? 'gray' : 'success'),
                TextColumn::make('detected_at')
                    ->label('Détection')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('state_indicators')
                    ->label('État')
                    ->badge()
                    ->state(fn (ClientDuplicateCandidate $record): array => $this->stateIndicators($record))
                    ->color(fn (string $state): string => str_contains($state, 'fusionné') ? 'danger' : 'warning'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Statut')
                    ->options([
                        ClientDuplicateCandidateStatus::Open->value => 'Ouverts',
                        ClientDuplicateCandidateStatus::Dismissed->value => 'Rejetés',
                        'all' => 'Tous',
                    ])
                    ->default(ClientDuplicateCandidateStatus::Open->value)
                    ->selectablePlaceholder(false)
                    ->query(function (Builder $query, array $data): Builder {
                        $state = $data['value'] ?? ClientDuplicateCandidateStatus::Open->value;

                        if (! is_string($state)) {
                            return $query->where('status', ClientDuplicateCandidateStatus::Open->value);
                        }

                        return match ($state) {
                            ClientDuplicateCandidateStatus::Dismissed->value => $query->where('status', ClientDuplicateCandidateStatus::Dismissed->value),
                            'all' => $query,
                            default => $query->where('status', ClientDuplicateCandidateStatus::Open->value),
                        };
                    }),
                ...($canViewContacts ? [
                    SelectFilter::make('level')
                        ->label('Niveau')
                        ->options([
                            'all' => 'Tous',
                            ...collect(ClientDuplicateLevel::cases())
                                ->mapWithKeys(fn (ClientDuplicateLevel $level): array => [$level->value => $level->label()])
                                ->all(),
                        ])
                        ->default('all')
                        ->selectablePlaceholder(false)
                        ->query(function (Builder $query, array $data): Builder {
                            $state = $data['value'] ?? 'all';

                            if (! is_string($state) || $state === 'all') {
                                return $query;
                            }

                            $level = ClientDuplicateLevel::tryFrom($state);

                            return $level === null ? $query : $query->where('level', $level->value);
                        }),
                ] : []),
                ...($canViewArchives ? [
                    SelectFilter::make('archive_scope')
                        ->label('Archives')
                        ->options([
                            'without_archived' => 'Sans client archivé',
                            'with_archived' => 'Avec client archivé',
                            'all' => 'Tous',
                        ])
                        ->default('without_archived')
                        ->selectablePlaceholder(false)
                        ->query(function (Builder $query, array $data): Builder {
                            $state = $data['value'] ?? 'without_archived';

                            if (! is_string($state) || ! in_array($state, ['without_archived', 'with_archived', 'all'], true)) {
                                throw new AuthorizationException('Filtre de consultation des archives invalide.');
                            }

                            if ($state !== 'without_archived' && ! $this->canViewArchives()) {
                                throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les archives clients.');
                            }

                            return match ($state) {
                                'with_archived' => $query->where(function (Builder $query): void {
                                    $query->whereHas('client', fn (Builder $clientQuery): Builder => $clientQuery
                                        ->withoutGlobalScope('active')
                                        ->whereNotNull('archived_at'))
                                        ->orWhereHas('candidateClient', fn (Builder $clientQuery): Builder => $clientQuery
                                            ->withoutGlobalScope('active')
                                            ->whereNotNull('archived_at'));
                                }),
                                'all' => $query,
                                default => $query->whereHas('client')->whereHas('candidateClient'),
                            };
                        }),
                ] : []),
            ], FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns([
                'default' => 1,
                'sm' => 3,
            ])
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->label('Filtres')
                ->icon('heroicon-o-funnel'))
            ->searchPlaceholder('Rechercher un doublon…')
            ->stackedOnMobile()
            ->recordActions([
                Action::make('compare')
                    ->label('Comparer')
                    ->icon('heroicon-o-arrows-right-left')
                    ->url(fn (ClientDuplicateCandidate $record): string => ViewClientDuplicatePage::getUrl([
                        'candidate' => $record->getKey(),
                    ])),
                Action::make('dismiss')
                    ->label('Rejeter')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Rejeter cette proposition de doublon ?')
                    ->modalDescription('Le rejet ne fusionne pas les clients. Les deux fiches restent inchangées ; seule la proposition est conservée avec le statut « rejeté ».')
                    ->modalSubmitActionLabel('Rejeter')
                    ->visible(fn (ClientDuplicateCandidate $record): bool => $this->canDismissCandidate($record))
                    ->action(function (ClientDuplicateCandidate $record): void {
                        $this->authorizeAccess();

                        try {
                            $dismissed = app(DismissClientDuplicateCandidate::class)->handle($this->actor(), $record);
                        } catch (AuthorizationException|ValidationException|UnexpectedValueException $exception) {
                            Notification::make()
                                ->danger()
                                ->title('Rejet impossible')
                                ->body($exception->getMessage())
                                ->send();

                            return;
                        }

                        if (! $dismissed) {
                            Notification::make()
                                ->warning()
                                ->title('Proposition déjà rejetée')
                                ->body('Cette proposition a déjà été rejetée.')
                                ->send();

                            $this->flushCachedTableRecords();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title('Proposition rejetée')
                            ->send();

                        $this->flushCachedTableRecords();
                    }),
            ])
            ->recordActionsColumnLabel('Actions')
            ->defaultSort(fn (Builder $query): Builder => $this->canViewContacts()
                ? $query
                    ->orderByRaw('score IS NULL')
                    ->orderByDesc('score')
                    ->orderByDesc('detected_at')
                    ->orderByDesc('id')
                : $query
                    ->orderByDesc('detected_at')
                    ->orderByDesc('id'))
            ->emptyState(fn (): View => view('filament.pages.clients.partials.duplicates-empty-state'))
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25);
    }

    /**
     * @return Builder<ClientDuplicateCandidate>
     */
    private function candidateQuery(): Builder
    {
        $this->authorizeAccess();

        $canViewArchives = $this->canViewArchives();
        $clientRelations = ['companyDetails', 'individualDetails'];
        $clientRelations['mergedInto'] = $canViewArchives
            ? static fn ($query) => $query->withoutGlobalScope('active')
            : static fn ($query) => $query;

        $loadClient = function ($query) use ($canViewArchives, $clientRelations): void {
            if ($canViewArchives) {
                $query->withoutGlobalScope('active');
            }

            $query->with($clientRelations);
        };

        $query = ClientDuplicateCandidate::query()
            ->with([
                'client' => $loadClient,
                'candidateClient' => $loadClient,
            ]);

        if (! $canViewArchives) {
            $query->whereHas('client')->whereHas('candidateClient');
        }

        return $query;
    }

    /**
     * @param  Builder<ClientDuplicateCandidate>  $query
     * @return Builder<ClientDuplicateCandidate>
     */
    private function applyClientSearch(Builder $query, string $search): Builder
    {
        $includeArchived = $this->canViewArchives();

        return $query->where(function (Builder $query) use ($search, $includeArchived): void {
            $query
                ->whereHas('client', fn (Builder $clientQuery): Builder => $this->applyClientIdentitySearch($clientQuery, $search, $includeArchived))
                ->orWhereHas('candidateClient', fn (Builder $clientQuery): Builder => $this->applyClientIdentitySearch($clientQuery, $search, $includeArchived));
        });
    }

    /**
     * @param  Builder<Client>  $query
     * @return Builder<Client>
     */
    private function applyClientIdentitySearch(Builder $query, string $search, bool $includeArchived): Builder
    {
        if ($includeArchived) {
            $query->withoutGlobalScope('active');
        }

        return $query->where(function (Builder $query) use ($search): void {
            $query
                ->where('reference', 'like', "%{$search}%")
                ->orWhereHas('companyDetails', function (Builder $company) use ($search): void {
                    $company
                        ->where('legal_name', 'like', '%'.$search.'%')
                        ->orWhere('trade_name', 'like', '%'.$search.'%');
                })
                ->orWhereHas('individualDetails', function (Builder $individual) use ($search): void {
                    $individual
                        ->where('first_name', 'like', '%'.$search.'%')
                        ->orWhere('last_name', 'like', '%'.$search.'%');
                });
        });
    }

    private function authorizeAccess(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    private function canViewArchives(): bool
    {
        return Auth::user()?->can('clients.archives.view') ?? false;
    }

    private function canViewContacts(): bool
    {
        return Auth::user()?->can('clients.contacts.view') ?? false;
    }

    private function canDetectDuplicates(): bool
    {
        return Auth::user()?->can('clients.doublons.detect') ?? false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function runDuplicateDetection(array $data): void
    {
        $this->authorizeAccess();

        $mode = $this->canViewArchives() && (bool) ($data['include_archived'] ?? false)
            ? ClientComparisonMode::Archives
            : ClientComparisonMode::Active;

        try {
            $result = app(RunClientDuplicateDetection::class)->handle(
                $this->actor(),
                app(ClientDuplicateDetectionProfileProvider::class)->profiles($mode),
                $mode,
            );
        } catch (AuthorizationException $exception) {
            Notification::make()
                ->danger()
                ->title('Détection non autorisée')
                ->body($exception->getMessage())
                ->send();

            return;
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->danger()
                ->title('Détection impossible')
                ->body('La détection n’a pas pu être exécutée.')
                ->send();

            return;
        }

        $this->notifyDuplicateDetectionResult($result);
        $this->flushCachedTableRecords();
    }

    private function notifyDuplicateDetectionResult(ClientDuplicateCandidatePersistenceResult $result): void
    {
        $body = sprintf(
            '%d créée(s), %d actualisée(s), %d inchangée(s), %d échec(s).',
            $result->created,
            $result->updated,
            $result->unchanged,
            $result->failed,
        );

        $notification = Notification::make()
            ->title('Détection terminée')
            ->body($body);

        if ($result->failed > 0) {
            $notification->warning();
        } else {
            $notification->success();
        }

        $notification->send();
    }

    private function canDismissCandidate(ClientDuplicateCandidate $record): bool
    {
        return (Auth::user()?->can('clients.doublons.dismiss') ?? false)
            && $record->getRawOriginal('status') === ClientDuplicateCandidateStatus::Open->value;
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function clientReference(?Client $client): string
    {
        return $client instanceof Client ? $client->reference : '—';
    }

    private function clientIdentity(?Client $client): ?string
    {
        if (! $client instanceof Client) {
            return null;
        }

        if ($client->type === 'company') {
            $legalName = data_get($client, 'companyDetails.legal_name');
            $tradeName = data_get($client, 'companyDetails.trade_name');

            if (is_string($legalName) && $legalName !== '') {
                return $legalName;
            }

            return is_string($tradeName) && $tradeName !== '' ? $tradeName : null;
        }

        $identity = trim(sprintf(
            '%s %s',
            (string) data_get($client, 'individualDetails.first_name', ''),
            (string) data_get($client, 'individualDetails.last_name', ''),
        ));

        return $identity !== '' ? $identity : null;
    }

    private function clientUrl(?Client $client): ?string
    {
        if (! $client instanceof Client) {
            return null;
        }

        return ViewClientPage::getUrl(['client' => $client->getKey()]);
    }

    private function formatScore(?string $score): string
    {
        if ($score === null || ! is_numeric($score)) {
            return '—';
        }

        return number_format((float) $score, 2, ',', ' ').' / 100';
    }

    private function levelValue(ClientDuplicateCandidate $record): string
    {
        $level = (string) $record->level;

        return $level !== '' ? $level : 'inconnu';
    }

    private function levelLabel(string $state): string
    {
        return ClientDuplicateLevel::tryFrom($state)?->label() ?? 'Inconnu';
    }

    private function levelColor(string $state): string
    {
        return match (ClientDuplicateLevel::tryFrom($state)) {
            ClientDuplicateLevel::Certain => 'danger',
            ClientDuplicateLevel::Probable => 'warning',
            ClientDuplicateLevel::Possible => 'info',
            ClientDuplicateLevel::Weak => 'gray',
            default => 'gray',
        };
    }

    private function fusionabilityValue(ClientDuplicateCandidate $record): string
    {
        $reasons = $record->reasons;

        if (! is_array($reasons) || $reasons === []) {
            return 'indisponible';
        }

        $version = $reasons['schema_version'] ?? null;
        $version = is_int($version)
            ? $version
            : (is_string($version) && ctype_digit($version) ? (int) $version : null);

        if ($version !== ClientDuplicateCandidateReasonsBuilder::SCHEMA_VERSION) {
            return 'indisponible';
        }

        $value = $reasons['fusionability'] ?? null;

        if (! is_string($value)) {
            return 'indisponible';
        }

        $fusionability = ClientDuplicateFusionability::tryFrom($value);

        if (! $fusionability instanceof ClientDuplicateFusionability) {
            return 'indisponible';
        }

        return $fusionability->value;
    }

    private function fusionabilityLabel(string $state): string
    {
        return match (ClientDuplicateFusionability::tryFrom($state)) {
            ClientDuplicateFusionability::EligibleForReview => 'Éligible à l’examen',
            ClientDuplicateFusionability::Blocked => 'Bloqué',
            ClientDuplicateFusionability::NotEvaluated => 'Non évaluée',
            default => 'Indisponible',
        };
    }

    private function fusionabilityColor(string $state): string
    {
        return match (ClientDuplicateFusionability::tryFrom($state)) {
            ClientDuplicateFusionability::EligibleForReview => 'success',
            ClientDuplicateFusionability::Blocked => 'danger',
            ClientDuplicateFusionability::NotEvaluated => 'gray',
            default => 'gray',
        };
    }

    private function statusValue(ClientDuplicateCandidate $record): string
    {
        $status = (string) $record->getRawOriginal('status');

        return $status !== '' ? $status : 'inconnu';
    }

    private function statusLabel(string $state): string
    {
        return match (ClientDuplicateCandidateStatus::tryFrom($state)) {
            ClientDuplicateCandidateStatus::Open => 'Ouvert',
            ClientDuplicateCandidateStatus::Dismissed => 'Rejeté',
            default => 'Inconnu',
        };
    }

    /**
     * @return list<string>
     */
    private function stateIndicators(ClientDuplicateCandidate $record): array
    {
        $indicators = [];

        $this->appendClientState($indicators, 'Client A', $record->client);
        $this->appendClientState($indicators, 'Client B', $record->candidateClient);

        return $indicators;
    }

    /**
     * @param  list<string>  $indicators
     */
    private function appendClientState(array &$indicators, string $label, ?Client $client): void
    {
        if (! $client instanceof Client) {
            return;
        }

        if ($client->archived_at !== null) {
            $indicators[] = $label.' archivé';
        }

        if ($client->merged_into_client_id !== null || $client->merged_at !== null) {
            $target = $client->relationLoaded('mergedInto')
                ? $client->mergedInto?->reference
                : null;

            $indicators[] = $target === null
                ? $label.' fusionné'
                : $label.' fusionné → '.$target;
        }
    }
}
