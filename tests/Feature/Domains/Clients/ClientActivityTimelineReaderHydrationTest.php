<?php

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
use App\Filament\Pages\Clients\ClientActivityPresenter;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientTimelineHydrationUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

/**
 * @return array<int, string>
 */
function clientTimelineHydrationPermissions(): array
{
    return [
        'clients.clients.view',
        'clients.contacts.view',
        'clients.interactions.view',
    ];
}

function clientTimelineHydrationLog(
    Client $client,
    ?User $actor,
    string $occurredAt,
    ?Model $subject = null,
): ClientActivityLog {
    $subject ??= $client;

    return ClientActivityLog::create([
        'subject_type' => $subject->getMorphClass(),
        'subject_id' => $subject->getKey(),
        'action' => ClientActivityRecorder::ACTION_CLIENT_UPDATED,
        'actor_user_id' => $actor?->getKey(),
        'occurred_at' => $occurredAt,
        'context' => [],
    ]);
}

/**
 * @param  Closure(): mixed  $callback
 */
function clientTimelineHydrationQueryCount(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

/**
 * @param  list<ClientActivityTimelineEntry>  $entries
 */
function clientTimelineHydrationPresent(array $entries): array
{
    return app(ClientActivityPresenter::class)->present(collect($entries));
}

it('conserve un nombre de requêtes borné lorsque le volume de l’historique augmente', function (): void {
    $actor = clientTimelineHydrationUser(...clientTimelineHydrationPermissions());
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->for($client)->create();
    $reader = app(ClientActivityTimelineReader::class);

    clientTimelineHydrationLog($client, $actor, '2026-03-12 12:00:00');
    clientTimelineHydrationLog($client, $actor, '2026-03-12 12:00:00', $establishment);
    clientTimelineHydrationLog($client, $actor, '2026-03-12 12:00:00', $contact);
    clientTimelineHydrationLog($client, $actor, '2026-03-12 12:00:00', $address);
    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'noted_at' => '2026-03-12 12:00:00',
    ]);
    ClientInteraction::factory()->for($client)->create([
        'contact_id' => $contact->getKey(),
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 12:00:00',
    ]);

    $reader->read($actor, $client, perPage: 100);

    $lowVolumeCount = clientTimelineHydrationQueryCount(
        fn () => $reader->read($actor, $client, perPage: 100),
    );

    foreach (range(1, 15) as $index) {
        $occurredAt = sprintf('2026-03-11 %02d:00:00', $index);

        clientTimelineHydrationLog($client, $actor, $occurredAt);
        clientTimelineHydrationLog($client, $actor, $occurredAt, $establishment);
        clientTimelineHydrationLog($client, $actor, $occurredAt, $contact);
        clientTimelineHydrationLog($client, $actor, $occurredAt, $address);
    }

    foreach (range(1, 10) as $index) {
        $occurredAt = sprintf('2026-03-10 %02d:00:00', $index);

        ClientNote::factory()->for($client)->create([
            'user_id' => $actor->getKey(),
            'noted_at' => $occurredAt,
        ]);
        ClientInteraction::factory()->for($client)->create([
            'contact_id' => $contact->getKey(),
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => $occurredAt,
        ]);
    }

    $highVolume = null;
    $highVolumeCount = clientTimelineHydrationQueryCount(
        function () use ($reader, $actor, $client, &$highVolume): void {
            $highVolume = $reader->read($actor, $client, perPage: 100);
        },
    );

    expect($highVolume?->total())->toBe(86)
        ->and($highVolume?->items())->toHaveCount(86)
        ->and($highVolumeCount)->toBe($lowVolumeCount);
});

it('charge les auteurs absents sans requête paresseuse et conserve le libellé neutre', function (): void {
    $actor = clientTimelineHydrationUser(...clientTimelineHydrationPermissions());
    $client = Client::factory()->create();
    clientTimelineHydrationLog($client, null, '2026-03-12 09:00:00');
    ClientNote::factory()->for($client)->create([
        'user_id' => null,
        'noted_at' => '2026-03-12 09:00:00',
    ]);
    ClientInteraction::factory()->for($client)->create([
        'actor_user_id' => null,
        'occurred_at' => '2026-03-12 09:00:00',
    ]);

    $entries = app(ClientActivityTimelineReader::class)->read($actor, $client)->items();
    $presented = clientTimelineHydrationPresent($entries);

    expect($entries[0]->log?->relationLoaded('actor'))->toBeTrue()
        ->and($entries[1]->note?->relationLoaded('user'))->toBeTrue()
        ->and($entries[2]->interaction?->relationLoaded('actor'))->toBeTrue()
        ->and(collect($presented)->flatMap(fn (array $group): array => $group['entries'])
            ->pluck('actor_label')
            ->all())->toBe([
                'Utilisateur inconnu',
                'Utilisateur inconnu',
                'Utilisateur inconnu',
            ]);
});

it('conserve le libellé de repli d’un établissement sans nom', function (): void {
    $actor = clientTimelineHydrationUser('clients.clients.view');
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => '']);
    clientTimelineHydrationLog($client, $actor, '2026-03-12 09:00:00', $establishment);

    $entry = collect(app(ClientActivityTimelineReader::class)
        ->read($actor, $client)
        ->items())->sole();

    expect($entry->subjectLabel)->toBe('Établissement #'.$establishment->getKey());
});

it('exclut les événements rattachés à des sujets enfants inexistants', function (): void {
    $actor = clientTimelineHydrationUser(
        ...array_merge(clientTimelineHydrationPermissions(), ['clients.archives.view']),
    );
    $client = Client::factory()->create();

    ClientActivityLog::create([
        'subject_type' => (new ClientEstablishment)->getMorphClass(),
        'subject_id' => 999999,
        'action' => ClientActivityRecorder::ACTION_ESTABLISHMENT_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
        'context' => [],
    ]);
    ClientActivityLog::create([
        'subject_type' => (new ClientContact)->getMorphClass(),
        'subject_id' => 999999,
        'action' => ClientActivityRecorder::ACTION_CONTACT_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
        'context' => [],
    ]);
    ClientActivityLog::create([
        'subject_type' => (new ClientAddress)->getMorphClass(),
        'subject_id' => 999999,
        'action' => ClientActivityRecorder::ACTION_ADDRESS_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
        'context' => [],
    ]);

    $paginator = app(ClientActivityTimelineReader::class)->read($actor, $client);

    expect($paginator->total())->toBe(0)
        ->and($paginator->items())->toBeEmpty();
});

it('exclut les enfants archivés sans permission et les hydrate avec permission', function (): void {
    $actor = clientTimelineHydrationUser(...clientTimelineHydrationPermissions());
    $archivesActor = clientTimelineHydrationUser(
        ...array_merge(clientTimelineHydrationPermissions(), ['clients.archives.view']),
    );
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Agence archivée']);
    $contact = ClientContact::factory()->for($client)->create([
        'title' => 'Mme',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);
    $address = ClientAddress::factory()->for($client)->create([
        'label' => 'Agence',
        'city' => 'Nantes',
    ]);
    $establishment->archive();
    $contact->archive();
    $address->archive();

    foreach ([$establishment, $contact, $address] as $subject) {
        clientTimelineHydrationLog($client, $actor, '2026-03-12 09:00:00', $subject);
    }

    $reader = app(ClientActivityTimelineReader::class);
    $withoutArchives = $reader->read($actor, $client);
    $withArchives = $reader->read($archivesActor, $client, perPage: 100);

    expect($withoutArchives->total())->toBe(0)
        ->and($withArchives->total())->toBe(3)
        ->and(collect($withArchives->items())->pluck('subjectLabel')->all())->toBe([
            'Agence — Nantes',
            'Mme Camille Martin',
            'Agence archivée',
        ]);
});

it('ne charge et n’affiche le contact d’une interaction que dans le périmètre autorisé', function (): void {
    $withoutContactsActor = clientTimelineHydrationUser(
        'clients.clients.view',
        'clients.interactions.view',
    );
    $withoutArchivesActor = clientTimelineHydrationUser(
        ...clientTimelineHydrationPermissions(),
    );
    $archivesActor = clientTimelineHydrationUser(
        ...array_merge(clientTimelineHydrationPermissions(), ['clients.archives.view']),
    );
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create([
        'title' => null,
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);
    $contact->archive();
    ClientInteraction::factory()->for($client)->create([
        'contact_id' => $contact->getKey(),
        'actor_user_id' => $withoutContactsActor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
    ]);
    $reader = app(ClientActivityTimelineReader::class);

    $withoutContactsEntry = collect($reader->read($withoutContactsActor, $client)->items())->sole();
    $withoutArchivesEntry = collect($reader->read($withoutArchivesActor, $client)->items())->sole();
    $archivesEntry = collect($reader->read($archivesActor, $client)->items())->sole();

    expect($withoutContactsEntry->interaction?->relationLoaded('contact'))->toBeFalse()
        ->and(clientTimelineHydrationPresent([$withoutContactsEntry])[0]['entries'][0]['contact_label'])->toBeNull()
        ->and(clientTimelineHydrationPresent([$withoutArchivesEntry])[0]['entries'][0]['contact_label'])->toBeNull()
        ->and(clientTimelineHydrationPresent([$archivesEntry])[0]['entries'][0]['contact_label'])->toBe('Camille Martin');
});

it('n’exécute aucune requête ni chargement paresseux pendant la présentation de la page', function (): void {
    $actor = clientTimelineHydrationUser(...clientTimelineHydrationPermissions());
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->for($client)->create();

    foreach ([$client, $establishment, $contact, $address] as $subject) {
        clientTimelineHydrationLog($client, $actor, '2026-03-12 09:00:00', $subject);
    }

    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'noted_at' => '2026-03-12 09:00:00',
    ]);
    ClientInteraction::factory()->for($client)->create([
        'contact_id' => $contact->getKey(),
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
    ]);

    $entries = app(ClientActivityTimelineReader::class)->read($actor, $client, perPage: 100)->items();

    $presented = null;
    $queries = [];
    Model::preventLazyLoading(true);
    Model::handleLazyLoadingViolationUsing(static function (Model $model, string $relation): never {
        throw new LogicException(sprintf(
            'Chargement paresseux détecté pour %s::%s.',
            $model::class,
            $relation,
        ));
    });
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $presented = clientTimelineHydrationPresent($entries);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
        Model::preventLazyLoading(false);
        Model::handleLazyLoadingViolationUsing(null);
    }

    expect($entries)->toHaveCount(6)
        ->and($presented)->not->toBeEmpty()
        ->and($queries)->toBeEmpty();
});

it('reconstruit l’ordre exact des clés après hydratation sur plusieurs pages à la même seconde', function (): void {
    $actor = clientTimelineHydrationUser(...clientTimelineHydrationPermissions());
    $client = Client::factory()->create();
    $occurredAt = '2026-03-12 09:00:00';
    $logs = collect(range(1, 4))->map(
        fn (): ClientActivityLog => clientTimelineHydrationLog($client, $actor, $occurredAt),
    );
    $notes = collect(range(1, 3))->map(
        fn (): ClientNote => ClientNote::factory()->for($client)->create([
            'user_id' => $actor->getKey(),
            'noted_at' => $occurredAt,
        ]),
    );
    $interactions = collect(range(1, 3))->map(
        fn (): ClientInteraction => ClientInteraction::factory()->for($client)->create([
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => $occurredAt,
        ]),
    );
    $expected = collect()
        ->merge($logs->reverse()->map(fn (ClientActivityLog $log): string => 'log-'.$log->getKey()))
        ->merge($notes->reverse()->map(fn (ClientNote $note): string => 'note-'.$note->getKey()))
        ->merge($interactions->reverse()->map(fn (ClientInteraction $interaction): string => 'interaction-'.$interaction->getKey()))
        ->all();
    $reader = app(ClientActivityTimelineReader::class);
    $actual = [];
    $pageSizes = [];

    foreach (range(1, 4) as $page) {
        $paginator = $reader->read($actor, $client, perPage: 3, page: $page);
        $pageSizes[] = count($paginator->items());

        foreach ($paginator->items() as $entry) {
            if ($entry->log !== null) {
                $actual[] = 'log-'.$entry->log->getKey();
            } elseif ($entry->note !== null) {
                $actual[] = 'note-'.$entry->note->getKey();
            } elseif ($entry->interaction !== null) {
                $actual[] = 'interaction-'.$entry->interaction->getKey();
            }
        }
    }

    expect($actual)->toBe($expected)
        ->and($pageSizes)->toBe([3, 3, 3, 1]);
});
