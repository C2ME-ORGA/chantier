<?php

namespace App\Filament\Pages;

use App\Domains\Identity\Catalog\SecurityEventCatalog;
use App\Domains\Identity\Catalog\SecurityEventChannel;
use App\Domains\Identity\Models\UserSecurityEvent;
use App\Models\User;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

class MySecurityEventsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.identity.table-page';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationLabel = 'Mon historique de sécurité';

    protected static string|\UnitEnum|null $navigationGroup = 'Sécurité';

    protected static ?int $navigationSort = 91;

    public static function canAccess(): bool
    {
        return Auth::check();
    }

    public function getTitle(): string
    {
        return 'Mon historique de sécurité';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.identity.partials.header', [
            'reference' => 'Mon compte · Sécurité',
            'title' => 'Mon historique de sécurité',
            'subtitle' => 'Consultez les événements de sécurité liés à votre compte, tels que les connexions, validations MFA et mouvements d’appareils. Cet historique est limité à votre propre activité.',
        ]);
    }

    public function table(Table $table): Table
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $table
            ->query(UserSecurityEvent::query()->where('user_id', $user->getKey()))
            ->modelLabel('événement de sécurité')
            ->pluralModelLabel('événements de sécurité')
            ->columns([
                TextColumn::make('occurred_at')->label('Date')->dateTime('d/m/Y H:i:s')->sortable(),
                TextColumn::make('event')
                    ->label('Événement')
                    ->formatStateUsing(fn (?string $state): string => SecurityEventCatalog::label($state))
                    ->searchable()
                    ->badge(),
                TextColumn::make('channel')
                    ->label('Canal')
                    ->formatStateUsing(fn (?string $state): string => SecurityEventChannel::options()[$state ?? ''] ?? ($state ?: 'Inconnu'))
                    ->badge(),
                TextColumn::make('device.name')->label('Appareil')->placeholder('Non associé'),
                TextColumn::make('ip_address')
                    ->label('Adresse IP')
                    ->placeholder('Non disponible')
                    ->extraHeaderAttributes(['class' => 'c2me-tablet-hide'])
                    ->extraCellAttributes(['class' => 'c2me-tablet-hide']),
            ])
            ->searchPlaceholder('Rechercher un événement.')
            ->emptyState(fn (): View => view('filament.pages.partials.table-empty-state', [
                'icon' => 'heroicon-o-shield-check',
                'title' => 'Aucun événement de sécurité',
                'description' => 'Aucun événement de sécurité ne correspond à votre recherche ou n’est enregistré pour votre compte.',
            ]))
            ->stackedOnMobile()
            ->defaultSort('occurred_at', 'desc')
            ->paginated([10, 25, 50]);
    }
}
