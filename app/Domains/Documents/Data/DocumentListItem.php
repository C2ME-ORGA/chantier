<?php

namespace App\Domains\Documents\Data;

use Carbon\CarbonImmutable;

/**
 * Élément de liste documentaire.
 *
 * Aucune donnée interne de stockage n'est exposée à l'interface.
 */
final readonly class DocumentListItem
{
    public function __construct(
        public int $id,
        public int $clientId,
        public string $title,
        public ?string $description,
        public ?int $categoryId,
        public ?string $categoryName,
        public ?string $categoryCode,
        public ?bool $categoryIsActive,
        public string $type,
        public string $status,
        public string $originalName,
        public string $mimeType,
        public int $versionsCount,
        public ?int $latestVersionNumber,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $updatedAt,
        public ?CarbonImmutable $latestVersionExpiresAt,
        public DocumentExpirationState $expirationState,
    ) {}
}
