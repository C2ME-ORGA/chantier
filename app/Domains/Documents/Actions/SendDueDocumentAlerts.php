<?php

namespace App\Domains\Documents\Actions;

use App\Domains\Clients\Contracts\ClientDisplayNames;
use App\Domains\Documents\Data\DocumentAlertCandidate;
use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertEmissionStatus;
use App\Domains\Documents\Data\DocumentAlertNotificationData;
use App\Domains\Documents\Data\DocumentAlertRunSummary;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Models\DocumentAlertEmission;
use App\Domains\Documents\Notifications\DocumentExpirationAlertNotification;
use App\Domains\Documents\Services\DocumentAlertDetector;
use App\Domains\Documents\Services\DocumentAlertEmissionRegistry;
use App\Domains\Documents\Services\DocumentAlertRecipientDirectory;
use App\Domains\Documents\Services\DocumentAlertSettingsReader;
use App\Domains\Documents\Services\DocumentExpirationService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Détecte et envoie les alertes d'échéance documentaire dues à une date.
 *
 * Le registre et son index unique garantissent qu'une même alerte
 * (version + échéance + type + seuil + destinataire + canal) n'est réservée
 * qu'une fois. Le canal externe d'e-mail ne permet toutefois pas une garantie
 * exactement-une-fois : un échec survenu après acceptation du message par le
 * transporteur avant l'enregistrement du succès peut être repris et produire
 * un doublon exceptionnel. Cette limite est assumée et documentée.
 */
final class SendDueDocumentAlerts
{
    private const CLIENT_BUFFER_SIZE = 100;

    public function __construct(
        private readonly DocumentExpirationService $expiration,
        private readonly DocumentAlertSettingsReader $settingsReader,
        private readonly DocumentAlertRecipientDirectory $recipientDirectory,
        private readonly DocumentAlertDetector $detector,
        private readonly DocumentAlertEmissionRegistry $registry,
        private readonly SendDocumentAlertEmission $sender,
        private readonly ClientDisplayNames $clientNames,
    ) {}

    /**
     * @param  (Closure(): bool)|null  $heartbeat  Renouvelle le verrou global et retourne faux s'il est perdu.
     */
    public function handle(
        ?DateTimeInterface $date = null,
        ?Closure $heartbeat = null,
    ): DocumentAlertRunSummary {
        $this->heartbeat($heartbeat);
        $today = $this->expiration->today($date);
        $settings = $this->settingsReader->forDate($today);

        if (! $settings->isEnabled) {
            return $this->summarize(new DocumentAlertRunSummary);
        }

        $channels = $this->enabledChannels($settings);
        $configuredRecipientIds = array_values(array_unique(array_filter(
            $settings->recipientIds,
            static fn (int $id): bool => $id > 0,
        )));

        if ($channels === [] || $configuredRecipientIds === []) {
            return $this->summarize(new DocumentAlertRunSummary);
        }

        $deliverableUsers = $this->recipientDirectory->deliverableUsers($configuredRecipientIds);
        $skippedRecipients = max(0, count($configuredRecipientIds) - count($deliverableUsers));
        $examinedDocuments = 0;
        $detectedAlerts = 0;
        $sentAlerts = 0;
        $alreadyTreatedAlerts = 0;
        $skippedAlerts = 0;
        $failedAlerts = 0;
        $buffer = [];

        foreach ($this->detector->detect($today, $settings) as $candidate) {
            $examinedDocuments++;
            $buffer[] = $candidate;

            if (count($buffer) >= self::CLIENT_BUFFER_SIZE) {
                $chunk = $this->processCandidates(
                    $buffer,
                    $today,
                    $channels,
                    $deliverableUsers,
                    $skippedRecipients,
                    $heartbeat,
                );
                $detectedAlerts += $chunk['detected'];
                $sentAlerts += $chunk['sent'];
                $alreadyTreatedAlerts += $chunk['already_treated'];
                $skippedAlerts += $chunk['skipped'];
                $failedAlerts += $chunk['failed'];
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $chunk = $this->processCandidates(
                $buffer,
                $today,
                $channels,
                $deliverableUsers,
                $skippedRecipients,
                $heartbeat,
            );
            $detectedAlerts += $chunk['detected'];
            $sentAlerts += $chunk['sent'];
            $alreadyTreatedAlerts += $chunk['already_treated'];
            $skippedAlerts += $chunk['skipped'];
            $failedAlerts += $chunk['failed'];
        }

        return $this->summarize(new DocumentAlertRunSummary(
            examinedDocuments: $examinedDocuments,
            detectedAlerts: $detectedAlerts,
            sentAlerts: $sentAlerts,
            alreadyTreatedAlerts: $alreadyTreatedAlerts,
            skippedAlerts: $skippedAlerts,
            failedAlerts: $failedAlerts,
        ));
    }

    /**
     * @return list<DocumentAlertChannel>
     */
    private function enabledChannels(DocumentAlertSettingsData $settings): array
    {
        $channels = [];

        if ($settings->inAppNotificationsEnabled) {
            $channels[] = DocumentAlertChannel::InApp;
        }

        if ($settings->emailNotificationsEnabled) {
            $channels[] = DocumentAlertChannel::Email;
        }

        return $channels;
    }

    /**
     * @param  list<DocumentAlertCandidate>  $candidates
     * @param  list<DocumentAlertChannel>  $channels
     * @param  array<int, User>  $deliverableUsers
     * @param  (Closure(): bool)|null  $heartbeat
     * @return array{detected: int, sent: int, already_treated: int, skipped: int, failed: int}
     */
    private function processCandidates(
        array $candidates,
        CarbonImmutable $today,
        array $channels,
        array $deliverableUsers,
        int $skippedRecipients,
        ?Closure $heartbeat,
    ): array {
        $this->heartbeat($heartbeat);
        $clientIds = array_values(array_unique(array_map(
            static fn (DocumentAlertCandidate $candidate): int => $candidate->clientId,
            $candidates,
        )));
        $clientNames = $this->clientNames->read($clientIds);
        $stats = [
            'detected' => 0,
            'sent' => 0,
            'already_treated' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        foreach ($candidates as $candidate) {
            $clientName = $clientNames[$candidate->clientId] ?? 'Client indisponible';
            $daysUntilExpiration = $candidate->daysUntilExpiration($today);

            foreach ($channels as $channel) {
                $stats['skipped'] += $skippedRecipients;

                foreach ($deliverableUsers as $userId => $user) {
                    $registration = $this->registry->register($candidate, $userId, $channel);
                    $emission = $registration['emission'];

                    if ($registration['created']) {
                        $stats['detected']++;
                    }

                    if ($emission->status === DocumentAlertEmissionStatus::Sent) {
                        $stats['already_treated']++;

                        continue;
                    }

                    $claimed = $this->registry->claim($emission);

                    if (! $claimed instanceof DocumentAlertEmission) {
                        $stats['already_treated']++;

                        continue;
                    }

                    $this->heartbeat($heartbeat);

                    try {
                        $sent = $this->sender->handle(
                            $user,
                            $claimed,
                            new DocumentExpirationAlertNotification(
                                new DocumentAlertNotificationData(
                                    documentId: $candidate->documentId,
                                    documentVersionId: $candidate->documentVersionId,
                                    clientId: $candidate->clientId,
                                    clientName: $clientName,
                                    documentTitle: $candidate->documentTitle,
                                    categoryName: $candidate->categoryName,
                                    expiresAt: $candidate->expiresAt,
                                    alertType: $candidate->alertType,
                                    daysBefore: $candidate->daysBefore,
                                    daysUntilExpiration: $daysUntilExpiration,
                                ),
                                $channel,
                            ),
                        );
                    } catch (Throwable $exception) {
                        $stats['failed']++;

                        Log::warning('documents.alerts.dispatch.failed', [
                            'emission_id' => (int) $claimed->getKey(),
                            'document_id' => $candidate->documentId,
                            'document_version_id' => $candidate->documentVersionId,
                            'channel' => $channel->value,
                            'exception' => $exception::class,
                        ]);

                        continue;
                    }

                    $this->heartbeat($heartbeat);

                    if ($sent) {
                        $stats['sent']++;
                    } else {
                        $stats['already_treated']++;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * @param  (Closure(): bool)|null  $heartbeat
     */
    private function heartbeat(?Closure $heartbeat): void
    {
        if ($heartbeat === null) {
            return;
        }

        if ($heartbeat() !== true) {
            throw new RuntimeException('Verrou global du traitement des alertes documentaires perdu.');
        }
    }

    private function summarize(DocumentAlertRunSummary $summary): DocumentAlertRunSummary
    {
        Log::info('documents.alerts.dispatch.completed', [
            'examined_documents' => $summary->examinedDocuments,
            'detected_alerts' => $summary->detectedAlerts,
            'sent_alerts' => $summary->sentAlerts,
            'already_treated_alerts' => $summary->alreadyTreatedAlerts,
            'skipped_alerts' => $summary->skippedAlerts,
            'failed_alerts' => $summary->failedAlerts,
        ]);

        return $summary;
    }
}
