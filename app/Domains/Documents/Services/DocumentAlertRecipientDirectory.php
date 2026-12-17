<?php

namespace App\Domains\Documents\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Répertoire des utilisateurs pouvant recevoir les alertes documentaires.
 *
 * L'application ne disposant pas de colonne de désactivation des comptes, un
 * utilisateur est considéré comme actif lorsqu'il possède un compte existant
 * avec une adresse e-mail vérifiée.
 */
final class DocumentAlertRecipientDirectory
{
    private const PERMISSION = 'documents.alerts.manage';

    private const VIEW_PERMISSION = 'documents.documents.view';

    /**
     * @return array<int, string>
     */
    public function options(User $actor): array
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les alertes documentaires.');
        }

        return User::query()
            ->whereNotNull('email_verified_at')
            ->orderBy('name')
            ->orderBy('email')
            ->get(['id', 'name', 'email'])
            ->mapWithKeys(static fn (User $user): array => [
                (int) $user->id => $user->name.' — '.$user->email,
            ])
            ->all();
    }

    /**
     * Valide et déduplique la sélection de destinataires actifs.
     *
     * @param  list<int>  $recipientIds
     * @return list<int>
     */
    public function resolveActiveIds(array $recipientIds): array
    {
        $uniqueIds = [];

        foreach ($recipientIds as $id) {
            if ($id <= 0) {
                throw $this->invalidRecipientSelection();
            }

            $uniqueIds[$id] = $id;
        }

        if ($uniqueIds === []) {
            return [];
        }

        $requestedIds = array_values($uniqueIds);
        $activeIds = User::query()
            ->whereIn('id', $requestedIds)
            ->whereNotNull('email_verified_at')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if (count($activeIds) !== count($requestedIds)) {
            throw $this->invalidRecipientSelection();
        }

        return $requestedIds;
    }

    /**
     * Retourne les destinataires réellement joignables : compte actif
     * (adresse vérifiée) et autorisé à consulter les documents.
     *
     * @param  list<int>  $recipientIds
     * @return array<int, User> Indexé par identifiant utilisateur.
     */
    public function deliverableUsers(array $recipientIds): array
    {
        $ids = array_values(array_unique(array_filter(
            $recipientIds,
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        $users = User::query()
            ->whereIn('id', $ids)
            ->whereNotNull('email_verified_at')
            ->orderBy('id')
            ->get();

        $deliverable = [];

        foreach ($users as $user) {
            if (! $user->can(self::VIEW_PERMISSION)) {
                continue;
            }

            $deliverable[(int) $user->getKey()] = $user;
        }

        return $deliverable;
    }

    private function invalidRecipientSelection(): ValidationException
    {
        return ValidationException::withMessages([
            'recipient_ids' => 'Un ou plusieurs destinataires sélectionnés sont introuvables ou inactifs.',
        ]);
    }
}
