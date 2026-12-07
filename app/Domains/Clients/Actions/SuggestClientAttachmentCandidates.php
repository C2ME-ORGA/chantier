<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Data\ClientAttachmentSuggestion;
use App\Domains\Clients\Services\ClientAttachmentSuggestionService;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Authorized lookup of existing clients that could replace a new company draft.
 *
 * The action is read-only. It never creates, links or merges a client and does
 * not persist duplicate candidates.
 */
final class SuggestClientAttachmentCandidates
{
    public function __construct(
        private readonly ClientAttachmentSuggestionService $suggestionService,
    ) {}

    /**
     * @param  array<string, mixed>  $draft
     * @return list<ClientAttachmentSuggestion>
     */
    public function handle(User $actor, array $draft): array
    {
        if (! $actor->can('clients.clients.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les fiches clients existantes.');
        }

        return $this->suggestionService->suggest($draft);
    }
}
