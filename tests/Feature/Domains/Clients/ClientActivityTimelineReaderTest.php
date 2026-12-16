<?php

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
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientTimelineReaderUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

function clientTimelineReaderLog(
    Client $client,
    User $actor,
    string $occurredAt,
    string $action = ClientActivityRecorder::ACTION_CLIENT_UPDATED,
): ClientActivityLog {
    return ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => $action,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => $occurredAt,
        'context' => [],
    ]);
}

it('trie les trois sources par date puis par rang et identifiant décroissants', function (): void {
    $actor = clientTimelineReaderUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.interactions.view',
    );
    $client = Client::factory()->create();
    $olderLog = clientTimelineReaderLog($client, $actor, '2026-03-12 08:00:00');
    $firstLog = clientTimelineReaderLog($client, $actor, '2026-03-12 09:00:00');
    $secondLog = clientTimelineReaderLog($client, $actor, '2026-03-12 09:00:00');
    $note = ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'noted_at' => '2026-03-12 09:00:00',
    ]);
    $interaction = ClientInteraction::factory()->for($client)->create([
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
    ]);

    $entries = collect(app(ClientActivityTimelineReader::class)
        ->read($actor, $client)
        ->items());

    expect($entries)->toHaveCount(5)
        ->and($entries[0]->log?->is($secondLog))->toBeTrue()
        ->and($entries[1]->log?->is($firstLog))->toBeTrue()
        ->and($entries[2]->note?->is($note))->toBeTrue()
        ->and($entries[3]->interaction?->is($interaction))->toBeTrue()
        ->and($entries[4]->log?->is($olderLog))->toBeTrue();
});

it('répartit les entrées sans doublon ni perte entre les pages', function (): void {
    $actor = clientTimelineReaderUser('clients.clients.view');
    $client = Client::factory()->create();
    $logs = collect(range(1, 5))->map(
        fn (int $day): ClientActivityLog => clientTimelineReaderLog(
            $client,
            $actor,
            sprintf('2026-03-%02d 09:00:00', $day),
        ),
    );
    $expected = $logs->reverse()->pluck('id')->all();
    $reader = app(ClientActivityTimelineReader::class);

    $firstPage = $reader->read($actor, $client, perPage: 2, page: 1);
    $secondPage = $reader->read($actor, $client, perPage: 2, page: 2);
    $thirdPage = $reader->read($actor, $client, perPage: 2, page: 3);
    $outOfRangePage = $reader->read($actor, $client, perPage: 2, page: 4);

    $actualIds = collect([$firstPage, $secondPage, $thirdPage])
        ->flatMap(fn ($page): array => collect($page->items())
            ->map(fn ($entry): int => (int) $entry->log?->getKey())
            ->all())
        ->all();

    expect($firstPage->total())->toBe(5)
        ->and($firstPage->items())->toHaveCount(2)
        ->and($secondPage->items())->toHaveCount(2)
        ->and($thirdPage->items())->toHaveCount(1)
        ->and($actualIds)->toBe($expected)
        ->and($outOfRangePage->total())->toBe(5)
        ->and($outOfRangePage->items())->toBeEmpty();
});

it('borne le nombre d’entrées par page', function (int $requested, int $expected): void {
    $actor = clientTimelineReaderUser('clients.clients.view');
    $client = Client::factory()->create();

    $paginator = app(ClientActivityTimelineReader::class)
        ->read($actor, $client, perPage: $requested);

    expect($paginator->perPage())->toBe($expected);
})->with([
    'inférieur au minimum' => [0, 1],
    'supérieur au maximum' => [101, 100],
]);

it('refuse la consultation sans permission de consulter les clients', function (): void {
    $actor = clientTimelineReaderUser();
    $client = Client::factory()->create();

    expect(fn () => app(ClientActivityTimelineReader::class)->read($actor, $client))
        ->toThrow(AuthorizationException::class);
});

it('refuse un client archivé sans permission de consulter les archives', function (): void {
    $actor = clientTimelineReaderUser('clients.clients.view');
    $client = Client::factory()->create();
    $client->archive();

    expect(fn () => app(ClientActivityTimelineReader::class)->read($actor, $client))
        ->toThrow(AuthorizationException::class);
});

it('autorise un client archivé avec la permission des archives', function (): void {
    $actor = clientTimelineReaderUser('clients.clients.view', 'clients.archives.view');
    $client = Client::factory()->create();
    clientTimelineReaderLog($client, $actor, '2026-03-12 09:00:00');
    $client->archive();

    $paginator = app(ClientActivityTimelineReader::class)->read($actor, $client);

    expect($paginator->total())->toBe(1);
});

it('exclut les sources et actions interdites avant le comptage et l’hydratation', function (): void {
    $actor = clientTimelineReaderUser('clients.clients.view');
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->for($client)->create();
    $visibleLog = clientTimelineReaderLog($client, $actor, '2026-03-10 09:00:00');

    clientTimelineReaderLog(
        $client,
        $actor,
        '2026-03-12 09:00:00',
        ClientCommercialConditionActivityRecorder::ACTION_CREATED,
    );
    clientTimelineReaderLog(
        $client,
        $actor,
        '2026-03-12 09:00:00',
        ClientActivityRecorder::ACTION_DOCUMENT_CREATED,
    );
    ClientActivityLog::create([
        'subject_type' => $contact->getMorphClass(),
        'subject_id' => $contact->getKey(),
        'action' => ClientActivityRecorder::ACTION_CONTACT_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
        'context' => [],
    ]);
    ClientActivityLog::create([
        'subject_type' => $address->getMorphClass(),
        'subject_id' => $address->getKey(),
        'action' => ClientActivityRecorder::ACTION_ADDRESS_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-11 09:00:00',
        'context' => [],
    ]);
    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'noted_at' => '2026-03-12 09:00:00',
    ]);
    ClientInteraction::factory()->for($client)->create([
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
    ]);

    $entries = collect(app(ClientActivityTimelineReader::class)
        ->read($actor, $client)
        ->items());

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->log?->action)->toBe(ClientActivityRecorder::ACTION_ADDRESS_UPDATED)
        ->and($entries[1]->log?->is($visibleLog))->toBeTrue();
});

it('filtre les événements documentaires et de version selon les permissions', function (bool $canViewVersions, int $expectedTotal): void {
    $actor = clientTimelineReaderUser(...array_values(array_filter([
        'clients.clients.view',
        'documents.documents.view',
        $canViewVersions ? 'documents.versions.view' : null,
    ])));
    $client = Client::factory()->create();

    clientTimelineReaderLog(
        $client,
        $actor,
        '2026-03-10 09:00:00',
        ClientActivityRecorder::ACTION_DOCUMENT_CREATED,
    );
    clientTimelineReaderLog(
        $client,
        $actor,
        '2026-03-12 09:00:00',
        ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED,
    );

    $paginator = app(ClientActivityTimelineReader::class)->read($actor, $client);

    expect($paginator->total())->toBe($expectedTotal);
})->with([
    'sans permission des versions' => [false, 1],
    'avec permission des versions' => [true, 2],
]);

it('ne charge pas les contacts sans permission ni ne compte leurs événements', function (): void {
    $actor = clientTimelineReaderUser('clients.clients.view');
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    ClientInteraction::factory()->for($client)->create([
        'contact_id' => $contact->getKey(),
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
    ]);
    ClientActivityLog::create([
        'subject_type' => $contact->getMorphClass(),
        'subject_id' => $contact->getKey(),
        'action' => ClientActivityRecorder::ACTION_CONTACT_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
        'context' => [],
    ]);

    $reader = app(ClientActivityTimelineReader::class);
    $withoutContacts = $reader->read($actor, $client);

    $contactActor = clientTimelineReaderUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.interactions.view',
    );
    $withContacts = $reader->read($contactActor, $client);

    expect($withoutContacts->total())->toBe(0)
        ->and($withContacts->total())->toBe(2);
});

it('limite les enfants visibles au périmètre d’archivage autorisé', function (): void {
    $actor = clientTimelineReaderUser('clients.clients.view');
    $archivesActor = clientTimelineReaderUser('clients.clients.view', 'clients.archives.view');
    $client = Client::factory()->create();
    $activeEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Agence active']);
    $archivedEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Agence archivée']);
    $archivedEstablishment->archive();

    ClientActivityLog::create([
        'subject_type' => $activeEstablishment->getMorphClass(),
        'subject_id' => $activeEstablishment->getKey(),
        'action' => ClientActivityRecorder::ACTION_ESTABLISHMENT_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-10 09:00:00',
        'context' => [],
    ]);
    ClientActivityLog::create([
        'subject_type' => $archivedEstablishment->getMorphClass(),
        'subject_id' => $archivedEstablishment->getKey(),
        'action' => ClientActivityRecorder::ACTION_ESTABLISHMENT_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
        'context' => [],
    ]);

    $reader = app(ClientActivityTimelineReader::class);
    $withoutArchives = $reader->read($actor, $client);
    $withArchives = $reader->read($archivesActor, $client);

    expect($withoutArchives->total())->toBe(1)
        ->and(collect($withoutArchives->items())->sole()->subjectLabel)->toBe('Agence active')
        ->and($withArchives->total())->toBe(2)
        ->and(collect($withArchives->items())->first()->subjectLabel)->toBe('Agence archivée');
});

it('ne charge le contact d’une interaction que si la permission des contacts est accordée', function (): void {
    $withoutContactsActor = clientTimelineReaderUser(
        'clients.clients.view',
        'clients.interactions.view',
    );
    $withContactsActor = clientTimelineReaderUser(
        'clients.clients.view',
        'clients.interactions.view',
        'clients.contacts.view',
    );
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    ClientInteraction::factory()->for($client)->create([
        'contact_id' => $contact->getKey(),
        'actor_user_id' => $withoutContactsActor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
    ]);
    $reader = app(ClientActivityTimelineReader::class);

    $withoutContact = collect($reader->read($withoutContactsActor, $client)->items())->sole();
    $withContact = collect($reader->read($withContactsActor, $client)->items())->sole();

    expect($withoutContact->interaction?->relationLoaded('contact'))->toBeFalse()
        ->and($withContact->interaction?->relationLoaded('contact'))->toBeTrue()
        ->and($withContact->interaction?->contact?->is($contact))->toBeTrue();
});
