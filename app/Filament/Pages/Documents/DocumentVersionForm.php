<?php

namespace App\Filament\Pages\Documents;

use Filament\Forms\Components\DatePicker;

/**
 * Formulaire d'ajout d'une nouvelle version documentaire.
 */
final class DocumentVersionForm
{
    /**
     * @return array<int, mixed>
     */
    public static function schema(): array
    {
        return [
            DocumentForm::fileField(),
            DatePicker::make('issued_at')
                ->label('Date d’émission')
                ->helperText('Date facultative au format AAAA-MM-JJ.'),
            DatePicker::make('expires_at')
                ->label('Date d’expiration')
                ->helperText('Date facultative au format AAAA-MM-JJ.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'file' => null,
            'issued_at' => null,
            'expires_at' => null,
        ];
    }
}
