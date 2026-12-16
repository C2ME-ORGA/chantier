<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientActivityTimelineCategory;
use App\Domains\Clients\Data\ClientActivityTimelineEntry;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lecture paginée de la timeline d'un client.
 *
 * Les trois sources sont normalisées dans une union SQL ordonnée avant de
 * sélectionner les clés de la page. Seuls les modèles de cette page sont
 * ensuite hydratés, avec un nombre borné de requêtes et les relations dont
 * l'acteur a effectivement l'autorisation.
 */
final class ClientActivityTimelineReader
{
    private const SOURCE_LOG = 'log';

    private const SOURCE_NOTE = 'note';

    private const SOURCE_INTERACTION = 'interaction';

    public function __construct(
        private readonly ClientActivityTimelineEntryFactory $entryFactory,
    ) {}

    /**
     * @return LengthAwarePaginator<int, ClientActivityTimelineEntry>
     */
    public function read(
        User $actor,
        Client $client,
        int $perPage = 25,
        int $page = 1,
        ?string $category = null,
        ?string $from = null,
        ?string $to = null,
    ): LengthAwarePaginator {
        $this->authorize($actor, $client);

        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $permissions = $this->resolvePermissions($actor);
        $filters = $this->normalizeFilters($category, $from, $to);
        $keyQuery = $this->filteredKeyQuery($client, $permissions, $filters);

        $total = (int) DB::query()
            ->fromSub($keyQuery, 'timeline_keys')
            ->count();

        $lastPage = (int) ceil($total / $perPage);
        $keyRows = $total === 0 || $page > $lastPage
            ? collect()
            : DB::query()
                ->fromSub($keyQuery, 'timeline_keys')
                ->orderByDesc('occurred_at')
                ->orderBy('sort_rank')
                ->orderByDesc('source_id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

        $entries = $this->hydrateEntries($client, $keyRows, $permissions);

        return new LengthAwarePaginator(
            items: $entries,
            total: $total,
            perPage: $perPage,
            currentPage: $page,
            options: [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ],
        );
    }

    private function authorize(User $actor, Client $client): void
    {
        if (! $actor->can('clients.clients.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les clients.');
        }

        if ($client->archived_at !== null && ! $actor->can('clients.archives.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les archives.');
        }
    }

    /**
     * @return array{
     *     contacts: bool,
     *     notes: bool,
     *     interactions: bool,
     *     commercial_conditions: bool,
     *     document_events: bool,
     *     document_versions: bool,
     *     archived_children: bool
     * }
     */
    private function resolvePermissions(User $actor): array
    {
        $includeContacts = $actor->can('clients.contacts.view');
        $includeDocumentEvents = $actor->can('documents.documents.view');

        return [
            'contacts' => $includeContacts,
            'notes' => $includeContacts,
            'interactions' => $actor->can('clients.interactions.view'),
            'commercial_conditions' => $actor->can('clients.conditions_commerciales.view'),
            'document_events' => $includeDocumentEvents,
            'document_versions' => $includeDocumentEvents && $actor->can('documents.versions.view'),
            'archived_children' => $actor->can('clients.archives.view'),
        ];
    }

    /**
     * @param  array{
     *     contacts: bool,
     *     notes: bool,
     *     interactions: bool,
     *     commercial_conditions: bool,
     *     document_events: bool,
     *     document_versions: bool,
     *     archived_children: bool
     * }  $permissions
     */
    private function keyQuery(Client $client, array $permissions): QueryBuilder
    {
        $branches = [$this->logKeysQuery($client, $permissions)];

        if ($permissions['notes']) {
            $branches[] = ClientNote::query()
                ->where('client_id', $client->getKey())
                ->select('id as source_id', 'noted_at as occurred_at')
                ->selectRaw("'note' as source_type")
                ->selectRaw('1 as sort_rank')
                ->selectRaw("'note' as category_key")
                ->toBase();
        }

        if ($permissions['interactions']) {
            $branches[] = ClientInteraction::query()
                ->where('client_id', $client->getKey())
                ->select('id as source_id', 'occurred_at')
                ->selectRaw("'interaction' as source_type")
                ->selectRaw('2 as sort_rank')
                ->selectRaw('category as category_key')
                ->toBase();
        }

        $union = array_shift($branches);

        foreach ($branches as $branch) {
            $union->unionAll($branch);
        }

        return $union;
    }

    /**
     * @return array{category: string, from: ?string, to_exclusive: ?string}
     */
    private function normalizeFilters(?string $category, ?string $from, ?string $to): array
    {
        $category = is_string($category) ? trim($category) : '';

        if ($category !== '' && ! ClientActivityTimelineCategory::isValid($category)) {
            throw new InvalidArgumentException('Catégorie de timeline invalide.');
        }

        $timezone = (string) config('app.timezone', 'UTC');
        $fromDate = $this->parseDate($from, $timezone);
        $toDate = $this->parseDate($to, $timezone);

        if ($fromDate !== null && $toDate !== null && $fromDate->greaterThan($toDate)) {
            throw new InvalidArgumentException('La date de début doit être antérieure ou égale à la date de fin.');
        }

        return [
            'category' => $category,
            'from' => $fromDate?->format('Y-m-d H:i:s'),
            'to_exclusive' => $toDate?->addDay()->format('Y-m-d H:i:s'),
        ];
    }

    private function parseDate(?string $value, string $timezone): ?Carbon
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value, $timezone);
        } catch (\Throwable) {
            $date = null;
        }

        if (! $date instanceof Carbon || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Date de filtre invalide (format attendu : AAAA-MM-JJ).');
        }

        return $date->startOfDay();
    }

    /**
     * @param  array{
     *     contacts: bool,
     *     notes: bool,
     *     interactions: bool,
     *     commercial_conditions: bool,
     *     document_events: bool,
     *     document_versions: bool,
     *     archived_children: bool
     * }  $permissions
     * @param  array{category: string, from: ?string, to_exclusive: ?string}  $filters
     */
    private function filteredKeyQuery(Client $client, array $permissions, array $filters): QueryBuilder
    {
        $keyQuery = $this->keyQuery($client, $permissions);

        if ($filters['category'] === '' && $filters['from'] === null && $filters['to_exclusive'] === null) {
            return $keyQuery;
        }

        $filtered = DB::query()->fromSub($keyQuery, 'timeline_sources');

        if ($filters['category'] === ClientActivityTimelineCategory::INTERACTION) {
            $filtered->whereIn('timeline_sources.category_key', ClientInteraction::CATEGORIES);
        } elseif ($filters['category'] !== '') {
            $filtered->where('timeline_sources.category_key', $filters['category']);
        }

        if ($filters['from'] !== null) {
            $filtered->where('timeline_sources.occurred_at', '>=', $filters['from']);
        }

        if ($filters['to_exclusive'] !== null) {
            $filtered->where('timeline_sources.occurred_at', '<', $filters['to_exclusive']);
        }

        return $filtered;
    }

    /**
     * @param  array{
     *     contacts: bool,
     *     notes: bool,
     *     interactions: bool,
     *     commercial_conditions: bool,
     *     document_events: bool,
     *     document_versions: bool,
     *     archived_children: bool
     * }  $permissions
     */
    private function logKeysQuery(Client $client, array $permissions): QueryBuilder
    {
        $includeArchived = $permissions['archived_children'];

        $query = ClientActivityLog::query()
            ->where(function (EloquentBuilder $query) use ($client, $permissions, $includeArchived): void {
                $query->where(function (EloquentBuilder $query) use ($client): void {
                    $query->where('client_activity_logs.subject_type', $client->getMorphClass())
                        ->where('client_activity_logs.subject_id', $client->getKey());
                })->orWhere(function (EloquentBuilder $query) use ($client, $includeArchived): void {
                    $query->where('client_activity_logs.subject_type', (new ClientEstablishment)->getMorphClass())
                        ->whereIn(
                            'client_activity_logs.subject_id',
                            $this->visibleEstablishmentsQuery($client, $includeArchived)
                                ->select('client_establishments.id'),
                        );
                });

                if ($permissions['contacts']) {
                    $query->orWhere(function (EloquentBuilder $query) use ($client, $includeArchived): void {
                        $query->where('client_activity_logs.subject_type', (new ClientContact)->getMorphClass())
                            ->whereIn(
                                'client_activity_logs.subject_id',
                                $this->visibleContactsQuery($client, $includeArchived)
                                    ->select('client_contacts.id'),
                            );
                    });
                }

                $query->orWhere(function (EloquentBuilder $query) use ($client, $includeArchived): void {
                    $query->where('client_activity_logs.subject_type', (new ClientAddress)->getMorphClass())
                        ->whereIn(
                            'client_activity_logs.subject_id',
                            $this->visibleAddressesQuery($client, $includeArchived)
                                ->select('client_addresses.id'),
                        );
                });
            });

        if (! $permissions['commercial_conditions']) {
            $query->whereNotIn(
                'client_activity_logs.action',
                $this->entryFactory->commercialConditionActions(),
            );
        }

        if (! $permissions['document_events']) {
            $query->whereNotIn(
                'client_activity_logs.action',
                $this->entryFactory->documentActions(),
            );
        } elseif (! $permissions['document_versions']) {
            $query->whereNotIn(
                'client_activity_logs.action',
                $this->entryFactory->documentVersionActions(),
            );
        }

        return $query
            ->select('id as source_id', 'occurred_at')
            ->selectRaw("'log' as source_type")
            ->selectRaw('0 as sort_rank')
            ->selectRaw(
                $this->logCategoryCaseSql(),
                $this->logCategoryCaseBindings($client),
            )
            ->toBase();
    }

    /**
     * @return literal-string
     */
    private function logCategoryCaseSql(): string
    {
        return 'case'
            .' when substr(client_activity_logs.action, 1, ?) = ? then ?'
            .' when substr(client_activity_logs.action, 1, ?) = ? then ?'
            .' when substr(client_activity_logs.action, 1, ?) = ? or client_activity_logs.subject_type = ? then ?'
            .' when substr(client_activity_logs.action, 1, ?) = ? or client_activity_logs.subject_type = ? then ?'
            .' when substr(client_activity_logs.action, 1, ?) = ? or client_activity_logs.subject_type = ? then ?'
            .' when substr(client_activity_logs.action, 1, ?) = ? or client_activity_logs.subject_type = ? then ?'
            .' else ?'
            .' end as category_key';
    }

    /**
     * @return list<string|int>
     */
    private function logCategoryCaseBindings(Client $client): array
    {
        $documentPrefix = ClientActivityTimelineCategory::ACTION_PREFIX_DOCUMENT;
        $commercialPrefix = ClientActivityTimelineCategory::ACTION_PREFIX_COMMERCIAL_CONDITIONS;
        $establishmentPrefix = ClientActivityTimelineCategory::ACTION_PREFIX_ESTABLISHMENT;
        $contactPrefix = ClientActivityTimelineCategory::ACTION_PREFIX_CONTACT;
        $addressPrefix = ClientActivityTimelineCategory::ACTION_PREFIX_ADDRESS;
        $clientPrefix = ClientActivityTimelineCategory::ACTION_PREFIX_CLIENT;

        return [
            strlen($documentPrefix),
            $documentPrefix,
            ClientActivityTimelineCategory::DOCUMENT,
            strlen($commercialPrefix),
            $commercialPrefix,
            ClientActivityTimelineCategory::COMMERCIAL_CONDITIONS,
            strlen($establishmentPrefix),
            $establishmentPrefix,
            (new ClientEstablishment)->getMorphClass(),
            ClientActivityTimelineCategory::ESTABLISHMENT,
            strlen($contactPrefix),
            $contactPrefix,
            (new ClientContact)->getMorphClass(),
            ClientActivityTimelineCategory::CONTACT,
            strlen($addressPrefix),
            $addressPrefix,
            (new ClientAddress)->getMorphClass(),
            ClientActivityTimelineCategory::ADDRESS,
            strlen($clientPrefix),
            $clientPrefix,
            $client->getMorphClass(),
            ClientActivityTimelineCategory::CLIENT,
            ClientActivityTimelineCategory::OTHER,
        ];
    }

    /**
     * @return EloquentBuilder<ClientEstablishment>
     */
    private function visibleEstablishmentsQuery(Client $client, bool $includeArchived): EloquentBuilder
    {
        $query = $includeArchived
            ? ClientEstablishment::withArchived()
            : ClientEstablishment::query();

        return $query->where('client_establishments.client_id', $client->getKey());
    }

    /**
     * @return EloquentBuilder<ClientContact>
     */
    private function visibleContactsQuery(Client $client, bool $includeArchived): EloquentBuilder
    {
        $query = $includeArchived
            ? ClientContact::withArchived()
            : ClientContact::query();

        return $query->where(function (EloquentBuilder $query) use ($client, $includeArchived): void {
            $query->where('client_contacts.client_id', $client->getKey())
                ->orWhereIn(
                    'client_contacts.client_establishment_id',
                    $this->visibleEstablishmentsQuery($client, $includeArchived)
                        ->select('client_establishments.id'),
                );
        });
    }

    /**
     * @return EloquentBuilder<ClientAddress>
     */
    private function visibleAddressesQuery(Client $client, bool $includeArchived): EloquentBuilder
    {
        $query = $includeArchived
            ? ClientAddress::withArchived()
            : ClientAddress::query();

        return $query->where(function (EloquentBuilder $query) use ($client, $includeArchived): void {
            $query->where('client_addresses.client_id', $client->getKey())
                ->orWhereIn(
                    'client_addresses.client_establishment_id',
                    $this->visibleEstablishmentsQuery($client, $includeArchived)
                        ->select('client_establishments.id'),
                );
        });
    }

    /**
     * @param  Collection<int, object{source_type: string, source_id: int|string, occurred_at: string, sort_rank: int}>  $keyRows
     * @param  array{
     *     contacts: bool,
     *     notes: bool,
     *     interactions: bool,
     *     commercial_conditions: bool,
     *     document_events: bool,
     *     document_versions: bool,
     *     archived_children: bool
     * }  $permissions
     * @return list<ClientActivityTimelineEntry>
     */
    private function hydrateEntries(Client $client, Collection $keyRows, array $permissions): array
    {
        if ($keyRows->isEmpty()) {
            return [];
        }

        $logIds = [];
        $noteIds = [];
        $interactionIds = [];

        foreach ($keyRows as $keyRow) {
            $sourceId = (int) $keyRow->source_id;

            if ($keyRow->source_type === self::SOURCE_LOG) {
                $logIds[] = $sourceId;
            } elseif ($keyRow->source_type === self::SOURCE_NOTE) {
                $noteIds[] = $sourceId;
            } elseif ($keyRow->source_type === self::SOURCE_INTERACTION) {
                $interactionIds[] = $sourceId;
            }
        }

        $logs = $this->loadLogs($logIds);
        $notes = $this->loadNotes($noteIds);
        $interactions = $this->loadInteractions($interactionIds, $permissions);
        [$establishments, $contacts, $addresses] = $this->loadLogSubjects($client, $logs, $permissions);

        $entries = [];

        foreach ($keyRows as $keyRow) {
            $sourceId = (int) $keyRow->source_id;

            if ($keyRow->source_type === self::SOURCE_LOG) {
                $log = $logs->get($sourceId);

                if ($log instanceof ClientActivityLog) {
                    $entries[] = $this->entryFactory->forLog(
                        $client,
                        $log,
                        $establishments,
                        $contacts,
                        $addresses,
                    );
                }
            } elseif ($keyRow->source_type === self::SOURCE_NOTE) {
                $note = $notes->get($sourceId);

                if ($note instanceof ClientNote) {
                    $entries[] = $this->entryFactory->forNote($client, $note);
                }
            } elseif ($keyRow->source_type === self::SOURCE_INTERACTION) {
                $interaction = $interactions->get($sourceId);

                if ($interaction instanceof ClientInteraction) {
                    $entries[] = $this->entryFactory->forInteraction($client, $interaction);
                }
            }
        }

        return $entries;
    }

    /**
     * @param  list<int>  $ids
     * @return EloquentCollection<int, ClientActivityLog>
     */
    private function loadLogs(array $ids): EloquentCollection
    {
        if ($ids === []) {
            return new EloquentCollection;
        }

        return ClientActivityLog::query()
            ->with('actor')
            ->whereKey($ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  list<int>  $ids
     * @return EloquentCollection<int, ClientNote>
     */
    private function loadNotes(array $ids): EloquentCollection
    {
        if ($ids === []) {
            return new EloquentCollection;
        }

        return ClientNote::query()
            ->with('user')
            ->whereKey($ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  list<int>  $ids
     * @param  array{
     *     contacts: bool,
     *     notes: bool,
     *     interactions: bool,
     *     commercial_conditions: bool,
     *     document_events: bool,
     *     document_versions: bool,
     *     archived_children: bool
     * }  $permissions
     * @return EloquentCollection<int, ClientInteraction>
     */
    private function loadInteractions(array $ids, array $permissions): EloquentCollection
    {
        if ($ids === []) {
            return new EloquentCollection;
        }

        $query = ClientInteraction::query()
            ->with('actor')
            ->whereKey($ids);

        if ($permissions['contacts']) {
            $includeArchived = $permissions['archived_children'];

            $query->with([
                'contact' => static function ($query) use ($includeArchived): void {
                    if ($includeArchived) {
                        $query->withArchived();
                    }
                },
            ]);
        }

        return $query->get()->keyBy('id');
    }

    /**
     * @param  EloquentCollection<int, ClientActivityLog>  $logs
     * @param  array{
     *     contacts: bool,
     *     notes: bool,
     *     interactions: bool,
     *     commercial_conditions: bool,
     *     document_events: bool,
     *     document_versions: bool,
     *     archived_children: bool
     * }  $permissions
     * @return array{
     *     0: EloquentCollection<int, ClientEstablishment>,
     *     1: EloquentCollection<int, ClientContact>,
     *     2: EloquentCollection<int, ClientAddress>
     * }
     */
    private function loadLogSubjects(Client $client, EloquentCollection $logs, array $permissions): array
    {
        $establishmentIds = [];
        $contactIds = [];
        $addressIds = [];
        $establishmentMorph = (new ClientEstablishment)->getMorphClass();
        $contactMorph = (new ClientContact)->getMorphClass();
        $addressMorph = (new ClientAddress)->getMorphClass();

        foreach ($logs as $log) {
            $subjectId = (int) $log->subject_id;

            if ($log->subject_type === $establishmentMorph) {
                $establishmentIds[] = $subjectId;
            } elseif ($permissions['contacts'] && $log->subject_type === $contactMorph) {
                $contactIds[] = $subjectId;
            } elseif ($log->subject_type === $addressMorph) {
                $addressIds[] = $subjectId;
            }
        }

        $includeArchived = $permissions['archived_children'];

        $establishments = $establishmentIds === []
            ? new EloquentCollection
            : $this->visibleEstablishmentsQuery($client, $includeArchived)
                ->whereIn('client_establishments.id', array_values(array_unique($establishmentIds)))
                ->get()
                ->keyBy('id');

        $contacts = $contactIds === []
            ? new EloquentCollection
            : $this->visibleContactsQuery($client, $includeArchived)
                ->whereIn('client_contacts.id', array_values(array_unique($contactIds)))
                ->get()
                ->keyBy('id');

        $addresses = $addressIds === []
            ? new EloquentCollection
            : $this->visibleAddressesQuery($client, $includeArchived)
                ->whereIn('client_addresses.id', array_values(array_unique($addressIds)))
                ->get()
                ->keyBy('id');

        return [$establishments, $contacts, $addresses];
    }
}
