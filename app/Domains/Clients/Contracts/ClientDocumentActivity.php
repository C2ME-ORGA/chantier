<?php

namespace App\Domains\Clients\Contracts;

use App\Domains\Clients\Services\ClientDocumentActivityRecorder;

/**
 * Public contract used by the Documents domain to historise document activity
 * in the client timeline.
 *
 * The caller passes scalar identifiers only: no Eloquent model crosses the
 * domain boundary. The internal recorder resolves the client and actor and
 * delegates the journal write to ClientActivityRecorder.
 *
 * The caller must invoke these methods inside its own transaction so a journal
 * failure rolls back the document write. This contract never opens, commits or
 * rolls back a transaction.
 */
final class ClientDocumentActivity
{
    public function __construct(
        private readonly ClientDocumentActivityRecorder $recorder,
    ) {}

    public function recordDocumentCreated(
        int $clientId,
        int $actorUserId,
        string $title,
        string $categoryName,
        string $fileName,
    ): void {
        $this->recorder->recordDocumentCreated(
            $clientId,
            $actorUserId,
            $title,
            $categoryName,
            $fileName,
        );
    }

    public function recordVersionAdded(
        int $clientId,
        int $actorUserId,
        string $title,
        int $versionNumber,
        string $fileName,
    ): void {
        $this->recorder->recordVersionAdded(
            $clientId,
            $actorUserId,
            $title,
            $versionNumber,
            $fileName,
        );
    }
}
