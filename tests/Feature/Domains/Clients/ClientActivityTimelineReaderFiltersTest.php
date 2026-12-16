<?php

use App\Domains\Clients\Data\ClientActivityTimelineCategory;
use App\Domains\Clients\Data\ClientActivityTimelineEntry;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Domains\Clients\Services\ClientActivityTimelineReader;
use App\Domains\Clients\Services\ClientCommercialConditionActivityRecorder;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function timelineFilterUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

function timelineFilterActor(): User
{
    return timelineFilterUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.interactions.view',
        'clients.conditions_commerciales.view',
        'clients.archives.view',
        'documents.documents.view',
        'documents.versions.view',
    );
}

function timelineFilterLog(
    Client $client,
    User $actor,
    string $occurredAt,
    string $action = ClientActivityRecorder::ACTION_CLIENT_UPDATED,
    ?object $subject = null,
): ClientActivityLog {
    $subject ??= $client;

    return ClientActivityLog::create([
        'subject_type' => $subject->getMorphClass(),
        'subject_id' => $subject->getKey(),
        'action' => $action,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => $occurredAt,
        'context' => [],
    ]);
}

/**
 * @return list<string>
 */
function timelineFilterEntryKeys(LengthAwarePaginator $paginator): array
{
    return collect($paginator->items())
        ->map(static function (ClientActivityTimelineEntry $entry): string {
            if ($entry->log !== null) {
                return 'log-'.$entry->log->getKey();
            }

            if ($entry->note !== null) {
                return 'note-'.$entry->note->getKey();
            }

            return 'interaction-'.$entry->interaction?->getKey();
        })
        ->all();
}

/**
 * @return array{
 *     actor: User,
 *     client: Client,
 *     ids: array<string, string>,
 *     categories: array<string, list<string>>
 * }
 */
function timelineFilterScenario(): array
{
    $actor = timelineFilterActor();
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->for($client)->create();

    $clientCreated = timelineFilterLog($client, $actor, '2026-03-01 00:00:00', ClientActivityRecorder::ACTION_CLIENT_CREATED);
    $establishmentUpdated = timelineFilterLog($client, $actor, '2026-03-02 09:00:00', ClientActivityRecorder::ACTION_ESTABLISHMENT_UPDATED, $establishment);
    $contactUpdated = timelineFilterLog($client, $actor, '2026-03-03 09:00:00', ClientActivityRecorder::ACTION_CONTACT_UPDATED, $contact);
    $addressUpdated = timelineFilterLog($client, $actor, '2026-03-04 09:00:00', ClientActivityRecorder::ACTION_ADDRESS_UPDATED, $address);
    $commercialCondition = timelineFilterLog($client, $actor, '2026-03-05 09:00:00', ClientCommercialConditionActivityRecorder::ACTION_CREATED);
    $document = timelineFilterLog($client, $actor, '2026-03-06 09:00:00', ClientActivityRecorder::ACTION_DOCUMENT_CREATED);
    $note = ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'content' => 'Note filtrée.',
        'noted_at' => '2026-03-07 09:00:00',
    ]);
    $interactionKeys = [];

    foreach ([
        ClientInteraction::CATEGORY_CALL => '2026-03-08 09:00:00',
        ClientInteraction::CATEGORY_EMAIL => '2026-03-09 09:00:00',
        ClientInteraction::CATEGORY_MEETING => '2026-03-10 09:00:00',
        ClientInteraction::CATEGORY_EXCHANGE => '2026-03-11 09:00:00',
    ] as $category => $occurredAt) {
        $interaction = ClientInteraction::factory()->for($client)->create([
            'category' => $category,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => $occurredAt,
        ]);
        $interactionKeys[] = 'interaction-'.$interaction->getKey();
    }

    $endBoundary = timelineFilterLog($client, $actor, '2026-03-12 23:59:59');
    $afterEnd = timelineFilterLog($client, $actor, '2026-03-13 00:00:00');

    $clientKeys = ['log-'.$clientCreated->getKey(), 'log-'.$endBoundary->getKey(), 'log-'.$afterEnd->getKey()];

    return [
        'actor' => $actor,
        'client' => $client,
        'ids' => [
            'client_created' => 'log-'.$clientCreated->getKey(),
            'establishment_updated' => 'log-'.$establishmentUpdated->getKey(),
            'contact_updated' => 'log-'.$contactUpdated->getKey(),
            'address_updated' => 'log-'.$addressUpdated->getKey(),
            'commercial_condition' => 'log-'.$commercialCondition->getKey(),
            'document' => 'log-'.$document->getKey(),
            'note' => 'note-'.$note->getKey(),
            'call' => $interactionKeys[0],
            'email' => $interactionKeys[1],
            'meeting' => $interactionKeys[2],
            'exchange' => $interactionKeys[3],
            'end_boundary' => 'log-'.$endBoundary->getKey(),
            'after_end' => 'log-'.$afterEnd->getKey(),
        ],
        'categories' => [
            ClientActivityTimelineCategory::CLIENT => $clientKeys,
            ClientActivityTimelineCategory::ESTABLISHMENT => ['log-'.$establishmentUpdated->getKey()],
            ClientActivityTimelineCategory::CONTACT => ['log-'.$contactUpdated->getKey()],
            ClientActivityTimelineCategory::ADDRESS => ['log-'.$addressUpdated->getKey()],
            ClientActivityTimelineCategory::COMMERCIAL_CONDITIONS => ['log-'.$commercialCondition->getKey()],
            ClientActivityTimelineCategory::DOCUMENT => ['log-'.$document->getKey()],
            ClientActivityTimelineCategory::NOTE => ['note-'.$note->getKey()],
            ClientActivityTimelineCategory::INTERACTION => $interactionKeys,
            ClientInteraction::CATEGORY_CALL => [$interactionKeys[0]],
            ClientInteraction::CATEGORY_EMAIL => [$interactionKeys[1]],
            ClientInteraction::CATEGORY_MEETING => [$interactionKeys[2]],
            ClientInteraction::CATEGORY_EXCHANGE => [$interactionKeys[3]],
            ClientActivityTimelineCategory::OTHER => [],
        ],
    ];
}

it('filtre chaque catégorie disponible sans altérer les permissions', function (string $category): void {
    $scenario = timelineFilterScenario();
    $expected = $scenario['categories'][$category];

    $paginator = app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        perPage: 100,
        category: $category,
    );

    expect($paginator->total())->toBe(count($expected))
        ->and(timelineFilterEntryKeys($paginator))->toEqualCanonicalizing($expected);
})->with([
    'client',
    'establishment',
    'contact',
    'address',
    'commercial_conditions',
    'document',
    'note',
    'interaction',
    'call',
    'email',
    'meeting',
    'exchange',
    'other',
]);

it('retourne toutes les catégories en l’absence de filtre', function (): void {
    $scenario = timelineFilterScenario();

    $paginator = app(ClientActivityTimelineReader::class)
        ->read($scenario['actor'], $scenario['client'], perPage: 100);

    expect($paginator->total())->toBe(13)
        ->and(timelineFilterEntryKeys($paginator))->toEqualCanonicalizing(array_values($scenario['ids']));
});

it('refuse une catégorie inconnue', function (): void {
    $scenario = timelineFilterScenario();

    expect(fn () => app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        category: 'categorie-inconnue',
    ))->toThrow(InvalidArgumentException::class, 'Catégorie de timeline invalide.');
});

it('filtre par date de début seule avec borne inclusive', function (): void {
    $scenario = timelineFilterScenario();

    $paginator = app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        perPage: 100,
        from: '2026-03-12',
    );

    expect($paginator->total())->toBe(2)
        ->and(timelineFilterEntryKeys($paginator))->toEqualCanonicalizing([
            $scenario['ids']['end_boundary'],
            $scenario['ids']['after_end'],
        ]);
});

it('filtre par date de fin seule en incluant toute la journée', function (): void {
    $scenario = timelineFilterScenario();

    $firstDay = app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        perPage: 100,
        to: '2026-03-01',
    );
    $fullDay = app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        perPage: 100,
        to: '2026-03-12',
    );

    expect($firstDay->total())->toBe(1)
        ->and(timelineFilterEntryKeys($firstDay))->toBe([$scenario['ids']['client_created']])
        ->and($fullDay->total())->toBe(12)
        ->and(timelineFilterEntryKeys($fullDay))->toContain($scenario['ids']['end_boundary'])
        ->and(timelineFilterEntryKeys($fullDay))->not->toContain($scenario['ids']['after_end']);
});

it('inclut les bornes de la période et exclut le lendemain de la date de fin', function (): void {
    $scenario = timelineFilterScenario();

    $paginator = app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        perPage: 100,
        from: '2026-03-12',
        to: '2026-03-12',
    );

    expect($paginator->total())->toBe(1)
        ->and(timelineFilterEntryKeys($paginator))->toBe([$scenario['ids']['end_boundary']]);
});

it('combine catégorie et période dans la même requête filtrée', function (): void {
    $scenario = timelineFilterScenario();

    $paginator = app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        perPage: 100,
        category: ClientActivityTimelineCategory::NOTE,
        from: '2026-03-01',
        to: '2026-03-07',
    );

    expect($paginator->total())->toBe(1)
        ->and(timelineFilterEntryKeys($paginator))->toBe([$scenario['ids']['note']]);
});

it('retourne un résultat vide lorsqu’aucun événement ne correspond à la période', function (): void {
    $scenario = timelineFilterScenario();

    $paginator = app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        perPage: 100,
        from: '2027-01-01',
    );

    expect($paginator->total())->toBe(0)
        ->and($paginator->items())->toBeEmpty();
});

it('refuse une date invalide ou une période inversée', function (?string $from, ?string $to, string $message): void {
    $scenario = timelineFilterScenario();

    expect(fn () => app(ClientActivityTimelineReader::class)->read(
        $scenario['actor'],
        $scenario['client'],
        from: $from,
        to: $to,
    ))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'format invalide' => ['12/03/2026', null, 'Date de filtre invalide (format attendu : AAAA-MM-JJ).'],
    'date impossible' => ['2026-02-31', null, 'Date de filtre invalide (format attendu : AAAA-MM-JJ).'],
    'période inversée' => ['2026-03-10', '2026-03-09', 'La date de début doit être antérieure ou égale à la date de fin.'],
]);

it('applique les filtres avant le comptage et la pagination avec un tri déterministe', function (): void {
    $actor = timelineFilterActor();
    $client = Client::factory()->create();

    foreach (range(1, 30) as $day) {
        ClientNote::factory()->for($client)->create([
            'user_id' => $actor->getKey(),
            'content' => sprintf('Note filtrée paginée %02d', $day),
            'noted_at' => sprintf('2026-04-%02d 09:00:00', $day),
        ]);

        timelineFilterLog($client, $actor, sprintf('2026-04-%02d 09:00:00', $day));
    }

    $reader = app(ClientActivityTimelineReader::class);
    $firstPage = $reader->read(
        $actor,
        $client,
        perPage: 5,
        page: 1,
        category: ClientActivityTimelineCategory::NOTE,
        from: '2026-04-01',
        to: '2026-04-30',
    );
    $secondPage = $reader->read(
        $actor,
        $client,
        perPage: 5,
        page: 2,
        category: ClientActivityTimelineCategory::NOTE,
        from: '2026-04-01',
        to: '2026-04-30',
    );
    $outOfRange = $reader->read(
        $actor,
        $client,
        perPage: 5,
        page: 99,
        category: ClientActivityTimelineCategory::NOTE,
        from: '2026-04-01',
        to: '2026-04-30',
    );

    expect($firstPage->total())->toBe(30)
        ->and($firstPage->items())->toHaveCount(5)
        ->and($secondPage->items())->toHaveCount(5)
        ->and(collect($firstPage->items())->pluck('note.content')->all())->toBe([
            'Note filtrée paginée 30',
            'Note filtrée paginée 29',
            'Note filtrée paginée 28',
            'Note filtrée paginée 27',
            'Note filtrée paginée 26',
        ])
        ->and(collect($secondPage->items())->pluck('note.content')->all())->toBe([
            'Note filtrée paginée 25',
            'Note filtrée paginée 24',
            'Note filtrée paginée 23',
            'Note filtrée paginée 22',
            'Note filtrée paginée 21',
        ])
        ->and($outOfRange->total())->toBe(30)
        ->and($outOfRange->items())->toBeEmpty();
});

it('conserve l’ordre entre sources lorsqu’elles partagent la même date filtrée', function (): void {
    $actor = timelineFilterActor();
    $client = Client::factory()->create();
    $timestamp = '2026-03-12 09:00:00';
    $log = timelineFilterLog($client, $actor, $timestamp);
    $note = ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'noted_at' => $timestamp,
    ]);
    $interaction = ClientInteraction::factory()->for($client)->create([
        'category' => ClientInteraction::CATEGORY_CALL,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => $timestamp,
    ]);

    $all = app(ClientActivityTimelineReader::class)->read(
        $actor,
        $client,
        category: ClientActivityTimelineCategory::INTERACTION,
    );
    $call = app(ClientActivityTimelineReader::class)->read(
        $actor,
        $client,
        category: ClientInteraction::CATEGORY_CALL,
    );

    expect(timelineFilterEntryKeys($all))->toBe(['interaction-'.$interaction->getKey()])
        ->and(timelineFilterEntryKeys($call))->toBe(['interaction-'.$interaction->getKey()]);

    $unfiltered = app(ClientActivityTimelineReader::class)->read($actor, $client);
    expect(timelineFilterEntryKeys($unfiltered))->toBe([
        'log-'.$log->getKey(),
        'note-'.$note->getKey(),
        'interaction-'.$interaction->getKey(),
    ]);
});

it('ne révèle ni ne compte les catégories interdites avant le filtrage', function (): void {
    $scenario = timelineFilterScenario();
    $restrictedActor = timelineFilterUser('clients.clients.view');
    $reader = app(ClientActivityTimelineReader::class);

    $notes = $reader->read($restrictedActor, $scenario['client'], category: ClientActivityTimelineCategory::NOTE);
    $interactions = $reader->read($restrictedActor, $scenario['client'], category: ClientActivityTimelineCategory::INTERACTION);
    $documents = $reader->read($restrictedActor, $scenario['client'], category: ClientActivityTimelineCategory::DOCUMENT);
    $commercialConditions = $reader->read($restrictedActor, $scenario['client'], category: ClientActivityTimelineCategory::COMMERCIAL_CONDITIONS);
    $clients = $reader->read($restrictedActor, $scenario['client'], category: ClientActivityTimelineCategory::CLIENT);
    $all = $reader->read($restrictedActor, $scenario['client'], perPage: 100);

    expect($notes->total())->toBe(0)
        ->and($notes->items())->toBeEmpty()
        ->and($interactions->total())->toBe(0)
        ->and($interactions->items())->toBeEmpty()
        ->and($documents->total())->toBe(0)
        ->and($documents->items())->toBeEmpty()
        ->and($commercialConditions->total())->toBe(0)
        ->and($commercialConditions->items())->toBeEmpty()
        ->and($clients->total())->toBe(3)
        ->and($all->total())->toBe(5);
});

it('applique les mêmes filtres SQL avant le comptage et la sélection de page', function (): void {
    $scenario = timelineFilterScenario();

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        app(ClientActivityTimelineReader::class)->read(
            $scenario['actor'],
            $scenario['client'],
            perPage: 5,
            category: ClientActivityTimelineCategory::NOTE,
            from: '2026-03-07',
            to: '2026-03-07',
        );

        $queries = collect(DB::getQueryLog())->pluck('query');
        $bindings = collect(DB::getQueryLog())->pluck('bindings');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $countQuery = $queries->first(fn (string $query): bool => str_contains($query, 'count(*)'));
    $pageQuery = $queries->first(fn (string $query): bool => str_contains($query, 'limit'));

    expect($countQuery)->toBeString()
        ->and($pageQuery)->toBeString()
        ->and($countQuery)->toContain('timeline_sources')
        ->and($countQuery)->toContain('category_key')
        ->and($countQuery)->toContain('occurred_at')
        ->and($pageQuery)->toContain('timeline_sources')
        ->and($pageQuery)->toContain('category_key')
        ->and($pageQuery)->toContain('occurred_at')
        ->and($pageQuery)->toContain('limit');

    $expectedBindings = [
        ClientActivityTimelineCategory::NOTE,
        '2026-03-07 00:00:00',
        '2026-03-08 00:00:00',
    ];

    expect($bindings->filter(fn (array $queryBindings): bool => collect($expectedBindings)
        ->every(fn (string $binding): bool => in_array($binding, $queryBindings, true))))
        ->toHaveCount(2);
});

it('respecte le fuseau horaire configuré pour les bornes de journée', function (): void {
    $scenario = timelineFilterScenario();
    $originalTimezone = config('app.timezone');
    config(['app.timezone' => 'Europe/Paris']);

    try {
        $client = Client::factory()->create();
        $start = timelineFilterLog($client, $scenario['actor'], '2026-03-29 00:00:00');
        $end = timelineFilterLog($client, $scenario['actor'], '2026-03-29 23:59:59');
        timelineFilterLog($client, $scenario['actor'], '2026-03-30 00:00:00');

        $paginator = app(ClientActivityTimelineReader::class)->read(
            $scenario['actor'],
            $client,
            perPage: 100,
            from: '2026-03-29',
            to: '2026-03-29',
        );

        expect($paginator->total())->toBe(2)
            ->and(timelineFilterEntryKeys($paginator))->toBe([
                'log-'.$end->getKey(),
                'log-'.$start->getKey(),
            ]);
    } finally {
        config(['app.timezone' => $originalTimezone]);
    }
});

it('ne dégrade pas le nombre de requêtes lors de l’hydratation filtrée', function (): void {
    $actor = timelineFilterActor();
    $client = Client::factory()->create();

    foreach (range(1, 10) as $day) {
        ClientNote::factory()->for($client)->create([
            'user_id' => $actor->getKey(),
            'noted_at' => sprintf('2026-04-%02d 09:00:00', $day),
        ]);
    }

    $reader = app(ClientActivityTimelineReader::class);
    $reader->read($actor, $client, perPage: 100, category: ClientActivityTimelineCategory::NOTE);

    $lowVolumeQueries = 0;
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $reader->read($actor, $client, perPage: 100, category: ClientActivityTimelineCategory::NOTE);
        $lowVolumeQueries = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    foreach (range(11, 40) as $day) {
        ClientNote::factory()->for($client)->create([
            'user_id' => $actor->getKey(),
            'noted_at' => sprintf('2026-05-%02d 09:00:00', $day - 10),
        ]);
    }

    $highVolumeQueries = 0;
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $paginator = $reader->read($actor, $client, perPage: 100, category: ClientActivityTimelineCategory::NOTE);
        $highVolumeQueries = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($paginator->total())->toBe(40)
        ->and($highVolumeQueries)->toBe($lowVolumeQueries);
});
