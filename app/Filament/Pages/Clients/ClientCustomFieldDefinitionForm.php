<?php

namespace App\Filament\Pages\Clients;

use App\Domains\Clients\Data\ClientCustomFieldOption;
use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Services\ClientCustomFieldRequirementValidator;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;

/**
 * Shared form schema for creating and editing custom field definitions.
 */
final class ClientCustomFieldDefinitionForm
{
    /**
     * @return array<int, mixed>
     */
    public static function schema(
        bool $typeLocked = false,
        ?ClientCustomFieldDefinition $definition = null,
    ): array {
        return [
            TextInput::make('label')
                ->label('Libellé')
                ->required()
                ->maxLength(150),
            Select::make('type')
                ->label('Type')
                ->options(self::typeOptions())
                ->required()
                ->live()
                ->native(false)
                ->disabled($typeLocked)
                ->helperText($typeLocked
                    ? 'Le type ne peut plus être modifié car des valeurs existent pour ce champ.'
                    : null),
            Select::make('scope')
                ->label('Périmètre')
                ->options(self::scopeOptions())
                ->required()
                ->live()
                ->native(false),
            Toggle::make('is_required')
                ->label('Champ obligatoire')
                ->live(),
            Callout::make('Activation du caractère obligatoire')
                ->warning()
                ->description(fn (Get $get): string => self::requiredWarning(
                    self::missingClients($get, $definition),
                ))
                ->visible(fn (Get $get): bool => (bool) $get('is_required')
                    && ! ($definition instanceof ClientCustomFieldDefinition && $definition->is_required))
                ->columnSpanFull(),
            Toggle::make('is_active')
                ->label('Actif')
                ->default(true),
            TextInput::make('sort_order')
                ->label('Ordre d’affichage')
                ->numeric()
                ->step(1)
                ->rules(['integer'])
                ->default(0),
            Textarea::make('description')
                ->label('Description')
                ->rows(3)
                ->columnSpanFull(),
            Repeater::make('options')
                ->label('Options')
                ->schema([
                    Hidden::make('original_value'),
                    TextInput::make('value')
                        ->label('Valeur technique')
                        ->required()
                        ->disabled(static fn (Get $get): bool => filled($get('original_value')))
                        ->dehydrated()
                        ->helperText('Immuable après création.'),
                    TextInput::make('label')
                        ->label('Libellé')
                        ->required(),
                    Toggle::make('is_active')
                        ->label('Active')
                        ->default(true),
                ])
                ->visible(static fn (Get $get): bool => $get('type') === ClientCustomFieldType::Select->value)
                ->minItems(1)
                ->defaultItems(1)
                ->reorderable()
                ->deletable(false)
                ->helperText('Une option ne peut pas être supprimée : désactivez-la pour la retirer de la saisie tout en conservant l’historique.')
                ->addActionLabel('Ajouter une option')
                ->columns(3)
                ->columnSpanFull(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'label' => '',
            'description' => null,
            'type' => ClientCustomFieldType::Text->value,
            'scope' => ClientCustomFieldScope::All->value,
            'is_required' => false,
            'is_active' => true,
            'sort_order' => 0,
            'options' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function recordData(ClientCustomFieldDefinition $definition): array
    {
        return [
            'label' => $definition->label,
            'description' => $definition->description,
            'type' => $definition->type->value,
            'scope' => $definition->scope->value,
            'is_required' => $definition->is_required,
            'is_active' => $definition->is_active,
            'sort_order' => $definition->sort_order,
            'options' => array_map(
                static fn (ClientCustomFieldOption $option): array => $option->toArray() + ['original_value' => $option->value],
                $definition->optionList(),
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        $options = [];

        foreach (ClientCustomFieldType::cases() as $type) {
            $options[$type->value] = $type->label();
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public static function scopeOptions(): array
    {
        $options = [];

        foreach (ClientCustomFieldScope::cases() as $scope) {
            $options[$scope->value] = $scope->label();
        }

        return $options;
    }

    /**
     * Counts the active clients of the selected scope whose value is missing.
     *
     * A definition that already is required never needs the warning, and the
     * count is only computed when the field is currently being made required.
     */
    private static function missingClients(Get $get, ?ClientCustomFieldDefinition $definition): int
    {
        if (! (bool) $get('is_required')
            || ($definition instanceof ClientCustomFieldDefinition && $definition->is_required)) {
            return 0;
        }

        $scope = ClientCustomFieldScope::tryFrom((string) $get('scope'));

        if (! $scope instanceof ClientCustomFieldScope) {
            return 0;
        }

        $validator = app(ClientCustomFieldRequirementValidator::class);

        return $definition instanceof ClientCustomFieldDefinition
            ? $validator->missingClientCount($definition, $scope)
            : $validator->missingClientCountForNewDefinition($scope);
    }

    private static function requiredWarning(int $missingClients): string
    {
        if ($missingClients === 0) {
            return 'Aucun client de ce périmètre ne manque actuellement de valeur. L’activation rendra ce champ obligatoire pour les prochaines modifications et créations.';
        }

        if ($missingClients === 1) {
            return '1 client de ce périmètre n’a pas de valeur valide pour ce champ. Activer le caractère obligatoire peut empêcher sa modification ou sa fusion tant qu’il n’est pas régularisé.';
        }

        return sprintf(
            '%d clients de ce périmètre n’ont pas de valeur valide pour ce champ. Activer le caractère obligatoire peut empêcher leur modification ou leur fusion tant qu’ils ne sont pas régularisés.',
            $missingClients,
        );
    }
}
