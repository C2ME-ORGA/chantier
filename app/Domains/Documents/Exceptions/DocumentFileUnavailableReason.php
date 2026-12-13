<?php

namespace App\Domains\Documents\Exceptions;

/**
 * Raison métier ou technique d'indisponibilité d'un fichier documentaire.
 */
enum DocumentFileUnavailableReason: string
{
    case Missing = 'missing';
    case InvalidMetadata = 'invalid_metadata';
    case ReadFailure = 'read_failure';
}
