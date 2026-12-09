<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Services\ClientCustomFieldRequirementValidator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Removes a custom field value from an active client.
 *
 * Deletion is centralized here so every caller checks the client lifecycle,
 * definition availability and required-field invariants before writing.
 */
final class DeleteClientCustomFieldValue
{
    use InteractsWithClientRelations;

    private const PERMISSION = 'clients.champs_personnalises.update';

    public function __construct(
        private readonly ClientCustomFieldRequirementValidator $requirements,
    ) {}

    public function handle(
        User $actor,
        Client $client,
        ClientCustomFieldDefinition $definition,
    ): bool {
        $this->authorize($actor, self::PERMISSION, 'Vous n’êtes pas autorisé à modifier les champs personnalisés de ce client.');

        return DB::transaction(function () use ($client, $definition): bool {
            $lockedClient = $this->lockActiveClient($client);

            if ($lockedClient->merged_into_client_id !== null || $lockedClient->merged_at !== null) {
                throw ValidationException::withMessages([
                    'client_id' => 'Le client est fusionné : aucune modification n’est autorisée.',
                ]);
            }

            $lockedDefinition = ClientCustomFieldDefinition::query()
                ->whereKey($definition->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedDefinition instanceof ClientCustomFieldDefinition) {
                throw ValidationException::withMessages([
                    'id' => 'La définition de champ personnalisé est introuvable.',
                ]);
            }

            $this->assertDefinitionAcceptsChanges($lockedDefinition, (string) $lockedClient->type);

            $value = ClientCustomFieldValue::query()
                ->where('client_id', $lockedClient->getKey())
                ->where('definition_id', $lockedDefinition->getKey())
                ->lockForUpdate()
                ->first();

            if (! $value instanceof ClientCustomFieldValue) {
                return false;
            }

            $value->delete();

            $this->requirements->assertSatisfied($lockedClient);

            return true;
        }, attempts: 3);
    }

    private function assertDefinitionAcceptsChanges(
        ClientCustomFieldDefinition $definition,
        string $clientType,
    ): void {
        if (! $definition->is_active) {
            throw ValidationException::withMessages([
                'custom_fields.'.$definition->code => 'Ce champ personnalisé est désactivé : sa valeur ne peut plus être modifiée.',
            ]);
        }

        if (! $definition->scope->matches($clientType)) {
            throw ValidationException::withMessages([
                'custom_fields.'.$definition->code => 'Ce champ personnalisé ne s’applique pas à ce type de client.',
            ]);
        }
    }
}
