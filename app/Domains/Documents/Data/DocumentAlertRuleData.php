<?php

namespace App\Domains\Documents\Data;

/**
 * Seuil de prévenance configurable avant l'expiration d'une version.
 */
final readonly class DocumentAlertRuleData
{
    public function __construct(
        public int $daysBefore,
        public bool $isEnabled,
    ) {}
}
