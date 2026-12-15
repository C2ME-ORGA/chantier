<?php

namespace App\Filament\Pages;

use App\Domains\Identity\Catalog\SecurityEventCatalog;
use App\Domains\Identity\Catalog\SecurityEventChannel;
use App\Domains\Identity\Models\UserSecurityEvent;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class SecurityEventsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.identity.table-page';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Journal de sécurité global';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration sécurité';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return Auth::user()?->can('identity.security_events.view') ?? false;
    }

    public function getTitle(): string
    {
        return 'Journal de sécurité global';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.identity.partials.header', [
            'reference' => 'Administration · Sécurité',
            'title' => 'Journal de sécurité global',
            'subtitle' => 'Consultez l’ensemble des événements de sécurité enregistrés pour l’application : connexions, validations MFA, appareils et jetons API. Affinez l’affichage par utilisateur, canal, événement ou période.',
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(UserSecurityEvent::query()->with(['user', 'device']))
            ->modelLabel('événement de sécurité')
            ->pluralModelLabel('événements de sécurité')
            ->columns([
                TextColumn::make('occurred_at')->label('Date')->dateTime('d/m/Y H:i:s')->sortable(),
                TextColumn::make('user.name')->label('Utilisateur')->searchable()->placeholder('Non identifié'),
                TextColumn::make('event')
                    ->label('Événement')
                    ->formatStateUsing(fn (?string $state): string => SecurityEventCatalog::label($state))
                    ->searchable()
                    ->badge(),
                TextColumn::make('channel')
                    ->label('Canal')
                    ->formatStateUsing(fn (?string $state): string => SecurityEventChannel::options()[$state ?? ''] ?? ($state ?: 'Inconnu'))
                    ->badge()
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide']),
                TextColumn::make('device.name')->label('Appareil')->placeholder('Non associé'),
                TextColumn::make('ip_address')
                    ->label('Adresse IP')
                    ->toggleable()
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide']),
            ])
            ->filters([
                SelectFilter::make('user_id')->label('Utilisateur')->relationship('user', 'name')->searchable()->preload(),
                SelectFilter::make('user_device_id')->label('Appareil')->relationship('device', 'name')->searchable()->preload(),
                SelectFilter::make('channel')->label('Canal')->options(SecurityEventChannel::options()),
                SelectFilter::make('event')->label('Événement')->options(SecurityEventCatalog::options()),
                Filter::make('period')
                    ->label('Période')
                    ->schema([
                        DatePicker::make('from')->label('Du'),
                        DatePicker::make('until')->label('Au'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (is_string($data['from'] ?? null)) {
                            $query->whereDate('occurred_at', '>=', $data['from']);
                        }

                        if (is_string($data['until'] ?? null)) {
                            $query->whereDate('occurred_at', '<=', $data['until']);
                        }

                        return $query;
                    }),
            ])
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->label('Filtres')
                ->icon('heroicon-o-funnel'))
            ->searchPlaceholder('Rechercher un événement.')
            ->emptyState(fn (): View => view('filament.pages.partials.table-empty-state', [
                'icon' => 'heroicon-o-shield-check',
                'title' => 'Aucun événement de sécurité',
                'description' => 'Aucun événement ne correspond à votre recherche ou à vos filtres.',
            ]))
            ->stackedOnMobile()
            ->defaultSort('occurred_at', 'desc')
            ->paginated([10, 25, 50, 100]);
    }
}
