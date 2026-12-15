<?php

namespace App\Filament\Pages\Documents;

/**
 * Libellés, couleurs et options de présentation des statuts documentaires.
 */
final class DocumentStatusPresenter
{
    public static function label(string $status): string
    {
        return match ($status) {
            'draft' => 'Brouillon',
            'active' => 'Actif',
            'archived' => 'Archivé',
            default => 'Statut inconnu',
        };
    }

    public static function color(string $status): string
    {
        return match ($status) {
            'active' => 'success',
            'archived' => 'warning',
            'draft' => 'gray',
            default => 'gray',
        };
    }

    public static function badgeColor(string $status): string
    {
        return match ($status) {
            'active' => 'success',
            'archived' => 'warning',
            'draft' => 'neutral',
            default => 'neutral',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'draft' => self::label('draft'),
            'active' => self::label('active'),
            'archived' => self::label('archived'),
        ];
    }
}
