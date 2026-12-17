<?php

namespace App\Domains\Documents\Actions;

use App\Domains\Documents\Models\DocumentAlertEmission;
use App\Domains\Documents\Notifications\DocumentExpirationAlertNotification;
use App\Domains\Documents\Services\DocumentAlertEmissionRegistry;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envoie une émission d'alerte déjà réservée par le processus courant.
 *
 * Le bail est renouvelé et vérifié immédiatement avant l'envoi. Si un autre
 * processus a récupéré l'émission entre-temps, aucun envoi n'est effectué.
 * Les transitions finales vérifient également le jeton de réservation.
 */
final class SendDocumentAlertEmission
{
    public function __construct(
        private readonly DocumentAlertEmissionRegistry $registry,
    ) {}

    /**
     * @return bool `true` si l'émission a été envoyée, `false` si le bail était perdu avant l'envoi.
     */
    public function handle(
        User $recipient,
        DocumentAlertEmission $emission,
        DocumentExpirationAlertNotification $notification,
    ): bool {
        $guarded = $this->registry->renewLease($emission);

        if (! $guarded instanceof DocumentAlertEmission) {
            return false;
        }

        try {
            $recipient->notify($notification);
        } catch (Throwable $exception) {
            $marked = $this->registry->markFailed(
                $guarded,
                $exception::class.': '.$exception->getMessage(),
            );

            if (! $marked) {
                Log::warning('documents.alerts.dispatch.lease_lost_on_failure', [
                    'emission_id' => (int) $guarded->getKey(),
                    'exception' => $exception::class,
                ]);
            }

            throw $exception;
        }

        if (! $this->registry->markSent($guarded)) {
            Log::warning('documents.alerts.dispatch.lease_lost_after_send', [
                'emission_id' => (int) $guarded->getKey(),
            ]);
        }

        return true;
    }
}
