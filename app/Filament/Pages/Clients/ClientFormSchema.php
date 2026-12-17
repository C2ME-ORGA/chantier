<?php

namespace App\Filament\Pages\Clients;

use App\Domains\Clients\Rules\SirenRule;
use App\Domains\Clients\Rules\VatNumberRule;
use App\Filament\Pages\CreateClientPage;
use App\Filament\Pages\EditClientPage;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;

final class ClientFormSchema
{
    /**
     * @return array<int, Component>
     */
    public static function components(?string $reference = null, bool $liveCompanySearch = false): array
    {
        $components = [
            Section::make('Identification')
                ->description('Référence et nature de la fiche client.')
                ->icon('heroicon-o-identification')
                ->schema([
                    Placeholder::make('reference_display')
                        ->label('Référence client')
                        ->content($reference ?? 'Générée automatiquement à l’enregistrement.'),
                    self::withSuggestionRefresh(
                        Select::make('type')
                            ->label('Type de client')
                            ->options([
                                'company' => 'Entreprise',
                                'individual' => 'Particulier',
                            ])
                            ->required()
                            ->live()
                            ->native(false),
                        $liveCompanySearch,
                    ),
                ])
                ->columns(2),
            Section::make('Informations entreprise')
                ->description('Identité légale et informations administratives de l’entreprise.')
                ->icon('heroicon-o-building-office-2')
                ->visible(fn (Get $get): bool => $get('type') === 'company')
                ->schema([
                    self::withSuggestionRefresh(
                        TextInput::make('legal_name')
                            ->label('Raison sociale')
                            ->required(fn (Get $get): bool => $get('type') === 'company')
                            ->maxLength(255),
                        $liveCompanySearch,
                    ),
                    self::withSuggestionRefresh(
                        TextInput::make('trade_name')
                            ->label('Nom commercial')
                            ->maxLength(255),
                        $liveCompanySearch,
                    ),
                    self::withSuggestionRefresh(
                        TextInput::make('siren')
                            ->label('SIREN')
                            ->maxLength(20)
                            ->rule(new SirenRule),
                        $liveCompanySearch,
                    ),
                    self::withSuggestionRefresh(
                        TextInput::make('vat_number')
                            ->label('Numéro de TVA intracommunautaire')
                            ->maxLength(20)
                            ->rule(new VatNumberRule),
                        $liveCompanySearch,
                    ),
                    TextInput::make('legal_form')
                        ->label('Forme juridique')
                        ->maxLength(100),
                    TextInput::make('share_capital')
                        ->label('Capital social')
                        ->numeric()
                        ->minValue(0),
                    TextInput::make('ape_code')
                        ->label('Code APE')
                        ->maxLength(10),
                    DatePicker::make('incorporation_date')
                        ->label('Date de création'),
                    self::withSuggestionRefresh(
                        TextInput::make('website')
                            ->label('Site internet')
                            ->maxLength(255)
                            ->rules(['url:http,https'])
                            ->columnSpanFull(),
                        $liveCompanySearch,
                    ),
                    View::make('filament.pages.clients.partials.insee-company-lookup')
                        ->columnSpanFull()
                        ->viewData(static fn (CreateClientPage|EditClientPage $livewire): array => [
                            'inseeLookup' => [
                                'status' => $livewire->inseeLookupStatus,
                                'message' => $livewire->inseeLookupMessage,
                                'company' => $livewire->inseeCompanySuggestion,
                                'establishments' => $livewire->inseeEstablishments,
                                'selected_siret' => $livewire->inseeSelectedEstablishmentSiret,
                            ],
                            'inseeComparisonRows' => $livewire->inseeComparisonRows(),
                            'inseePendingReplacements' => $livewire->inseePendingReplacements,
                            'inseeApplicationResult' => $livewire->inseeApplicationResult,
                            'inseeFieldLabels' => $livewire->inseeFieldLabels(),
                            'canUseInseeLookup' => $livewire->canUseInseeLookup(),
                        ]),
                ])
                ->columns(2),
            Section::make('Informations particulier')
                ->description('Identité de la personne physique.')
                ->icon('heroicon-o-user')
                ->visible(fn (Get $get): bool => $get('type') === 'individual')
                ->schema([
                    Select::make('title')
                        ->label('Civilité')
                        ->options([
                            'M.' => 'M.',
                            'Mme' => 'Mme',
                            'Mlle' => 'Mlle',
                        ])
                        ->native(false),
                    TextInput::make('first_name')
                        ->label('Prénom')
                        ->required(fn (Get $get): bool => $get('type') === 'individual')
                        ->maxLength(100),
                    TextInput::make('last_name')
                        ->label('Nom')
                        ->required(fn (Get $get): bool => $get('type') === 'individual')
                        ->maxLength(100),
                ])
                ->columns(2),
        ];

        $customFields = ClientCustomFieldFormSchema::section();

        if ($customFields instanceof Section) {
            $components[] = $customFields;
        }

        return $components;
    }

    private static function withSuggestionRefresh(Select|TextInput $field, bool $enabled): Select|TextInput
    {
        if (! $enabled) {
            return $field;
        }

        if ($field instanceof TextInput) {
            $field->live(onBlur: true);
        }

        return $field->afterStateUpdated(static function (mixed $livewire): void {
            if (is_object($livewire) && method_exists($livewire, 'searchAttachmentSuggestions')) {
                $livewire->searchAttachmentSuggestions();
            }
        });
    }
}
