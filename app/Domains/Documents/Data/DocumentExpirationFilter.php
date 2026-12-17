<?php

namespace App\Domains\Documents\Data;

/**
 * Filtres de liste portant sur l'échéance de la dernière version.
 *
 * L'absence de filtre (« Tous ») est représentée par NULL dans les critères.
 */
enum DocumentExpirationFilter: string
{
    case Expired = 'expired';
    case DueSoon = 'due_soon';
    case Valid = 'valid';
    case WithoutExpiration = 'without_expiration';
}
