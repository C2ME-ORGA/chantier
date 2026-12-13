<?php

namespace App\Domains\Documents\Data;

/**
 * Flux de téléchargement d'une version documentaire.
 *
 * Le flux est une ressource PHP ouverte. Le service qui construit le DTO
 * transfère la responsabilité de sa fermeture au consommateur : le contrôleur
 * ou l'interface doit fermer la ressource après l'avoir consommée.
 *
 * Aucun chemin, nom physique ou identifiant d'opération de stockage n'est
 * exposé.
 */
final readonly class DocumentDownload
{
    /**
     * @param  resource  $stream
     */
    public function __construct(
        public mixed $stream,
        public string $originalName,
        public string $mimeType,
        public int $sizeBytes,
    ) {}
}
