<?php

namespace App\Domains\Documents\Services;

/**
 * Internal read port used only by the document storage compensation protocol.
 *
 * It must not be used by other domains. Its only purpose is to isolate the
 * fresh-connection check required when a database commit is ambiguous.
 */
interface DocumentVersionPresence
{
    /**
     * @return bool|null True when the version exists, false when its absence is
     *                   confirmed, null when the check itself failed.
     */
    public function check(string $storageOperationId): ?bool;
}
