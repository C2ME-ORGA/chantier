<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\CreateClientCustomFieldDefinition;
use App\Domains\Clients\Actions\DeleteClientCustomFieldDefinition;
use App\Domains\Clients\Actions\UpdateClientCustomFieldDefinition;
use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Filament\Pages\Clients\ClientCustomFieldDefinitionForm;
use App\Filament\Pages\Clients\ClientFormErrors;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Administration of the configurable client custom field definitions.
 */
class ClientCustomFieldDefinitionsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.clients.custom-fields';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationLabel = 'Champs personnalisés';

    protected static string|\UnitEnum|null $navigationGroup = 'Gestion commerciale';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'clients/champs-personnalises';

    public static function canAccess(): bool
    {
        return Auth::user()?->can('clients.champs_personnalises.manage') ?? false;
    }

    public function mount(): void
    {
        $this->authorizeManage();
    }

    public function getTitle(): string
    {
        return 'Champs personnalisés des clients';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.clients.partials.custom-fields-header');
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('createDefinition')
                ->label('Nouveau champ personnalisé')
                ->icon('heroicon-o-plus')
                ->modalHeading('Créer un champ personnalisé')
                ->modalSubmitActionLabel('Créer')
                ->schema(ClientCustomFieldDefinitionForm::schema())
                ->fillForm(static fn (): array => ClientCustomFieldDefinitionForm::defaults())
                ->action(function (array $data): void {
                    $this->authorizeManage();

                    try {
                        app(CreateClientCustomFieldDefinition::class)->handle($this->actor(), $data);
                    } catch (ValidationException $exception) {
                        $this->rethrowActionValidation($exception, ['code' => 'label']);
                    }

                    $this->resetTable();
                })
                ->successNotificationTitle('Champ personnalisé créé'),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(ClientCustomFieldDefinition::query()->withCount('values'))
            ->modelLabel('champ personnalisé')
            ->pluralModelLabel('champs personnalisés')
            ->columns([
                TextColumn::make('code')
                    ->label('Code technique')
                    ->searchable()
                    ->copyable()
                    ->toggleable()
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide']),
                TextColumn::make('label')
                    ->label('Libellé')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (ClientCustomFieldType $state): string => $state->label())
                    ->sortable(),
                TextColumn::make('scope')
                    ->label('Périmètre')
                    ->badge()
                    ->formatStateUsing(fn (ClientCustomFieldScope $state): string => $state->label())
                    ->sortable(),
                IconColumn::make('is_required')
                    ->label('Obligatoire')
                    ->boolean()
                    ->sortable()
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide c2me-wide-compact-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide c2me-wide-compact-hide']),
                IconColumn::make('is_active')
                    ->label('Actif')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('sort_order')
                    ->label('Ordre')
                    ->sortable()
                    ->toggleable()
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide c2me-wide-compact-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide c2me-wide-compact-hide']),
                TextColumn::make('values_count')
                    ->label('Valeurs associées')
                    ->numeric()
                    ->sortable()
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide']),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Type')
                    ->options(ClientCustomFieldDefinitionForm::typeOptions()),
                SelectFilter::make('scope')
                    ->label('Périmètre')
                    ->options(ClientCustomFieldDefinitionForm::scopeOptions()),
                SelectFilter::make('status')
                    ->label('État')
                    ->options([
                        'active' => 'Actifs',
                        'inactive' => 'Inactifs',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'active' => $query->where('is_active', true),
                        'inactive' => $query->where('is_active', false),
                        default => $query,
                    }),
            ])
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->label('Filtres')
                ->icon('heroicon-o-funnel'))
            ->searchPlaceholder('Rechercher un champ.')
            ->recordActions([
                Action::make('editDefinition')
                    ->label('Modifier')
                    ->icon('heroicon-o-pencil-square')
                    ->modalHeading('Modifier le champ personnalisé')
                    ->modalSubmitActionLabel('Enregistrer')
                    ->schema(function (ClientCustomFieldDefinition $record): array {
                        return ClientCustomFieldDefinitionForm::schema(
                            typeLocked: $record->values()->exists(),
                            definition: $record,
                        );
                    })
                    ->fillForm(fn (ClientCustomFieldDefinition $record): array => ClientCustomFieldDefinitionForm::recordData($record))
                    ->action(function (array $data, ClientCustomFieldDefinition $record): void {
                        $this->authorizeManage();

                        try {
                            app(UpdateClientCustomFieldDefinition::class)->handle($this->actor(), $record, $data);
                        } catch (ValidationException $exception) {
                            $this->rethrowActionValidation($exception);
                        }

                        $this->resetTable();
                    })
                    ->successNotificationTitle('Champ personnalisé modifié'),
                Action::make('deleteDefinition')
                    ->label('Supprimer')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Supprimer ce champ personnalisé ?')
                    ->modalDescription('La suppression est définitive et n’est autorisée que si aucune valeur client n’est associée au champ.')
                    ->modalSubmitActionLabel('Supprimer')
                    ->visible(fn (ClientCustomFieldDefinition $record): bool => ! $record->values()->exists())
                    ->action(function (ClientCustomFieldDefinition $record): void {
                        $this->authorizeManage();

                        try {
                            app(DeleteClientCustomFieldDefinition::class)->handle($this->actor(), $record);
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
                    ->successNotificationTitle('Champ personnalisé supprimé'),
            ])
            ->recordActionsColumnLabel('Actions')
            ->emptyState(fn (): View => view('filament.pages.partials.table-empty-state', [
                'icon' => 'heroicon-o-adjustments-horizontal',
                'title' => 'Aucun champ personnalisé',
                'description' => 'Aucune définition ne correspond à votre recherche ou à vos filtres. Créez un nouveau champ personnalisé pour le proposer sur les fiches clients.',
            ]))
            ->stackedOnMobile()
            ->defaultSort('sort_order')
            ->paginated([10, 25, 50]);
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

        ClientFormErrors::rethrow($exception, $statePath, $fieldMap);
    }
}
