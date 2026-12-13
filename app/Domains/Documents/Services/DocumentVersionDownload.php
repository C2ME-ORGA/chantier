<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentDownload;
use App\Domains\Documents\Exceptions\DocumentFileUnavailable;
use App\Domains\Documents\Exceptions\DocumentFileUnavailableReason;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use League\Flysystem\UnableToReadFile;
use Throwable;

/**
 * Prépare le téléchargement sécurisé d'une version documentaire.
 *
 * La version est toujours recherchée par le couple document/version afin
 * d'empêcher un IDOR. Le flux est ouvert avant de rendre le DTO et reste sous
 * la responsabilité du service tant que le DTO n'a pas été retourné.
 */
final class DocumentVersionDownload
{
    public function __construct(
        private readonly DocumentFileStorage $storage,
    ) {}

    public function read(
        User $actor,
        int $documentId,
        int $versionId,
    ): ?DocumentDownload {
        if (! $actor->can('documents.versions.download')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à télécharger ce document.');
        }

        if ($documentId < 1 || $versionId < 1) {
            return null;
        }

        $version = DocumentVersion::query()
            ->where('document_id', $documentId)
            ->whereKey($versionId)
            ->first();

        if (! $version instanceof DocumentVersion) {
            return null;
        }

        $expectedPath = $version->storage_operation_id.'/'.$version->storage_name;

        if ($version->storage_path !== $expectedPath) {
            throw new DocumentFileUnavailable(DocumentFileUnavailableReason::InvalidMetadata);
        }

        $stream = null;

        try {
            try {
                $stream = $this->storage->readStream($version->storage_path);
            } catch (InvalidArgumentException $exception) {
                throw new DocumentFileUnavailable(
                    DocumentFileUnavailableReason::InvalidMetadata,
                    $exception,
                );
            } catch (UnableToReadFile $exception) {
                throw new DocumentFileUnavailable(
                    $this->readFailureReason($exception),
                    $exception,
                );
            } catch (Throwable $exception) {
                throw new DocumentFileUnavailable(
                    DocumentFileUnavailableReason::ReadFailure,
                    $exception,
                );
            }

            $stats = fstat($stream);

            if ($stats === false) {
                throw new DocumentFileUnavailable(DocumentFileUnavailableReason::ReadFailure);
            }

            if ($stats['size'] !== $version->size_bytes) {
                throw new DocumentFileUnavailable(DocumentFileUnavailableReason::InvalidMetadata);
            }

            if (! rewind($stream)) {
                throw new DocumentFileUnavailable(DocumentFileUnavailableReason::ReadFailure);
            }

            $download = new DocumentDownload(
                stream: $stream,
                originalName: $version->original_name,
                mimeType: $version->mime_type,
                sizeBytes: $version->size_bytes,
            );

            // La responsabilité du flux est transférée au consommateur.
            $stream = null;

            return $download;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function readFailureReason(UnableToReadFile $exception): DocumentFileUnavailableReason
    {
        return str_contains(strtolower($exception->reason()), 'no such file or directory')
            ? DocumentFileUnavailableReason::Missing
            : DocumentFileUnavailableReason::ReadFailure;
    }
}
