<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Models\Client;
use App\Models\User;

/**
 * Internal adapter between the public document activity contract and the
 * client activity journal.
 *
 * The contract exposes scalar identifiers only; this service resolves the
 * client and actor models before delegating to ClientActivityRecorder. It must
 * be called inside the caller's transaction.
 */
final class ClientDocumentActivityRecorder
{
    public function __construct(
        private readonly ClientActivityRecorder $recorder,
    ) {}

    public function recordDocumentCreated(
        int $clientId,
        int $actorUserId,
        string $title,
        string $categoryName,
        string $fileName,
    ): void {
        $this->recorder->recordDocumentCreated(
            $this->actor($actorUserId),
            $this->client($clientId),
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
        $this->recorder->recordDocumentVersionAdded(
            $this->actor($actorUserId),
            $this->client($clientId),
            $title,
            $versionNumber,
            $fileName,
        );
    }

    private function client(int $clientId): Client
    {
        return Client::withArchived()->findOrFail($clientId);
    }

    private function actor(int $actorUserId): User
    {
        return User::query()->findOrFail($actorUserId);
    }
}
