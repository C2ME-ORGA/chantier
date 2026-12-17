<?php

namespace App\Domains\Documents\Data;

use Carbon\CarbonImmutable;

/**
 * Alerte d'échéance due pour la version courante d'un document.
 */
final readonly class DocumentAlertCandidate
{
    public function __construct(
        public int $documentId,
        public int $documentVersionId,
        public int $clientId,
        public string $documentTitle,
        public ?string $categoryName,
        public CarbonImmutable $expiresAt,
        public DocumentAlertType $alertType,
        public ?int $daysBefore,
    ) {}

    public function thresholdDays(): int
    {
        return $this->daysBefore ?? 0;
    }

    public function daysUntilExpiration(CarbonImmutable $today): int
    {
        $todayUtc = CarbonImmutable::createFromFormat('!Y-m-d', $today->toDateString(), 'UTC');
        $expiryUtc = CarbonImmutable::createFromFormat('!Y-m-d', $this->expiresAt->toDateString(), 'UTC');

        if (! $todayUtc instanceof CarbonImmutable || ! $expiryUtc instanceof CarbonImmutable) {
            return 0;
        }

        return (int) $todayUtc->diffInDays($expiryUtc, false);
    }
}
