<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Normalizers\PhoneNormalizer;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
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
                ->url(fn (Client $record): string => ViewClientPage::getUrl(['client' => $record->getKey()])),
            TextColumn::make('type')
                ->label('Type')
                ->badge()
                ->formatStateUsing(fn (?string $state): string => match ($state) {
                    'company' => 'Entreprise',
                    'individual' => 'Particulier',
                    default => 'Non défini',
                })
                ->sortable(),
            TextColumn::make('display_name')
                ->label('Client')
                ->state(fn (Client $record): string => $record->type === 'company'
                    ? ($record->companyDetails?->legal_name ?: $record->companyDetails?->trade_name ?: 'Entreprise sans nom')
                    : trim(($record->individualDetails->first_name ?? '').' '.($record->individualDetails->last_name ?? '')))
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
                ->toggleable(),
            TextColumn::make('establishment_siret')
                ->label('SIRET')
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
                ->placeholder('—'),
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
                ->toggleable();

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
                ->toggleable();
        }

        return $table
            ->query(Client::query()->with($relations))
            ->columns($columns)
            ->filters([
                SelectFilter::make('type')
                    ->label('Type de client')
                    ->options([
                        'company' => 'Entreprise',
                        'individual' => 'Particulier',
                    ]),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Consulter')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Client $record): string => ViewClientPage::getUrl(['client' => $record->getKey()])),
            ])
            ->defaultSort('reference')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25);
    }
}
