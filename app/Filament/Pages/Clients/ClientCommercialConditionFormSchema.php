<?php

namespace App\Filament\Pages\Clients;

use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Services\ClientCommercialConditionPresenter;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Shared form schema for the client commercial condition actions.
 *
 * The schema only shapes the input. Business validation and authorization
 * remain in the domain actions and are re-applied on every Livewire call.
 */
final class ClientCommercialConditionFormSchema
{
    /**
     * @param  Closure(): array<int|string, string>  $billingAddressOptions
     * @return array<int, mixed>
     */
    public static function schema(Closure $billingAddressOptions): array
    {
        return [
            Hidden::make('archived_billing_address_id'),

            Section::make('Règlement')
                ->schema([
                    TextInput::make('payment_term_days')
                        ->label('Délai de paiement (jours)')
                        ->integer()
                        ->helperText('Nombre entier positif ou nul, 365 jours maximum.'),
                    Select::make('payment_due_rule')
                        ->label('Mode de calcul de l’échéance')
                        ->options(ClientCommercialConditionPresenter::paymentDueRuleOptions())
                        ->placeholder('Non renseigné')
                        ->native(false),
                    TextInput::make('payment_method')
                        ->label('Mode de paiement')
                        ->maxLength(50)
                        ->helperText('Saisie libre, par exemple virement ou prélèvement.'),
                ])
                ->columns(3),

            Section::make('Facturation')
                ->schema([
                    Select::make('billing_address_id')
                        ->label('Adresse de facturation')
                        ->options($billingAddressOptions)
                        ->placeholder('Aucune adresse de facturation')
                        ->searchable()
                        ->native(false)
                        ->helperText(fn (Get $get): string => filled($get('archived_billing_address_id'))
                            ? 'L’adresse actuelle n’est plus active (adresse ou établissement archivé). Elle sera conservée si vous ne sélectionnez pas de nouvelle adresse.'
                            : 'Seules les adresses actives du client et de ses établissements actifs sont proposées.'),
                    Toggle::make('clear_archived_billing_address')
                        ->label('Retirer l’adresse de facturation inactive')
                        ->visible(fn (Get $get): bool => filled($get('archived_billing_address_id'))
                            && blank($get('billing_address_id'))),
                ]),

            Section::make('Pénalités et indemnités')
                ->schema([
                    TextInput::make('late_payment_penalty_rate')
                        ->label('Taux des pénalités de retard')
                        ->numeric()
                        ->suffix('%')
                        ->helperText('Taux positif ou nul, deux décimales maximum.'),
                    TextInput::make('recovery_fee_amount')
                        ->label('Indemnité forfaitaire de recouvrement')
                        ->numeric()
                        ->helperText('Montant positif ou nul, dans la devise de la fiche.'),
                ])
                ->columns(2),

            Section::make('Remises et tarification')
                ->schema([
                    Select::make('discount_type')
                        ->label('Type de remise')
                        ->options(ClientCommercialConditionPresenter::discountTypeOptions())
                        ->placeholder('Aucune remise')
                        ->live()
                        ->native(false)
                        ->afterStateUpdated(static function (Set $set, mixed $state): void {
                            if (blank($state)) {
                                $set('discount_value', null);
                            }
                        }),
                    TextInput::make('discount_value')
                        ->label(fn (Get $get): string => $get('discount_type') === 'fixed_amount'
                            ? 'Montant de la remise'
                            : 'Valeur de la remise')
                        ->numeric()
                        ->suffix(fn (Get $get): string => $get('discount_type') === 'percentage'
                            ? '%'
                            : (string) ($get('currency') ?: 'EUR'))
                        ->disabled(fn (Get $get): bool => blank($get('discount_type')))
                        ->dehydrated()
                        ->helperText(fn (Get $get): string => match ($get('discount_type')) {
                            'percentage' => 'Pourcentage positif ou nul, 100 maximum.',
                            'fixed_amount' => 'Montant positif ou nul dans la devise sélectionnée.',
                            default => 'Sélectionnez d’abord un type de remise.',
                        }),
                    TextInput::make('pricing_category')
                        ->label('Catégorie tarifaire')
                        ->maxLength(100),
                ])
                ->columns(3),

            Section::make('Devise')
                ->schema([
                    TextInput::make('currency')
                        ->label('Devise de facturation')
                        ->default('EUR')
                        ->maxLength(3)
                        ->helperText('Code ISO 4217 de trois lettres, par exemple EUR.'),
                ]),

            Section::make('Notes')
                ->schema([
                    Textarea::make('billing_notes')
                        ->label('Notes de facturation')
                        ->rows(4)
                        ->maxLength(5000),
                    Textarea::make('commercial_notes')
                        ->label('Notes commerciales')
                        ->rows(4)
                        ->maxLength(5000),
                ])
                ->columns(2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'payment_term_days' => null,
            'payment_due_rule' => null,
            'payment_method' => null,
            'billing_address_id' => null,
            'late_payment_penalty_rate' => null,
            'recovery_fee_amount' => null,
            'discount_type' => null,
            'discount_value' => null,
            'pricing_category' => null,
            'currency' => 'EUR',
            'billing_notes' => null,
            'commercial_notes' => null,
            'archived_billing_address_id' => null,
            'clear_archived_billing_address' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function recordData(ClientCommercialCondition $condition): array
    {
        return [
            'payment_term_days' => $condition->payment_term_days,
            'payment_due_rule' => $condition->payment_due_rule,
            'payment_method' => $condition->payment_method,
            'billing_address_id' => $condition->billing_address_id,
            'late_payment_penalty_rate' => $condition->late_payment_penalty_rate,
            'recovery_fee_amount' => $condition->recovery_fee_amount,
            'discount_type' => $condition->discount_type,
            'discount_value' => $condition->discount_value,
            'pricing_category' => $condition->pricing_category,
            'currency' => $condition->currency,
            'billing_notes' => $condition->billing_notes,
            'commercial_notes' => $condition->commercial_notes,
            'archived_billing_address_id' => null,
            'clear_archived_billing_address' => false,
        ];
    }
}
