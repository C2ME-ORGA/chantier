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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Read-only activity timelines for a client aggregate.
 *
 * Notes, commercial interactions and document events are merged into the
 * entries built by forClientWithChildren() when the caller explicitly opts in.
 * Document version events additionally require the caller to opt in because
 * they are governed by a dedicated version permission. The caller remains
 * responsible for enforcing client, contact, note, interaction, document,
 * version, archive and commercial condition permissions before exposing any
 * timeline.
 */
final class ClientActivityTimeline
{
    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, ClientActivityLog>
     */
    public function forClient(
        Client $client,
        bool $includeCommercialConditions = false,
        bool $includeDocumentEvents = false,
        bool $includeDocumentVersionEvents = false,
    ): \Illuminate\Database\Eloquent\Collection {
        $query = ClientActivityLog::query()
            ->with('actor')
            ->where('subject_type', $client->getMorphClass())
            ->where('subject_id', $client->getKey());

        if (! $includeCommercialConditions) {
            $query->whereNotIn('action', $this->commercialConditionActions());
        }

        if (! $includeDocumentEvents) {
            $query->whereNotIn('action', $this->documentActions());
        } elseif (! $includeDocumentVersionEvents) {
            $query->whereNotIn('action', $this->documentVersionActions());
        }

        return $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return Collection<int, ClientActivityTimelineEntry>
     */
    public function forClientWithChildren(
        Client $client,
        bool $includeContacts = true,
        bool $includeArchivedChildren = false,
        bool $includeCommercialConditions = false,
        bool $includeNotes = false,
        bool $includeInteractions = false,
        bool $includeDocumentEvents = false,
        bool $includeDocumentVersionEvents = false,
    ): Collection {
        $establishments = ($includeArchivedChildren
            ? ClientEstablishment::withArchived()
            : ClientEstablishment::query())
            ->where('client_id', $client->getKey())
            ->get()
            ->keyBy('id');
        $establishmentIds = $establishments->keys()->all();

        $contacts = collect();

        if ($includeContacts) {
            $contacts = ($includeArchivedChildren
                ? ClientContact::withArchived()
                : ClientContact::query())
                ->where(function (Builder $query) use ($client, $establishmentIds): void {
                    $query->where('client_id', $client->getKey());

                    if ($establishmentIds !== []) {
                        $query->orWhereIn('client_establishment_id', $establishmentIds);
                    }
                })
                ->get()
                ->keyBy('id');
        }

        $addresses = ($includeArchivedChildren
            ? ClientAddress::withArchived()
            : ClientAddress::query())
            ->where(function (Builder $query) use ($client, $establishmentIds): void {
                $query->where('client_id', $client->getKey());

                if ($establishmentIds !== []) {
                    $query->orWhereIn('client_establishment_id', $establishmentIds);
                }
            })
            ->get()
            ->keyBy('id');

        $logs = collect()
            ->merge($this->logsFor($client->getMorphClass(), [$client->getKey()]))
            ->merge($this->logsFor((new ClientEstablishment)->getMorphClass(), $establishmentIds));

        if ($includeContacts) {
            $logs = $logs->merge($this->logsFor((new ClientContact)->getMorphClass(), $contacts->keys()->all()));
        }

        $logs = $logs->merge($this->logsFor((new ClientAddress)->getMorphClass(), $addresses->keys()->all()));

        if (! $includeCommercialConditions) {
            $logs = $logs->reject(
                fn (ClientActivityLog $log): bool => in_array($log->action, $this->commercialConditionActions(), true),
            );
        }

        if (! $includeDocumentEvents) {
            $logs = $logs->reject(
                fn (ClientActivityLog $log): bool => $this->isDocumentAction($log->action),
            );
        } elseif (! $includeDocumentVersionEvents) {
            $logs = $logs->reject(
                fn (ClientActivityLog $log): bool => $this->isDocumentVersionAction($log->action),
            );
        }

        $entries = $logs
            ->map(function (ClientActivityLog $log) use ($client, $establishments, $contacts, $addresses): ClientActivityTimelineEntry {
                $subjectId = (int) $log->subject_id;
                $isDocument = $this->isDocumentAction($log->action);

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
            });

        if ($includeNotes) {
            $entries = $entries->merge(
                ClientNote::query()
                    ->with('user')
                    ->where('client_id', $client->getKey())
                    ->get()
                    ->map(static fn (ClientNote $note): ClientActivityTimelineEntry => new ClientActivityTimelineEntry(
                        log: null,
                        category: 'Note',
                        subjectLabel: $client->reference,
                        note: $note,
                    )),
            );
        }

        if ($includeInteractions) {
            $interactionQuery = ClientInteraction::query()
                ->with('actor')
                ->where('client_id', $client->getKey());

            if ($includeContacts) {
                $interactionQuery->with([
                    'contact' => static function ($query) use ($includeArchivedChildren): void {
                        if ($includeArchivedChildren) {
                            $query->withArchived();
                        }
                    },
                ]);
            }

            $entries = $entries->merge(
                $interactionQuery
                    ->get()
                    ->map(static fn (ClientInteraction $interaction): ClientActivityTimelineEntry => new ClientActivityTimelineEntry(
                        log: null,
                        category: 'Interaction',
                        subjectLabel: $client->reference,
                        interaction: $interaction,
                    )),
            );
        }

        return $entries
            ->sort(function (ClientActivityTimelineEntry $left, ClientActivityTimelineEntry $right): int {
                $leftTime = $left->occurredAt()->getTimestamp();
                $rightTime = $right->occurredAt()->getTimestamp();

                if ($leftTime !== $rightTime) {
                    return $rightTime <=> $leftTime;
                }

                $rank = $left->sortRank() <=> $right->sortRank();

                if ($rank !== 0) {
                    return $rank;
                }

                return $right->identifier() <=> $left->identifier();
            })
            ->values();
    }

    /**
     * @return list<string>
     */
    private function commercialConditionActions(): array
    {
        return [
            ClientCommercialConditionActivityRecorder::ACTION_CREATED,
            ClientCommercialConditionActivityRecorder::ACTION_UPDATED,
        ];
    }

    /**
     * @return list<string>
     */
    private function documentActions(): array
    {
        return [
            ClientActivityRecorder::ACTION_DOCUMENT_CREATED,
            ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED,
        ];
    }

    /**
     * @return list<string>
     */
    private function documentVersionActions(): array
    {
        return [ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED];
    }

    private function isDocumentAction(string $action): bool
    {
        return in_array($action, $this->documentActions(), true);
    }

    private function isDocumentVersionAction(string $action): bool
    {
        return in_array($action, $this->documentVersionActions(), true);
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

    /**
     * @param  array<int, int|string>  $subjectIds
     * @return \Illuminate\Database\Eloquent\Collection<int, ClientActivityLog>
     */
    private function logsFor(string $subjectType, array $subjectIds): \Illuminate\Database\Eloquent\Collection
    {
        if ($subjectIds === []) {
            return ClientActivityLog::query()->whereRaw('1 = 0')->get();
        }

        return ClientActivityLog::query()
            ->with('actor')
            ->where('subject_type', $subjectType)
            ->whereIn('subject_id', $subjectIds)
            ->get();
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
