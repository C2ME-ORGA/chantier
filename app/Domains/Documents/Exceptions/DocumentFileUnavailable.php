<?php

namespace App\Domains\Documents\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Fichier documentaire indisponible au téléchargement.
 *
 * Le message reste générique : aucun chemin, nom physique ou identifiant
 * d'opération de stockage n'est exposé. La cause technique éventuelle est
 * conservée dans l'exception précédente pour le diagnostic interne.
 */
final class DocumentFileUnavailable extends RuntimeException
{
    public function __construct(
        public readonly DocumentFileUnavailableReason $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct('Le fichier documentaire est indisponible.', 0, $previous);
    }
}
