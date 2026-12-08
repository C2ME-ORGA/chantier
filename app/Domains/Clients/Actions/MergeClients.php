<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Data\ClientMergeResult;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Services\ClientMergeExecutor;
use App\Models\User;

/**
 * Business entry point of the client merge engine.
 *
 * The action only authorizes the operation: compatibility checks, arbitration
 * validation, transfers and traceability are handled by the executor inside a
 * single transaction.
 */
final class MergeClients
{
    use InteractsWithClientRelations;

    public function __construct(
        private readonly ClientMergeExecutor $executor,
    ) {}

    /**
     * @param  array<int, mixed>  $decisions
     */
    public function handle(
        User $actor,
        Client $target,
        Client $source,
        array $decisions = [],
        ?string $expectedFingerprint = null,
    ): ClientMergeResult {
        $this->authorize($actor, 'clients.clients.merge', 'Vous n’êtes pas autorisé à fusionner ces fiches clients.');

        return $this->executor->execute($actor, $target, $source, $decisions, $expectedFingerprint);
    }
}
