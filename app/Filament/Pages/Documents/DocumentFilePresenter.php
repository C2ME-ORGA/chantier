<?php

namespace App\Filament\Pages\Documents;

use App\Domains\Documents\Data\DocumentFileFormat;
use Illuminate\Support\Number;

/**
 * Présentation lisible des métadonnées de fichier documentaire.
 *
 * Les valeurs MIME brutes ne sont jamais affichées à l'utilisateur.
 */
final class DocumentFilePresenter
{
    public static function typeLabel(?string $mimeType): string
    {
        if ($mimeType === null || trim($mimeType) === '') {
            return 'Non renseigné';
        }

        foreach (DocumentFileFormat::cases() as $format) {
            if ($format->mimeType() !== $mimeType) {
                continue;
            }

            return match ($format) {
                DocumentFileFormat::Pdf => 'PDF',
                DocumentFileFormat::Jpeg => 'Image JPEG',
                DocumentFileFormat::Png => 'Image PNG',
                DocumentFileFormat::Docx => 'Document Word (DOCX)',
                DocumentFileFormat::Xlsx => 'Classeur Excel (XLSX)',
            };
        }

        return 'Fichier';
    }

    public static function sizeLabel(?int $sizeBytes): string
    {
        if ($sizeBytes === null || $sizeBytes < 0) {
            return 'Non renseignée';
        }

        return Number::fileSize($sizeBytes, precision: 1, maxPrecision: 1);
    }
}
