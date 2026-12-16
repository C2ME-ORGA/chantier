<?php

namespace App\Domains\Documents\Data;

/**
 * État d'échéance calculé pour une version documentaire.
 */
enum DocumentExpirationState: string
{
    case None = 'none';
    case Valid = 'valid';
    case DueSoon = 'due_soon';
    case Expired = 'expired';
}
