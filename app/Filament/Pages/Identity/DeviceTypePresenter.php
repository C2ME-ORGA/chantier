<?php

namespace App\Filament\Pages\Identity;

use Illuminate\Support\Str;

/**
 * Traduction centralisée des types d'appareils stockés dans `device_type`.
 *
 * La colonne `device_type` reste une chaîne libre côté domaine Identity ; ce
 * présentateur ne modifie jamais la valeur persistée.
 */
final class DeviceTypePresenter
{
    public static function label(?string $type): string
    {
        $normalized = Str::lower(trim((string) $type));

        if ($normalized === '') {
            return 'Non renseigné';
        }

        return match ($normalized) {
            'browser' => 'Navigateur web',
            'mobile' => 'Mobile',
            'tablet' => 'Tablette',
            'desktop' => 'Ordinateur',
            default => Str::headline((string) $type),
        };
    }
}
