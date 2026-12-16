<?php

namespace App\Domains\Documents\Data;

use Carbon\CarbonImmutable;

/**
 * Métadonnées de la dernière version d'un document.
 *
 * Aucune donnée interne de stockage n'est exposée à l'interface.
 */
final readonly class DocumentLatestVersion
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
