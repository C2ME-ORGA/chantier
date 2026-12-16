<?php

namespace App\Filament\Pages;

use App\Domains\Documents\Actions\CreateDocumentCategory;
use App\Domains\Documents\Actions\DeleteDocumentCategory;
use App\Domains\Documents\Actions\UpdateDocumentCategory;
use App\Domains\Documents\Data\DocumentCategoryListCriteria;
use App\Domains\Documents\Data\DocumentCategoryListItem;
use App\Domains\Documents\Services\DocumentCategoryListReader;
use App\Filament\Pages\Documents\DocumentCategoryForm;
use App\Filament\Pages\Documents\DocumentCategoryFormErrors;
use App\Filament\Pages\Documents\ReaderPagination;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Administration des catégories documentaires.
 */
class DocumentCategoriesPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.documents.categories';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationLabel = 'Catégories documentaires';

    protected static string|\UnitEnum|null $navigationGroup = 'Gestion documentaire';

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'documents/categories';

    protected static ?string $title = 'Catégories documentaires';

    public static function canAccess(): bool
    {
        return Auth::user()?->can('documents.categories.manage') ?? false;
    }

    public function mount(): void
    {
        $this->authorizeManage();
    }

    public function hydrate(): void
    {
        $this->authorizeManage();
    }

    public function getTitle(): string
    {
        return 'Catégories documentaires';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.documents.partials.categories-header');
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('createCategory')
                ->label('Nouvelle catégorie')
                ->icon('heroicon-o-plus')
                ->modalHeading('Créer une catégorie documentaire')
                ->modalSubmitActionLabel('Créer')
                ->schema(DocumentCategoryForm::schema())
                ->fillForm(static fn (): array => DocumentCategoryForm::defaults())
                ->action(function (array $data): void {
                    $this->authorizeManage();

                    try {
                        app(CreateDocumentCategory::class)->handle($this->actor(), $data);
                    } catch (ValidationException $exception) {
                        $this->rethrowActionValidation($exception, ['name' => 'name']);
                    }

                    $this->resetTable();
                })
                ->successNotificationTitle('Catégorie documentaire créée'),
        ];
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
                $criteria = $this->criteria(
                    search: $search,
                    sort: $sortColumn,
                    direction: $sortDirection,
                    filters: $filters,
                    perPage: $recordsPerPage,
                );

                return ReaderPagination::atPage(
                    $page,
                    fn (): LengthAwarePaginator => app(DocumentCategoryListReader::class)
                        ->read($this->actor(), $criteria)
                        ->through(fn (DocumentCategoryListItem $item): array => [
                            '__key' => (string) $item->id,
                            'id' => $item->id,
                            'code' => $item->code,
                            'name' => $item->name,
                            'description' => $item->description,
                            'is_active' => $item->isActive,
                            'sort_order' => $item->sortOrder,
                            'documents_count' => $item->documentsCount,
                        ]),
                );
            })
            ->columns([
                TextColumn::make('code')
                    ->label('Code technique')
                    ->copyable()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('name')
                    ->label('Libellé')
                    ->weight('bold')
                    ->sortable()
                    ->wrap(),
                TextColumn::make('description')
                    ->label('Description')
                    ->placeholder('—')
                    ->limit(80)
                    ->toggleable()
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide']),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('sort_order')
                    ->label('Ordre')
                    ->sortable()
                    ->alignCenter(),
                TextColumn::make('documents_count')
                    ->label('Utilisation')
                    ->numeric()
                    ->sortable()
                    ->alignCenter(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('État')
                    ->options([
                        'active' => 'Actives',
                        'inactive' => 'Désactivées',
                    ]),
            ])
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->label('Filtres')
                ->icon('heroicon-o-funnel'))
            ->searchable()
            ->searchPlaceholder('Rechercher une catégorie.')
            ->recordActions([
                Action::make('editCategory')
                    ->label('Modifier')
                    ->icon('heroicon-o-pencil-square')
                    ->modalHeading('Modifier la catégorie documentaire')
                    ->modalSubmitActionLabel('Enregistrer')
                    ->schema(DocumentCategoryForm::schema())
                    ->fillForm(fn (array $record): array => DocumentCategoryForm::recordData($record))
                    ->action(function (array $data, array $record): void {
                        $this->authorizeManage();

                        try {
                            app(UpdateDocumentCategory::class)->handle($this->actor(), (int) $record['id'], $data);
                        } catch (ValidationException $exception) {
                            $this->rethrowActionValidation($exception);
                        }

                        $this->resetTable();
                    })
                    ->successNotificationTitle('Catégorie documentaire modifiée'),
                Action::make('deleteCategory')
                    ->label('Supprimer')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Supprimer cette catégorie documentaire ?')
                    ->modalDescription('La suppression physique n’est autorisée que si aucun document ne référence la catégorie. Sinon, désactivez-la pour préserver l’historique.')
                    ->modalSubmitActionLabel('Supprimer')
                    ->action(function (array $record): void {
                        $this->authorizeManage();

                        try {
                            app(DeleteDocumentCategory::class)->handle($this->actor(), (int) $record['id']);
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->danger()
                                ->title('Suppression impossible')
                                ->body($exception->getMessage())
                                ->send();

                            return;
                        }

                        $this->resetTable();
                    })
                    ->successNotificationTitle('Catégorie documentaire supprimée'),
            ])
            ->recordActionsColumnLabel('Actions')
            ->emptyState(fn (): View => view('filament.pages.partials.table-empty-state', [
                'icon' => 'heroicon-o-tag',
                'title' => 'Aucune catégorie documentaire',
                'description' => 'Aucune catégorie ne correspond à votre recherche ou à vos filtres. Créez une catégorie pour classer les documents.',
            ]))
            ->stackedOnMobile()
            ->defaultSort('sort_order')
            ->paginated([10, 25, 50]);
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
    ): DocumentCategoryListCriteria {
        $filters ??= [];

        try {
            return new DocumentCategoryListCriteria(
                search: $search,
                status: $this->stringOrNull(data_get($filters, 'status.value')),
                sort: $sort === null || $sort === '' ? 'sort_order' : $sort,
                direction: $direction === null || $direction === '' ? 'asc' : $direction,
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

    private function authorizeManage(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    /**
     * @param  array<string, string>  $fieldMap
     */
    private function rethrowActionValidation(ValidationException $exception, array $fieldMap = []): never
    {
        $index = array_key_last($this->mountedActions);
        $statePath = is_int($index) ? "mountedActions.{$index}.data" : 'data';

        DocumentCategoryFormErrors::rethrow($exception, $statePath, $fieldMap);
    }
}
