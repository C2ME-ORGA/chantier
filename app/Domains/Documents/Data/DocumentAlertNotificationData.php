<?php

namespace App\Domains\Documents\Data;

use Carbon\CarbonImmutable;

/**
 * Données nécessaires à l'affichage d'une alerte documentaire.
 *
 * Aucune donnée interne de stockage ni aucun lien direct vers un fichier privé
 * ne sont transportés.
 */
final readonly class DocumentAlertNotificationData
{
    public function __construct(
        public int $documentId,
        public int $documentVersionId,
        public int $clientId,
        public string $clientName,
        public string $documentTitle,
        public ?string $categoryName,
        public CarbonImmutable $expiresAt,
        public DocumentAlertType $alertType,
        public ?int $daysBefore,
        public int $daysUntilExpiration,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'event' => 'document.expiration.alert',
            'document_id' => $this->documentId,
            'document_version_id' => $this->documentVersionId,
            'client_id' => $this->clientId,
            'client_name' => $this->clientName,
            'document_title' => $this->documentTitle,
            'category_name' => $this->categoryName,
            'expires_at' => $this->expiresAt->toDateString(),
            'alert_type' => $this->alertType->value,
            'days_before' => $this->daysBefore,
            'days_until_expiration' => $this->daysUntilExpiration,
        ];
    }
}
