<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\StoredDocumentFile;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies the file-storage side of the StoreDocument failure protocol.
 *
 * This service never throws: the Action must always rethrow the original
 * exception, even when the physical cleanup fails.
 */
final class DocumentStoreCompensator
{
    public function __construct(
        private readonly DocumentFileStorage $storage,
        private readonly DocumentVersionPresence $presence,
    ) {}

    public function compensate(StoredDocumentFile $file, bool $ambiguous): void
    {
        if (! $ambiguous) {
            $this->deleteFile($file);

            return;
        }

        $exists = $this->presence->check($file->storageOperationId);

        if ($exists === true) {
            Log::warning('documents.store.version_present_after_ambiguous_commit', [
                'storage_operation_id' => $file->storageOperationId,
            ]);

            return;
        }

        if ($exists === null) {
            Log::warning('documents.store.orphan_suspected', [
                'storage_operation_id' => $file->storageOperationId,
            ]);

            return;
        }

        $this->deleteFile($file);
    }

    private function deleteFile(StoredDocumentFile $file): void
    {
        try {
            $this->storage->delete($file->storagePath);
        } catch (Throwable $exception) {
            Log::error('documents.store.compensation_failed', [
                'storage_operation_id' => $file->storageOperationId,
                'exception' => $exception::class,
            ]);
        }
    }
}
