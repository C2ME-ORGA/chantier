<?php

namespace App\Domains\Documents\Actions;

use App\Domains\Clients\Contracts\ClientDocumentActivity;
use App\Domains\Documents\Data\StoredDocumentFile;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentExpirationService;
use App\Domains\Documents\Services\DocumentFileStorage;
use App\Domains\Documents\Services\DocumentStoreCompensator;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Adds a version to an existing document.
 *
 * The physical file is written before the SQL transaction. The parent document
 * row is locked before the next version number is computed; the existing
 * unique constraint on (document_id, version_number) remains the final guard.
 *
 * The Action owns the root SQL transaction. It refuses to run inside an
 * enclosing transaction because the inner commit would only release a
 * savepoint, and a later caller rollback would orphan the stored file.
 */
final class StoreDocumentVersion
{
    private const ARCHIVED_STATUS = 'archived';

    public function __construct(
        private readonly DocumentFileStorage $documentFileStorage,
        private readonly DocumentStoreCompensator $compensator,
        private readonly ClientDocumentActivity $clientDocumentActivity,
        private readonly DocumentExpirationService $documentExpiration,
    ) {}

    public function handle(
        User $actor,
        Document|int $document,
        UploadedFile $file,
        ?DateTimeInterface $issuedAt = null,
        DateTimeInterface|string|null $expiresAt = null,
    ): DocumentVersion {
        if (! $actor->can('documents.versions.create')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à ajouter une version à ce document.');
        }

        $documentId = $document instanceof Document ? (int) $document->getKey() : $document;

        if ($documentId < 1) {
            throw ValidationException::withMessages([
                'document_id' => 'Le document est introuvable.',
            ]);
        }

        $currentDocument = Document::query()->whereKey($documentId)->first();

        if (! $currentDocument instanceof Document) {
            throw ValidationException::withMessages([
                'document_id' => 'Le document est introuvable.',
            ]);
        }

        if ($currentDocument->status === self::ARCHIVED_STATUS) {
            throw ValidationException::withMessages([
                'document_id' => 'Un document archivé ne peut pas recevoir de nouvelle version.',
            ]);
        }

        $normalizedExpiresAt = $this->documentExpiration->parseDate($expiresAt);

        if (DB::transactionLevel() > 0) {
            throw new LogicException(
                'StoreDocumentVersion doit être exécuté hors de toute transaction englobante.',
            );
        }

        $storedFile = $this->documentFileStorage->store($file);

        $connection = null;
        $transactionStarted = false;
        $commitAttempted = false;

        try {
            $connection = DB::connection();
            $connection->beginTransaction();
            $transactionStarted = true;

            $lockedDocument = Document::query()
                ->whereKey($documentId)
                ->lockForUpdate()
                ->first();

            if (! $lockedDocument instanceof Document) {
                throw ValidationException::withMessages([
                    'document_id' => 'Le document est introuvable.',
                ]);
            }

            if ($lockedDocument->status === self::ARCHIVED_STATUS) {
                throw ValidationException::withMessages([
                    'document_id' => 'Un document archivé ne peut pas recevoir de nouvelle version.',
                ]);
            }

            $nextVersionNumber = ((int) DocumentVersion::query()
                ->where('document_id', $lockedDocument->getKey())
                ->max('version_number')) + 1;

            $version = $lockedDocument->versions()->create([
                'version_number' => $nextVersionNumber,
                'original_name' => $storedFile->originalName,
                'storage_operation_id' => $storedFile->storageOperationId,
                'storage_name' => $storedFile->storageName,
                'storage_path' => $storedFile->storagePath,
                'mime_type' => $storedFile->mimeType,
                'size_bytes' => $storedFile->sizeBytes,
                'checksum_sha256' => $storedFile->checksumSha256,
                'uploaded_by_user_id' => $actor->getKey(),
                'issued_at' => $issuedAt,
                'expires_at' => $normalizedExpiresAt?->format('Y-m-d'),
            ]);

            $this->clientDocumentActivity->recordVersionAdded(
                (int) $lockedDocument->client_id,
                (int) $actor->getKey(),
                (string) $lockedDocument->title,
                (int) $version->version_number,
                (string) $version->original_name,
            );

            $commitAttempted = true;
            $connection->commit();

            return $version;
        } catch (Throwable $exception) {
            $rollbackSucceeded = false;

            if ($transactionStarted && $connection instanceof Connection) {
                $rollbackSucceeded = $this->rollback($connection, $storedFile);
            }

            // Mirrors StoreDocument's state machine: only a transaction that
            // never started or was explicitly rolled back allows unconditional
            // file deletion. A failed commit or rollback is verified on a
            // separate connection by the shared compensator.
            $ambiguous = $transactionStarted
                && ($commitAttempted || ! $rollbackSucceeded);

            $this->compensator->compensate($storedFile, $ambiguous);

            throw $exception;
        }
    }

    private function rollback(Connection $connection, StoredDocumentFile $file): bool
    {
        try {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }

            return true;
        } catch (Throwable $exception) {
            Log::warning('documents.store_version.rollback_failed', [
                'storage_operation_id' => $file->storageOperationId,
                'exception' => $exception::class,
            ]);

            return false;
        }
    }
}
