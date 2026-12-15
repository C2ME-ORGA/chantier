<?php

namespace App\Filament\Pages;

use App\Domains\Identity\Actions\RevokeUserDevice;
use App\Domains\Identity\Models\UserDevice;
use App\Filament\Pages\Identity\DeviceTypePresenter;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class DeviceManagementPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.identity.table-page';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-computer-desktop';

    protected static ?string $navigationLabel = 'Gestion des appareils';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration sécurité';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return Auth::user()?->can('identity.devices.manage') ?? false;
    }

    public function getTitle(): string
    {
        return 'Gestion des appareils';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.identity.partials.header', [
            'reference' => 'Administration · Sécurité',
            'title' => 'Gestion des appareils',
            'subtitle' => 'Supervisez les appareils enregistrés et révoquez ceux qui ne doivent plus accéder à l’application. La révocation invalide les sessions Web et les jetons API associés à l’appareil.',
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(UserDevice::query()->with('user'))
            ->modelLabel('appareil')
            ->pluralModelLabel('appareils')
            ->columns([
                TextColumn::make('user.name')->label('Utilisateur')->searchable()->sortable(),
                TextColumn::make('user.email')
                    ->label('Adresse e-mail')
                    ->searchable()
                    ->toggleable()
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide c2me-wide-compact-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide c2me-wide-compact-hide']),
                TextColumn::make('name')->label('Appareil')->searchable()->placeholder('Appareil inconnu'),
                TextColumn::make('platform')
                    ->label('Plateforme')
                    ->placeholder('Non renseignée')
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide']),
                TextColumn::make('device_type')
                    ->label('Type')
                    ->formatStateUsing(fn (?string $state): string => DeviceTypePresenter::label($state))
                    ->placeholder('Non renseigné')
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide']),
                TextColumn::make('last_seen_at')->label('Dernière activité')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('revoked_at')
                    ->label('État')
                    ->badge()
                    ->getStateUsing(fn (UserDevice $record): string => $record->revoked_at === null ? 'Actif' : 'Révoqué')
                    ->color(fn (string $state): string => $state === 'Actif' ? 'success' : 'danger'),
            ])
            ->filters([
                SelectFilter::make('user_id')->label('Utilisateur')->relationship('user', 'name')->searchable()->preload(),
                SelectFilter::make('status')
                    ->label('État')
                    ->options(['active' => 'Actif', 'revoked' => 'Révoqué'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'active' => $query->whereNull('revoked_at'),
                        'revoked' => $query->whereNotNull('revoked_at'),
                        default => $query,
                    }),
            ])
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->label('Filtres')
                ->icon('heroicon-o-funnel'))
            ->searchPlaceholder('Rechercher un appareil.')
            ->recordActions([
                Action::make('revoke')
                    ->label('Révoquer')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Révoquer cet appareil ?')
                    ->modalDescription('Toutes les sessions Web et tous les tokens API associés seront invalidés.')
                    ->visible(fn (UserDevice $record): bool => $record->revoked_at === null)
                    ->action(function (UserDevice $record): void {
                        $actor = Auth::user();

                        abort_unless($actor instanceof User && $actor->can('identity.devices.manage'), 403);

                        app(RevokeUserDevice::class)->handle($actor, $record);
                    })
                    ->successNotificationTitle('Appareil révoqué'),
            ])
            ->recordActionsColumnLabel('Actions')
            ->emptyState(fn (): View => view('filament.pages.partials.table-empty-state', [
                'icon' => 'heroicon-o-computer-desktop',
                'title' => 'Aucun appareil enregistré',
                'description' => 'Aucun appareil ne correspond à votre recherche ou à vos filtres.',
            ]))
            ->stackedOnMobile()
            ->defaultSort('last_seen_at', 'desc')
            ->paginated([10, 25, 50, 100]);
    }
}
