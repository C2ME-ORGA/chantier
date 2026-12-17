<?php

namespace App\Domains\Documents\Data;

use Carbon\CarbonImmutable;

/**
 * Élément d'historique d'une version documentaire.
 *
 * Aucune donnée interne de stockage n'est exposée à l'interface.
 */
final readonly class DocumentVersionItem
{
    public function __construct(
        public int $id,
        public int $versionNumber,
        public string $originalName,
        public string $mimeType,
        public int $sizeBytes,
        public string $checksumSha256,
        public ?int $uploadedByUserId,
        public ?CarbonImmutable $issuedAt,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $expiresAt,
        public DocumentExpirationState $expirationState,
    ) {}
}
