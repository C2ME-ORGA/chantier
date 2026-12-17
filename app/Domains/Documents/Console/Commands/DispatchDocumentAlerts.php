<?php

namespace App\Domains\Documents\Console\Commands;

use App\Domains\Documents\Actions\SendDueDocumentAlerts;
use App\Domains\Documents\Data\DocumentAlertLeasePolicy;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Point d'entrée manuel et planifié du traitement des alertes documentaires.
 *
 * La logique métier réside dans l'Action du domaine. La commande sécurise
 * l'exclusion mutuelle par un verrou de cache renouvelé à chaque point de
 * contrôle du traitement, afin qu'une exécution longue ne perde pas sa
 * protection globale tant qu'elle progresse.
 */
final class DispatchDocumentAlerts extends Command
{
    public const LOCK_NAME = 'documents:alerts:dispatch';

    protected $signature = 'documents:alerts:dispatch';

    protected $description = 'Détecte et envoie les alertes d’échéance documentaire dues';

    public function handle(SendDueDocumentAlerts $sendDueDocumentAlerts): int
    {
        $lock = Cache::lock(self::LOCK_NAME, DocumentAlertLeasePolicy::COMMAND_LOCK_TTL_SECONDS);

        if (! $lock instanceof CacheLock) {
            throw new RuntimeException('Le pilote de verrou de cache ne permet pas le renouvellement du bail.');
        }

        if (! $lock->get()) {
            $this->warn('Le traitement des alertes documentaires est déjà en cours.');

            return self::SUCCESS;
        }

        try {
            $summary = $sendDueDocumentAlerts->handle(
                heartbeat: static fn (): bool => $lock->refresh(),
            );
        } catch (Throwable $exception) {
            Log::error('documents.alerts.dispatch.crashed', [
                'exception' => $exception::class,
            ]);

            $this->error('Le traitement des alertes documentaires a échoué.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        $this->info(sprintf(
            'Alertes documentaires : %d document(s) examiné(s), %d alerte(s) détectée(s), '
            .'%d envoyée(s), %d déjà traitée(s), %d ignorée(s), %d échec(s).',
            $summary->examinedDocuments,
            $summary->detectedAlerts,
            $summary->sentAlerts,
            $summary->alreadyTreatedAlerts,
            $summary->skippedAlerts,
            $summary->failedAlerts,
        ));

        return self::SUCCESS;
    }
}
