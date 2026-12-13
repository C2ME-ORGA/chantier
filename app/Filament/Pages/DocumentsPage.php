<?php

namespace App\Filament\Pages;

use App\Domains\Documents\Data\DocumentListCriteria;
use App\Domains\Documents\Data\DocumentListItem;
use App\Domains\Documents\Services\DocumentListReader;
use App\Filament\Pages\Documents\DocumentStatusPresenter;
use App\Filament\Pages\Documents\ReaderPagination;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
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

    public static function canAccess(): bool
    {
        return Auth::user()?->can('documents.documents.view') ?? false;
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
                    fn (): LengthAwarePaginator => app(DocumentListReader::class)
                        ->read($actor, $criteria)
                        ->through(fn (DocumentListItem $item): array => $this->row($item)),
                );
            })
            ->columns([
                TextColumn::make('title')
                    ->label('Titre')
                    ->weight('bold')
                    ->sortable()
                    ->url(fn (array $record): string => ViewDocumentPage::getUrl([
                        'document' => $record['id'],
                    ])),
                TextColumn::make('client_id')
                    ->label('Client')
                    ->formatStateUsing(fn (int|string $state): string => 'Client #'.$state),
                TextColumn::make('type')
                    ->label('Type')
                    ->badge(),
                TextColumn::make('status')
                    ->label('Statut')
                    ->badge()
                    ->sortable()
                    ->formatStateUsing(fn (string $state): string => DocumentStatusPresenter::label($state))
                    ->color(fn (string $state): string => DocumentStatusPresenter::color($state)),
                TextColumn::make('original_name')
                    ->label('Nom original'),
                TextColumn::make('mime_type')
                    ->label('Type MIME'),
                TextColumn::make('versions_count')
                    ->label('Versions')
                    ->alignCenter(),
                TextColumn::make('latest_version_number')
                    ->label('Dernière version')
                    ->placeholder('—')
                    ->alignCenter(),
                TextColumn::make('created_at')
                    ->label('Créé le')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Modifié le')
                    ->dateTime('d/m/Y H:i')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Statut')
                    ->options([
                        'draft' => 'Brouillon',
                        'active' => 'Actif',
                        'archived' => 'Archivé',
                    ]),
                Filter::make('type')
                    ->label('Type')
                    ->schema([
                        TextInput::make('type')
                            ->label('Type exact')
                            ->placeholder('Ex. plan'),
                    ]),
                Filter::make('client_id')
                    ->label('Client')
                    ->schema([
                        TextInput::make('client_id')
                            ->label('ID client')
                            ->integer(),
                    ]),
            ])
            ->searchable()
            ->searchPlaceholder('Rechercher un titre, un nom de fichier ou une description')
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->recordActions([
                Action::make('view')
                    ->label('Consulter')
                    ->icon('heroicon-o-eye')
                    ->url(fn (array $record): string => ViewDocumentPage::getUrl([
                        'document' => $record['id'],
                    ])),
            ])
            ->emptyStateHeading('Aucun document');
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
                type: $this->stringOrNull(data_get($filters, 'type.type')),
                status: $this->stringOrNull(data_get($filters, 'status.value')),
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

    /**
     * @return array<string, mixed>
     */
    private function row(DocumentListItem $item): array
    {
        return [
            '__key' => (string) $item->id,
            'id' => $item->id,
            'client_id' => $item->clientId,
            'title' => $item->title,
            'type' => $item->type,
            'status' => $item->status,
            'original_name' => $item->originalName,
            'mime_type' => $item->mimeType,
            'versions_count' => $item->versionsCount,
            'latest_version_number' => $item->latestVersionNumber,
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
