<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentAlertCandidate;
use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertEmissionStatus;
use App\Domains\Documents\Data\DocumentAlertLeasePolicy;
use App\Domains\Documents\Models\DocumentAlertEmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Persistance et transitions atomiques du registre des alertes documentaires.
 *
 * L'enregistrement repose sur l'index unique en base complété par
 * `insertOrIgnore` : une exécution concurrente ne peut pas créer deux lignes
 * pour la même combinaison. La réservation d'un envoi est matérialisée par un
 * jeton unique et une échéance de bail. Toutes les transitions vérifient le
 * couple émission + statut `processing` + jeton détenu afin qu'un processus
 * ancien ne puisse jamais modifier la réservation d'un autre processus.
 */
final class DocumentAlertEmissionRegistry
{
    /**
     * @return array{emission: DocumentAlertEmission, created: bool}
     */
    public function register(
        DocumentAlertCandidate $candidate,
        int $userId,
        DocumentAlertChannel $channel,
    ): array {
        $now = now()->toDateTimeString();
        $expiresAt = $candidate->expiresAt->toDateString();
        $alertType = $candidate->alertType->value;
        $daysBefore = $candidate->thresholdDays();

        $inserted = DB::table('document_alert_emissions')->insertOrIgnore([
            'document_id' => $candidate->documentId,
            'document_version_id' => $candidate->documentVersionId,
            'alert_type' => $alertType,
            'days_before' => $daysBefore,
            'expires_at' => $expiresAt,
            'user_id' => $userId,
            'channel' => $channel->value,
            'status' => DocumentAlertEmissionStatus::Pending->value,
            'claim_token' => null,
            'lease_expires_at' => null,
            'attempts' => 0,
            'last_error' => null,
            'sent_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $emission = DocumentAlertEmission::query()
            ->where('document_version_id', $candidate->documentVersionId)
            ->where('expires_at', $expiresAt)
            ->where('alert_type', $alertType)
            ->where('days_before', $daysBefore)
            ->where('user_id', $userId)
            ->where('channel', $channel->value)
            ->first();

        if (! $emission instanceof DocumentAlertEmission) {
            throw new RuntimeException('Impossible de relire l’émission d’alerte documentaire enregistrée.');
        }

        return [
            'emission' => $emission,
            'created' => $inserted > 0,
        ];
    }

    /**
     * Réserve atomiquement une émission en attente, en échec ou dont le bail
     * `processing` est expiré. Chaque réservation reçoit un jeton unique.
     */
    public function claim(DocumentAlertEmission $emission): ?DocumentAlertEmission
    {
        $token = (string) Str::uuid();
        $now = now();
        $nowString = $now->toDateTimeString();
        $leaseUntil = $now->copy()
            ->addMinutes(DocumentAlertLeasePolicy::LEASE_DURATION_MINUTES)
            ->toDateTimeString();
        $legacyStaleBefore = $now->copy()
            ->subMinutes(DocumentAlertLeasePolicy::LEASE_DURATION_MINUTES)
            ->toDateTimeString();

        $updated = DocumentAlertEmission::query()
            ->whereKey($emission->getKey())
            ->where(static function ($query) use ($nowString, $legacyStaleBefore): void {
                $query->whereIn('status', [
                    DocumentAlertEmissionStatus::Pending->value,
                    DocumentAlertEmissionStatus::Failed->value,
                ])->orWhere(static function ($query) use ($nowString, $legacyStaleBefore): void {
                    $query->where('status', DocumentAlertEmissionStatus::Processing->value)
                        ->where(static function ($query) use ($nowString, $legacyStaleBefore): void {
                            $query->where('lease_expires_at', '<=', $nowString)
                                ->orWhere(static function ($query) use ($legacyStaleBefore): void {
                                    $query->whereNull('lease_expires_at')
                                        ->where('updated_at', '<=', $legacyStaleBefore);
                                });
                        });
                });
            })
            ->update([
                'status' => DocumentAlertEmissionStatus::Processing->value,
                'claim_token' => $token,
                'lease_expires_at' => $leaseUntil,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => $nowString,
            ]);

        if ($updated !== 1) {
            return null;
        }

        $fresh = $emission->fresh();

        return $fresh instanceof DocumentAlertEmission ? $fresh : null;
    }

    /**
     * Renouvelle le bail uniquement pour le propriétaire courant du jeton.
     */
    public function renewLease(DocumentAlertEmission $emission): ?DocumentAlertEmission
    {
        $token = $this->ownershipToken($emission);

        if ($token === null) {
            return null;
        }

        $now = now();

        $updated = DocumentAlertEmission::query()
            ->whereKey($emission->getKey())
            ->where('status', DocumentAlertEmissionStatus::Processing->value)
            ->where('claim_token', $token)
            ->update([
                'lease_expires_at' => $now->copy()
                    ->addMinutes(DocumentAlertLeasePolicy::LEASE_DURATION_MINUTES)
                    ->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);

        if ($updated !== 1) {
            // MariaDB/MySQL renvoie 0 ligne modifiée si le nouveau bail est
            // identique à celui déjà enregistré dans la même seconde. On
            // vérifie alors que le jeton détient toujours la réservation.
            $current = DocumentAlertEmission::query()
                ->whereKey($emission->getKey())
                ->where('status', DocumentAlertEmissionStatus::Processing->value)
                ->where('claim_token', $token)
                ->first();

            return $current instanceof DocumentAlertEmission ? $current : null;
        }

        $fresh = $emission->fresh();

        return $fresh instanceof DocumentAlertEmission ? $fresh : null;
    }

    public function markSent(DocumentAlertEmission $emission): bool
    {
        $token = $this->ownershipToken($emission);

        if ($token === null) {
            return false;
        }

        $now = now();

        return DocumentAlertEmission::query()
            ->whereKey($emission->getKey())
            ->where('status', DocumentAlertEmissionStatus::Processing->value)
            ->where('claim_token', $token)
            ->update([
                'status' => DocumentAlertEmissionStatus::Sent->value,
                'claim_token' => null,
                'lease_expires_at' => null,
                'sent_at' => $now->toDateTimeString(),
                'last_error' => null,
                'updated_at' => $now->toDateTimeString(),
            ]) === 1;
    }

    public function markFailed(DocumentAlertEmission $emission, string $error): bool
    {
        $token = $this->ownershipToken($emission);

        if ($token === null) {
            return false;
        }

        $now = now();

        return DocumentAlertEmission::query()
            ->whereKey($emission->getKey())
            ->where('status', DocumentAlertEmissionStatus::Processing->value)
            ->where('claim_token', $token)
            ->update([
                'status' => DocumentAlertEmissionStatus::Failed->value,
                'claim_token' => null,
                'lease_expires_at' => null,
                'last_error' => mb_substr($error, 0, 2000),
                'updated_at' => $now->toDateTimeString(),
            ]) === 1;
    }

    private function ownershipToken(DocumentAlertEmission $emission): ?string
    {
        $token = $emission->claim_token;

        return is_string($token) && $token !== '' ? $token : null;
    }
}
