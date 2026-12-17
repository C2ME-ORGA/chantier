<?php

namespace App\Domains\Documents\Notifications;

use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertNotificationData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notification d'échéance d'un document.
 *
 * Le message interne et l'e-mail pointent uniquement vers la page protégée de
 * consultation du document. Aucun fichier privé n'est joint ni exposé par un
 * lien public.
 */
final class DocumentExpirationAlertNotification extends Notification
{
    public function __construct(
        private readonly DocumentAlertNotificationData $data,
        private readonly DocumentAlertChannel $channel,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel->notificationChannel()];
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(object $notifiable): array
    {
        return array_merge($this->data->toArray(), [
            'message' => $this->situationLabel(),
            'document_url' => $this->documentUrl(),
            'client_url' => $this->clientUrl(),
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject($this->mailSubject())
            ->greeting($this->greeting($notifiable))
            ->line('Client concerné : '.$this->data->clientName)
            ->line('Document concerné : '.$this->data->documentTitle);

        if ($this->data->categoryName !== null) {
            $message->line('Catégorie documentaire : '.$this->data->categoryName);
        }

        return $message
            ->line('Date d’expiration : '.$this->data->expiresAt->format('d/m/Y'))
            ->line($this->situationLabel())
            ->action('Consulter le document', $this->documentUrl())
            ->line('Vous recevez ce message en tant que destinataire configuré des alertes documentaires de C2ME.');
    }

    public function documentUrl(): string
    {
        return route('filament.admin.pages.documents.{document}.consultation', [
            'document' => $this->data->documentId,
        ]);
    }

    public function clientUrl(): string
    {
        return route('filament.admin.pages.clients.{client}.consultation', [
            'client' => $this->data->clientId,
        ]);
    }

    public function situationLabel(): string
    {
        $days = abs($this->data->daysUntilExpiration);

        return match ($this->data->alertType) {
            DocumentAlertType::BeforeExpiration => sprintf(
                'Le document arrive à échéance dans %d jour%s (J-%d).',
                $days,
                $days > 1 ? 's' : '',
                $this->data->daysBefore ?? $days,
            ),
            DocumentAlertType::OnExpiration => 'Le document expire aujourd’hui.',
            DocumentAlertType::AfterExpiration => sprintf(
                'Le document est expiré depuis %d jour%s.',
                $days,
                $days > 1 ? 's' : '',
            ),
        };
    }

    private function mailSubject(): string
    {
        $prefix = match ($this->data->alertType) {
            DocumentAlertType::BeforeExpiration => sprintf(
                'Échéance documentaire J-%d',
                $this->data->daysBefore ?? abs($this->data->daysUntilExpiration),
            ),
            DocumentAlertType::OnExpiration => 'Document expiré aujourd’hui',
            DocumentAlertType::AfterExpiration => 'Document expiré',
        };

        return sprintf('[C2ME] %s — %s', $prefix, $this->data->documentTitle);
    }

    private function greeting(object $notifiable): string
    {
        $name = $notifiable instanceof User ? trim($notifiable->name) : '';

        return $name !== '' ? 'Bonjour '.$name : 'Bonjour';
    }
}
