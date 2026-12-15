<?php

namespace App\Filament\Pages\Clients;

use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Services\ClientCustomFieldFormData;
use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Auth;

/**
 * Builds the dynamic custom fields section of the client create/edit forms.
 *
 * Only active definitions are offered. The field stays visible for the client
 * types covered by its scope, and the server-side actions remain authoritative
 * for permissions and required-field validation.
 */
final class ClientCustomFieldFormSchema
{
    public static function section(): ?Section
    {
        $actor = Auth::user();

        if (! $actor instanceof User || ! $actor->can('clients.champs_personnalises.update')) {
            return null;
        }

        $definitions = ClientCustomFieldDefinition::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($definitions->isEmpty()) {
            return null;
        }

        return Section::make('Champs personnalisés')
            ->description('Champs complémentaires définis pour les fiches clients.')
            ->icon('heroicon-o-adjustments-horizontal')
            ->schema($definitions->map(
                static fn (ClientCustomFieldDefinition $definition): Field => self::component($definition),
            )->all())
            ->columns(2);
    }

    private static function component(ClientCustomFieldDefinition $definition): Field
    {
        $name = 'custom_fields.'.ClientCustomFieldFormData::keyFor($definition);
        $appliesToType = static fn (Get $get): bool => $definition->scope->matches((string) $get('type'));

        $field = match ($definition->type) {
            ClientCustomFieldType::Text => TextInput::make($name),
            ClientCustomFieldType::LongText => Textarea::make($name)
                ->rows(4)
                ->columnSpanFull(),
            ClientCustomFieldType::Integer => TextInput::make($name)
                ->numeric()
                ->step(1)
                ->rules(['integer']),
            ClientCustomFieldType::Decimal => TextInput::make($name)
                ->numeric()
                ->step(0.0001)
                ->rules(['decimal:0,4']),
            ClientCustomFieldType::Date => DatePicker::make($name),
            ClientCustomFieldType::Boolean => Select::make($name)
                ->options([
                    '1' => 'Oui',
                    '0' => 'Non',
                ])
                ->placeholder('Non renseigné')
                ->native(false),
            ClientCustomFieldType::Select => self::selectField($definition, $name),
            ClientCustomFieldType::Url => TextInput::make($name)
                ->rules(['url:http,https']),
        };

        return $field
            ->label($definition->label)
            ->helperText($definition->description)
            ->visible($appliesToType)
            ->required(static fn (Get $get): bool => $definition->is_required && $appliesToType($get));
    }

    private static function selectField(ClientCustomFieldDefinition $definition, string $name): Select
    {
        $options = [];
        $activeStates = [];

        foreach ($definition->optionList() as $option) {
            $options[$option->value] = $option->label;
            $activeStates[$option->value] = $option->isActive;
        }

        return Select::make($name)
            ->options($options)
            ->placeholder('Non renseigné')
            ->native(false)
            ->disableOptionWhen(static fn (string $value): bool => ! ($activeStates[$value] ?? true));
    }
}
