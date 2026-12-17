<?php

namespace App\Domains\Documents\Data;

/**
 * Indicateurs d'une exécution du traitement des alertes documentaires.
 */
final readonly class DocumentAlertRunSummary
{
    public function __construct(
        public int $examinedDocuments = 0,
        public int $detectedAlerts = 0,
        public int $sentAlerts = 0,
        public int $alreadyTreatedAlerts = 0,
        public int $skippedAlerts = 0,
        public int $failedAlerts = 0,
    ) {}
}
