<?php

namespace App\Domains\Clients\Data;

use App\Domains\Clients\Models\ClientInteraction;

/**
 * Catégories filtrables de la timeline client.
 *
 * Les clés de journal reprennent la classification de présentation des
 * événements automatiques ; les catégories d’interaction réutilisent les
 * constantes de ClientInteraction.
 */
final class ClientActivityTimelineCategory
{
    public const ALL = '';

    public const CLIENT = 'client';

    public const ESTABLISHMENT = 'establishment';

    public const CONTACT = 'contact';

    public const ADDRESS = 'address';

    public const COMMERCIAL_CONDITIONS = 'commercial_conditions';

    public const DOCUMENT = 'document';

    public const NOTE = 'note';

    public const INTERACTION = 'interaction';

    public const OTHER = 'other';

    public const ACTION_PREFIX_DOCUMENT = 'client_document.';

    public const ACTION_PREFIX_COMMERCIAL_CONDITIONS = 'client_commercial_condition.';

    public const ACTION_PREFIX_ESTABLISHMENT = 'client_establishment.';

    public const ACTION_PREFIX_CONTACT = 'client_contact.';

    public const ACTION_PREFIX_ADDRESS = 'client_address.';

    public const ACTION_PREFIX_CLIENT = 'client.';

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        $labels = [
            self::CLIENT => 'Client',
            self::ESTABLISHMENT => 'Établissement',
            self::CONTACT => 'Contact',
            self::ADDRESS => 'Adresse',
            self::COMMERCIAL_CONDITIONS => 'Conditions commerciales',
            self::DOCUMENT => 'Document',
            self::NOTE => 'Note',
            self::INTERACTION => 'Interactions commerciales (toutes)',
        ];

        foreach (ClientInteraction::CATEGORY_LABELS as $value => $label) {
            $labels[$value] = 'Interaction — '.$label;
        }

        $labels[self::OTHER] = 'Autre';

        return $labels;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [self::ALL => 'Toutes les catégories'] + self::labels();
    }

    public static function isValid(string $category): bool
    {
        return $category === self::ALL || array_key_exists($category, self::labels());
    }

    public static function normalize(?string $category): string
    {
        if (! is_string($category)) {
            return self::ALL;
        }

        $category = trim($category);

        return self::isValid($category) ? $category : self::ALL;
    }
}
