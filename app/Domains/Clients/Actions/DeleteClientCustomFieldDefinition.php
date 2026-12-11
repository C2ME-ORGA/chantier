<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Physically deletes an unused custom field definition.
 *
 * A definition owning at least one value can never be deleted: historical
 * client data must be preserved, so deactivation is the supported path.
 */
final class DeleteClientCustomFieldDefinition
{
    private const PERMISSION = 'clients.champs_personnalises.manage';

    public function handle(User $actor, ClientCustomFieldDefinition $definition): bool
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les champs personnalisés des clients.');
        }

        return DB::transaction(function () use ($definition): bool {
            $locked = ClientCustomFieldDefinition::query()
                ->whereKey($definition->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof ClientCustomFieldDefinition) {
                return false;
            }

            if ($locked->values()->exists()) {
                throw ValidationException::withMessages([
                    'id' => 'Ce champ personnalisé possède des valeurs : la suppression est interdite. Désactivez-le pour préserver les données existantes.',
                ]);
            }

            return (bool) $locked->delete();
        }, attempts: 3);
    }
}
