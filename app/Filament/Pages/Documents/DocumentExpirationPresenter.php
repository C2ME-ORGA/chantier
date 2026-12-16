<?php

namespace App\Filament\Pages\Documents;

use App\Domains\Documents\Data\DocumentExpirationFilter;
use App\Domains\Documents\Data\DocumentExpirationState;

/**
 * Libellés et couleurs de présentation des états d'échéance documentaire.
 */
final class DocumentExpirationPresenter
{
    public static function label(DocumentExpirationState $state): string
    {
        return match ($state) {
            DocumentExpirationState::None => 'Sans échéance',
            DocumentExpirationState::Valid => 'Valide',
            DocumentExpirationState::DueSoon => 'Arrive à échéance',
            DocumentExpirationState::Expired => 'Expiré',
        };
    }

    /**
     * Couleur Filament pour les colonnes et badges de table.
     */
    public static function color(DocumentExpirationState $state): string
    {
        return match ($state) {
            DocumentExpirationState::None => 'gray',
            DocumentExpirationState::Valid => 'success',
            DocumentExpirationState::DueSoon => 'warning',
            DocumentExpirationState::Expired => 'danger',
        };
    }

    /**
     * Couleur du composant Blade c2me.status-badge.
     */
    public static function badgeColor(DocumentExpirationState $state): string
    {
        return match ($state) {
            DocumentExpirationState::None => 'neutral',
            DocumentExpirationState::Valid => 'success',
            DocumentExpirationState::DueSoon => 'warning',
            DocumentExpirationState::Expired => 'danger',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'all' => 'Tous',
            DocumentExpirationFilter::Expired->value => 'Expirés',
            DocumentExpirationFilter::DueSoon->value => 'Arrivent à échéance',
            DocumentExpirationFilter::Valid->value => 'Valides',
            DocumentExpirationFilter::WithoutExpiration->value => 'Sans échéance',
        ];
    }
}
