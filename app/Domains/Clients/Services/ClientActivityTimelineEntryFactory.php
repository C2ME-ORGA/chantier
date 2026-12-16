<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientActivityTimelineEntry;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Models\ClientNote;
use Illuminate\Support\Collection;

/**
 * Construit les entrées de timeline et porte les règles de classement des
 * actions utilisées par la lecture paginée.
 */
final class ClientActivityTimelineEntryFactory
{
    /**
     * @return list<string>
     */
    public function commercialConditionActions(): array
    {
        return [
            ClientCommercialConditionActivityRecorder::ACTION_CREATED,
            ClientCommercialConditionActivityRecorder::ACTION_UPDATED,
        ];
    }

    /**
     * @return list<string>
     */
    public function documentActions(): array
    {
        return [
            ClientActivityRecorder::ACTION_DOCUMENT_CREATED,
            ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED,
        ];
    }

    /**
     * @return list<string>
     */
    public function documentVersionActions(): array
    {
        return [ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED];
    }

    private function isDocumentAction(string $action): bool
    {
        return in_array($action, $this->documentActions(), true);
    }

    /**
     * @param  Collection<int, ClientEstablishment>  $establishments
     * @param  Collection<int, ClientContact>  $contacts
     * @param  Collection<int, ClientAddress>  $addresses
     */
    public function forLog(
        Client $client,
        ClientActivityLog $log,
        Collection $establishments,
        Collection $contacts,
        Collection $addresses,
    ): ClientActivityTimelineEntry {
        $subjectId = (int) $log->subject_id;
        $isDocument = $this->isDocumentAction((string) $log->action);

        return match ($log->subject_type) {
            $client->getMorphClass() => new ClientActivityTimelineEntry(
                log: $log,
                category: $isDocument ? 'Document' : 'Client',
                subjectLabel: $isDocument
                    ? $this->documentSubjectLabel($log)
                    : $client->reference,
            ),
            (new ClientEstablishment)->getMorphClass() => new ClientActivityTimelineEntry(
                log: $log,
                category: 'Établissement',
                subjectLabel: $establishments->get($subjectId)?->name
                    ?: 'Établissement #'.$subjectId,
            ),
            (new ClientContact)->getMorphClass() => new ClientActivityTimelineEntry(
                log: $log,
                category: 'Contact',
                subjectLabel: $this->contactLabel($contacts->get($subjectId), $subjectId),
            ),
            (new ClientAddress)->getMorphClass() => new ClientActivityTimelineEntry(
                log: $log,
                category: 'Adresse',
                subjectLabel: $this->addressLabel($addresses->get($subjectId), $subjectId),
            ),
            default => new ClientActivityTimelineEntry(
                log: $log,
                category: 'Autre',
                subjectLabel: (string) $log->subject_id,
            ),
        };
    }

    public function forNote(Client $client, ClientNote $note): ClientActivityTimelineEntry
    {
        return new ClientActivityTimelineEntry(
            log: null,
            category: 'Note',
            subjectLabel: $client->reference,
            note: $note,
        );
    }

    public function forInteraction(Client $client, ClientInteraction $interaction): ClientActivityTimelineEntry
    {
        return new ClientActivityTimelineEntry(
            log: null,
            category: 'Interaction',
            subjectLabel: $client->reference,
            interaction: $interaction,
        );
    }

    private function documentSubjectLabel(ClientActivityLog $log): string
    {
        $context = is_array($log->context) ? $log->context : [];
        $title = $context['document_title'] ?? null;

        if (is_string($title) && trim($title) !== '') {
            return trim($title);
        }

        return 'Document';
    }

    private function contactLabel(?ClientContact $contact, int $subjectId): string
    {
        if (! $contact instanceof ClientContact) {
            return 'Contact #'.$subjectId;
        }

        $name = trim(sprintf(
            '%s %s %s',
            (string) ($contact->title ?? ''),
            (string) ($contact->first_name ?? ''),
            (string) ($contact->last_name ?? ''),
        ));

        return $name !== '' ? $name : 'Contact #'.$subjectId;
    }

    private function addressLabel(?ClientAddress $address, int $subjectId): string
    {
        if (! $address instanceof ClientAddress) {
            return 'Adresse #'.$subjectId;
        }

        $label = $address->label ?: $address->line_1;
        $city = $address->city;

        if (filled($label) && filled($city)) {
            return $label.' — '.$city;
        }

        return $label ?: $city ?: 'Adresse #'.$subjectId;
    }
}
