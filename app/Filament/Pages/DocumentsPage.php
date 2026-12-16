<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Contracts\ClientSummaries;
use App\Domains\Clients\Contracts\ClientSummary;
use App\Domains\Documents\Actions\StoreDocument;
use App\Domains\Documents\Data\DocumentExpirationFilter;
use App\Domains\Documents\Data\DocumentExpirationState;
use App\Domains\Documents\Data\DocumentListCriteria;
use App\Domains\Documents\Data\DocumentListItem;
use App\Domains\Documents\Services\DocumentCategoryReferenceReader;
use App\Domains\Documents\Services\DocumentListReader;
use App\Filament\Pages\Documents\DocumentExpirationPresenter;
use App\Filament\Pages\Documents\DocumentForm;
use App\Filament\Pages\Documents\DocumentFormErrors;
use App\Filament\Pages\Documents\DocumentStatusPresenter;
use App\Filament\Pages\Documents\DocumentTypePresenter;
use App\Filament\Pages\Documents\ReaderPagination;
use App\Models\User;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class DocumentsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.documents.list';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Documents';

    protected static string|\UnitEnum|null $navigationGroup = 'Gestion documentaire';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'documents';

    protected static ?string $title = 'Documents';

    public static function canAccess(): bool
    {
        return Auth::user()?->can('documents.documents.view') ?? false;
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.documents.partials.list-header');
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('createDocument')
                ->label('Nouveau document')
                ->icon('heroicon-o-plus')
                ->visible(static fn (): bool => Auth::user()?->can('documents.documents.create') ?? false)
                ->modalHeading('Créer un document')
                ->modalSubmitActionLabel('Créer')
                ->modalWidth('3xl')
                ->schema(DocumentForm::schema())
                ->fillForm(static fn (): array => DocumentForm::defaults())
                ->action(function (array $data): void {
                    $this->authorizeCreate();

                    try {
                        $actor = $this->actor();
                        $file = $this->uploadedFile($data['file'] ?? null);

                        app(StoreDocument::class)->handle($actor, (int) ($data['client_id'] ?? 0), $file, [
                            'title' => $data['title'] ?? null,
                            'category_id' => $data['category_id'] ?? null,
                            'description' => $data['description'] ?? null,
                            'issued_at' => $data['issued_at'] ?? null,
                            'expires_at' => $data['expires_at'] ?? null,
                        ]);
                    } catch (ValidationException $exception) {
                        $this->rethrowActionValidation($exception);
                    }

                    $this->resetTable();
                })
                ->successNotificationTitle('Document créé'),
        ];
    }

    public function hydrate(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (
                ?string $search,
                ?string $sortColumn,
                ?string $sortDirection,
                ?array $filters,
                int|string $page,
                int|string $recordsPerPage,
            ): LengthAwarePaginator {
                $actor = $this->actor();
                $criteria = $this->criteria(
                    search: $search,
                    sort: $sortColumn,
                    direction: $sortDirection,
                    filters: $filters,
                    perPage: $recordsPerPage,
                );

                return ReaderPagination::atPage(
                    $page,
                    function () use ($actor, $criteria): LengthAwarePaginator {
                        $paginator = app(DocumentListReader::class)->read($actor, $criteria);

                        return $this->withClientSummaries($paginator, $actor);
                    },
                );
            })
            ->columns([
                TextColumn::make('title')
                    ->label('Document')
                    ->weight('bold')
                    ->sortable()
                    ->wrap()
                    ->description(fn (array $record): ?string => filled($record['original_name'])
                        ? (string) $record['original_name']
                        : null)
                    ->url(fn (array $record): string => ViewDocumentPage::getUrl([
                        'document' => $record['id'],
                    ])),
                TextColumn::make('client_name')
                    ->label('Client')
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (array $record): ?string => filled($record['client_reference'])
                        ? (string) $record['client_reference']
                        : null)
                    ->url(fn (array $record): ?string => $record['client_url'])
                    ->color(fn (array $record): ?string => filled($record['client_url']) ? 'primary' : null),
                TextColumn::make('category_name')
                    ->label('Catégorie')
                    ->badge()
                    ->grow(false)
                    ->color(fn (array $record): string => $record['category_is_active'] === false ? 'gray' : 'primary'),
                TextColumn::make('status')
                    ->label('Statut')
                    ->badge()
                    ->grow(false)
                    ->sortable()
                    ->formatStateUsing(fn (string $state): string => DocumentStatusPresenter::label($state))
                    ->color(fn (string $state): string => DocumentStatusPresenter::color($state)),
                TextColumn::make('expiration_state')
                    ->label('Échéance')
                    ->badge()
                    ->grow(false)
                    ->formatStateUsing(fn (DocumentExpirationState $state): string => DocumentExpirationPresenter::label($state))
                    ->color(fn (DocumentExpirationState $state): string => DocumentExpirationPresenter::color($state))
                    ->description(function (array $record): ?string {
                        $expiresAt = $record['latest_version_expires_at'] ?? null;

                        return $expiresAt instanceof DateTimeInterface
                            ? 'Expire le '.$expiresAt->format('d/m/Y')
                            : null;
                    }),
                TextColumn::make('versions_count')
                    ->label('Versions')
                    ->grow(false)
                    ->alignCenter(),
                TextColumn::make('updated_at')
                    ->label('Modification')
                    ->grow(false)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Statut')
                    ->placeholder('Tous les statuts')
                    ->options(DocumentStatusPresenter::options()),
                SelectFilter::make('category_id')
                    ->label('Catégorie')
                    ->placeholder('Toutes les catégories')
                    ->options(fn (): array => $this->categoryOptions()),
                SelectFilter::make('expiration_filter')
                    ->label('Échéance')
                    ->placeholder('Toutes les échéances')
                    ->options(DocumentExpirationPresenter::options()),
                Filter::make('client_id')
                    ->label('Client')
                    ->schema([
                        TextInput::make('client_id')
                            ->label('Identifiant client')
                            ->placeholder('Ex. 12')
                            ->integer()
                            ->helperText('Filtre les documents rattachés à cet identifiant client.'),
                    ])
                    ->indicateUsing(function (array $data): ?Indicator {
                        $raw = $data['client_id'] ?? null;

                        if (! is_string($raw) && ! is_int($raw)) {
                            return null;
                        }

                        $raw = trim((string) $raw);

                        if ($raw === '' || ! ctype_digit($raw) || (int) $raw < 1) {
                            return null;
                        }

                        $label = 'Client : filtre actif';
                        $actor = Auth::user();

                        if ($actor instanceof User && $actor->can('clients.clients.view')) {
                            $summary = app(ClientSummaries::class)->read($actor, [(int) $raw])[(int) $raw] ?? null;

                            if ($summary instanceof ClientSummary) {
                                $label = 'Client : '.$summary->reference.' — '.$summary->displayName;
                            }
                        }

                        return Indicator::make($label)->removeField('client_id');
                    }),
            ], FiltersLayout::AboveContentCollapsible)
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->label('Filtres')
                ->icon('heroicon-o-funnel'))
            ->filtersFormColumns([
                'default' => 1,
                'sm' => 4,
            ])
            ->searchable()
            ->searchPlaceholder('Rechercher un document…')
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->stackedOnMobile()
            ->recordActions([
                Action::make('view')
                    ->label('Consulter')
                    ->icon('heroicon-o-eye')
                    ->url(fn (array $record): string => ViewDocumentPage::getUrl([
                        'document' => $record['id'],
                    ])),
            ])
            ->recordActionsColumnLabel('Actions')
            ->emptyStateHeading('Aucun document')
            ->emptyStateDescription('Aucun document ne correspond à votre recherche ou à vos filtres.')
            ->emptyStateIcon('heroicon-o-folder-open');
    }

    /**
     * @param  LengthAwarePaginator<int, DocumentListItem>  $paginator
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function withClientSummaries(LengthAwarePaginator $paginator, User $actor): LengthAwarePaginator
    {
        $canViewClients = $actor->can('clients.clients.view');
        $clientSummaries = [];

        if ($canViewClients) {
            $clientIds = collect($paginator->items())
                ->pluck('clientId')
                ->unique()
                ->values()
                ->all();

            if ($clientIds !== []) {
                $clientSummaries = app(ClientSummaries::class)->read($actor, $clientIds);
            }
        }

        return $paginator->through(
            fn (DocumentListItem $item): array => $this->row($item, $clientSummaries, $canViewClients),
        );
    }

    /**
     * @param  array<string, mixed>|null  $filters
     */
    private function criteria(
        ?string $search,
        ?string $sort,
        ?string $direction,
        ?array $filters,
        int|string $perPage,
    ): DocumentListCriteria {
        $filters ??= [];

        try {
            return new DocumentListCriteria(
                clientId: $this->parseClientId(data_get($filters, 'client_id.client_id')),
                categoryId: $this->parseCategoryId(data_get($filters, 'category_id.value')),
                status: $this->stringOrNull(data_get($filters, 'status.value')),
                expirationFilter: $this->parseExpirationFilter(data_get($filters, 'expiration_filter.value')),
                search: $search,
                sort: $sort === null || $sort === '' ? 'created_at' : $sort,
                direction: $direction === null || $direction === '' ? 'desc' : $direction,
                perPage: max(1, (int) $perPage),
            );
        } catch (InvalidArgumentException $exception) {
            abort(422, $exception->getMessage());
        }
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function parseClientId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) && ! is_int($value)) {
            abort(422, 'L’identifiant du client est invalide.');
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (! ctype_digit($value) || (int) $value < 1) {
            abort(422, 'L’identifiant du client est invalide.');
        }

        return (int) $value;
    }

    private function parseCategoryId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) && ! is_int($value)) {
            abort(422, 'L’identifiant de la catégorie est invalide.');
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (! ctype_digit($value) || (int) $value < 1) {
            abort(422, 'L’identifiant de la catégorie est invalide.');
        }

        return (int) $value;
    }

    private function parseExpirationFilter(mixed $value): ?DocumentExpirationFilter
    {
        if ($value === null || $value === '' || $value === 'all') {
            return null;
        }

        if (! is_string($value)) {
            abort(422, 'Le filtre d’échéance est invalide.');
        }

        $filter = DocumentExpirationFilter::tryFrom(trim($value));

        if (! $filter instanceof DocumentExpirationFilter) {
            abort(422, 'Le filtre d’échéance est invalide.');
        }

        return $filter;
    }

    private function uploadedFile(mixed $value): UploadedFile
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        if (! $value instanceof UploadedFile) {
            throw ValidationException::withMessages([
                'file' => 'Le fichier documentaire est obligatoire.',
            ]);
        }

        return $value;
    }

    private function authorizeCreate(): void
    {
        abort_unless(Auth::user()?->can('documents.documents.create') ?? false, 403);
    }

    /**
     * @param  array<string, string>  $fieldMap
     */
    private function rethrowActionValidation(ValidationException $exception, array $fieldMap = []): never
    {
        $index = array_key_last($this->mountedActions);
        $statePath = is_int($index) ? "mountedActions.{$index}.data" : 'data';

        DocumentFormErrors::rethrow($exception, $statePath, $fieldMap);
    }

    /**
     * @return array<int, string>
     */
    private function categoryOptions(): array
    {
        $actor = Auth::user();

        if (! $actor instanceof User) {
            return [];
        }

        $options = [];

        foreach (app(DocumentCategoryReferenceReader::class)->consultationOptions($actor) as $option) {
            $options[$option->id] = $option->label();
        }

        return $options;
    }

    /**
     * @param  array<int, ClientSummary>  $clientSummaries
     * @return array<string, mixed>
     */
    private function row(DocumentListItem $item, array $clientSummaries, bool $canViewClients): array
    {
        $client = $canViewClients ? ($clientSummaries[$item->clientId] ?? null) : null;
        $clientName = match (true) {
            ! $canViewClients => 'Non consultable',
            $client instanceof ClientSummary => $client->displayName,
            default => 'Client indisponible',
        };
        $clientReference = $client instanceof ClientSummary ? $client->reference : null;
        $clientUrl = $client instanceof ClientSummary
            ? ViewClientPage::getUrl(['client' => $client->id])
            : null;

        return [
            '__key' => (string) $item->id,
            'id' => $item->id,
            'client_id' => $item->clientId,
            'client_name' => $clientName,
            'client_reference' => $clientReference,
            'client_url' => $clientUrl,
            'title' => $item->title,
            'category_name' => $item->categoryName ?? DocumentTypePresenter::label($item->type),
            'category_is_active' => $item->categoryIsActive,
            'type' => $item->type,
            'status' => $item->status,
            'original_name' => $item->originalName,
            'mime_type' => $item->mimeType,
            'versions_count' => $item->versionsCount,
            'latest_version_number' => $item->latestVersionNumber,
            'latest_version_expires_at' => $item->latestVersionExpiresAt,
            'expiration_state' => $item->expirationState,
            'created_at' => $item->createdAt,
            'updated_at' => $item->updatedAt,
        ];
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
