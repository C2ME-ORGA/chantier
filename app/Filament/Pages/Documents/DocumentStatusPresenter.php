<?php

namespace App\Filament\Pages\Documents;

/**
 * Libellés et couleurs de présentation des statuts documentaires.
 */
final class DocumentStatusPresenter
{
    public static function label(string $status): string
    {
        return match ($status) {
            'draft' => 'Brouillon',
            'active' => 'Actif',
            'archived' => 'Archivé',
            default => $status,
        };
    }

    public static function color(string $status): string
    {
        return match ($status) {
            'active' => 'success',
            'archived' => 'warning',
            default => 'gray',
        };
    }
}
