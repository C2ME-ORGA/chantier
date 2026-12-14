<?php

namespace App\Filament\Pages\Documents;

use Illuminate\Support\Str;

/**
 * Traduction centralisée des catégories documentaires stockées dans `type`.
 *
 * La colonne `type` reste une chaîne libre côté domaine Documents ; ce
 * présentateur ne modifie jamais la valeur persistée.
 */
final class DocumentTypePresenter
{
    public static function label(?string $type): string
    {
        $normalized = Str::lower(trim((string) $type));

        if ($normalized === '') {
            return 'Non catégorisé';
        }

        return match ($normalized) {
            'plan' => 'Plan',
            'contrat' => 'Contrat',
            'commande' => 'Commande',
            'certificat' => 'Certificat',
            'facture' => 'Facture',
            'devis' => 'Devis',
            'rapport' => 'Rapport',
            'autre' => 'Autre',
            default => Str::headline($type),
        };
    }

    public static function color(?string $type): string
    {
        return trim((string) $type) === '' ? 'gray' : 'primary';
    }

    public static function badgeColor(?string $type): string
    {
        return trim((string) $type) === '' ? 'neutral' : 'primary';
    }
}
