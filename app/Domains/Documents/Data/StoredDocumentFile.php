<?php

namespace App\Domains\Documents\Data;

/**
 * Métadonnées d'un fichier documentaire écrit sur le disque privé.
 *
 * Ce DTO ne persiste rien et ne contient aucune règle métier. Il transporte
 * les valeurs que la future Action devra enregistrer dans DocumentVersion.
 */
final readonly class StoredDocumentFile
{
    public function __construct(
        public string $storageOperationId,
        public string $storageName,
        public string $storagePath,
        public string $originalName,
        public string $mimeType,
        public int $sizeBytes,
        public string $checksumSha256,
    ) {}
}
