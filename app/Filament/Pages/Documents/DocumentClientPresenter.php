<?php

namespace App\Filament\Pages\Documents;

/**
 * Libellés de présentation des types de clients.
 */
final class DocumentClientPresenter
{
    public static function typeLabel(?string $type): string
    {
        return match ($type) {
            'company' => 'Entreprise',
            'individual' => 'Particulier',
            default => 'Non renseigné',
        };
    }
}
