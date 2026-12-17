<?php

namespace App\Domains\Documents\Actions;

use App\Domains\Clients\Contracts\ClientAvailability;
use App\Domains\Clients\Contracts\ClientDocumentActivity;
use App\Domains\Documents\Data\StoredDocumentFile;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Services\DocumentExpirationService;
use App\Domains\Documents\Services\DocumentFileStorage;
use App\Domains\Documents\Services\DocumentStoreCompensator;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Creates a document and its first version in one SQL transaction.
 *
 * The physical file is written before the transaction by DocumentFileStorage.
 * The explicit transaction state machine below decides whether the file may be
 * deleted when the SQL write fails, and preserves the original exception in
 * every case.
 *
 * The Action owns the root SQL transaction. It refuses to run inside an
 * enclosing transaction: the inner commit would only release a savepoint, and
 * a later rollback of the caller would orphan the stored file.
 *
 * Client availability is checked once before file storage and again under a
 * row lock inside the transaction. The second check serializes document
 * creation against client archiving.
 */
final class StoreDocument
{
    private const INITIAL_STATUS = 'draft';

    public function __construct(
        private readonly DocumentFileStorage $documentFileStorage,
        private readonly ClientAvailability $clientAvailability,
        private readonly DocumentStoreCompensator $compensator,
        private readonly ClientDocumentActivity $clientDocumentActivity,
        private readonly DocumentExpirationService $documentExpiration,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(
        User $actor,
        int $clientId,
        UploadedFile $file,
        array $data,
    ): Document {
        if (! $actor->can('documents.documents.create')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à créer un document.');
        }

        $title = $this->requiredString(
            $data['title'] ?? null,
            'title',
            'Le titre du document',
            255,
        );
        if (array_key_exists('type', $data)) {
            throw ValidationException::withMessages([
                'type' => 'Le type libre n’est pas accepté : sélectionnez une catégorie documentaire.',
            ]);
        }

        $categoryId = $this->requiredCategoryId($data['category_id'] ?? null);
        $description = $this->optionalString(
            $data['description'] ?? null,
            'description',
            'La description du document doit être une chaîne de caractères.',
        );
        $issuedAt = $this->optionalDate($data['issued_at'] ?? null);
        $expiresAt = $this->documentExpiration->parseDate($data['expires_at'] ?? null);

        if (! DocumentCategory::query()->whereKey($categoryId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'category_id' => 'La catégorie documentaire sélectionnée est introuvable ou désactivée.',
            ]);
        }

        if (! $this->clientAvailability->isAvailable($clientId)) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est introuvable, archivé ou indisponible.',
            ]);
        }

        if (DB::transactionLevel() > 0) {
            throw new LogicException(
                'StoreDocument doit être exécuté hors de toute transaction englobante.',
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

            if (! $this->clientAvailability->lockAvailable($clientId)) {
                throw ValidationException::withMessages([
                    'client_id' => 'Le client est introuvable, archivé ou indisponible.',
                ]);
            }

            $category = DocumentCategory::query()
                ->whereKey($categoryId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $category instanceof DocumentCategory) {
                throw ValidationException::withMessages([
                    'category_id' => 'La catégorie documentaire sélectionnée est introuvable ou désactivée.',
                ]);
            }

            $document = Document::create([
                'client_id' => $clientId,
                'category_id' => (int) $category->getKey(),
                'original_name' => $storedFile->originalName,
                'title' => $title,
                'description' => $description,
                'type' => (string) $category->code,
                'mime_type' => $storedFile->mimeType,
                'status' => self::INITIAL_STATUS,
                'created_by_user_id' => $actor->getKey(),
            ]);

            $document->versions()->create([
                'version_number' => 1,
                'original_name' => $storedFile->originalName,
                'storage_operation_id' => $storedFile->storageOperationId,
                'storage_name' => $storedFile->storageName,
                'storage_path' => $storedFile->storagePath,
                'mime_type' => $storedFile->mimeType,
                'size_bytes' => $storedFile->sizeBytes,
                'checksum_sha256' => $storedFile->checksumSha256,
                'uploaded_by_user_id' => $actor->getKey(),
                'issued_at' => $issuedAt,
                'expires_at' => $expiresAt?->format('Y-m-d'),
            ]);

            $this->clientDocumentActivity->recordDocumentCreated(
                (int) $document->client_id,
                (int) $actor->getKey(),
                (string) $document->title,
                (string) $category->name,
                (string) $document->original_name,
            );

            $commitAttempted = true;
            $connection->commit();

            return $document;
        } catch (Throwable $exception) {
            $rollbackSucceeded = false;

            if ($transactionStarted && $connection instanceof Connection) {
                $rollbackSucceeded = $this->rollback($connection, $storedFile);
            }

            // A failed commit or a failed rollback leaves the SQL state
            // uncertain. Only a transaction that never started, or that was
            // explicitly rolled back, allows unconditional file deletion.
            $ambiguous = $transactionStarted
                && ($commitAttempted || ! $rollbackSucceeded);

            $this->compensator->compensate($storedFile, $ambiguous);

            throw $exception;
        }
    }

    private function requiredCategoryId(mixed $value): int
    {
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }

        if (! is_int($value) || $value < 1) {
            throw ValidationException::withMessages([
                'category_id' => 'La catégorie documentaire est obligatoire.',
            ]);
        }

        return $value;
    }

    private function requiredString(mixed $value, string $field, string $label, int $maxLength): string
    {
        $normalized = $this->stringOrNull($value);

        if ($normalized === null) {
            throw ValidationException::withMessages([
                $field => sprintf('%s est obligatoire.', $label),
            ]);
        }

        if (mb_strlen($normalized) > $maxLength) {
            throw ValidationException::withMessages([
                $field => sprintf('%s ne peut pas dépasser %d caractères.', $label, $maxLength),
            ]);
        }

        return $normalized;
    }

    private function optionalString(mixed $value, string $field, string $message): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([$field => $message]);
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function optionalDate(mixed $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'issued_at' => 'La date d’émission du document est invalide.',
            ]);
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'issued_at' => 'La date d’émission du document est invalide.',
            ]);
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
            Log::warning('documents.store.rollback_failed', [
                'storage_operation_id' => $file->storageOperationId,
                'exception' => $exception::class,
            ]);

            return false;
        }
    }
}
