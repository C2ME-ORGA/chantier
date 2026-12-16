<?php

namespace App\Filament\Pages\Documents;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;

/**
 * Shared form schema for creating and editing document categories.
 */
final class DocumentCategoryForm
{
    /**
     * @return array<int, mixed>
     */
    public static function schema(): array
    {
        return [
            TextInput::make('name')
                ->label('Libellé')
                ->required()
                ->maxLength(100),
            Textarea::make('description')
                ->label('Description')
                ->rows(3)
                ->columnSpanFull(),
            Toggle::make('is_active')
                ->label('Active')
                ->default(true)
                ->helperText('Une catégorie désactivée reste consultable pour l’historique mais n’est plus proposée à la création de nouveaux documents.'),
            TextInput::make('sort_order')
                ->label('Ordre d’affichage')
                ->numeric()
                ->step(1)
                ->rules(['integer', 'min:0'])
                ->default(0)
                ->helperText('Les catégories sont affichées par ordre croissant, puis par libellé.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'name' => '',
            'description' => null,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function recordData(array $record): array
    {
        return [
            'name' => $record['name'] ?? '',
            'description' => $record['description'] ?? null,
            'is_active' => (bool) ($record['is_active'] ?? true),
            'sort_order' => (int) ($record['sort_order'] ?? 0),
        ];
    }
}
