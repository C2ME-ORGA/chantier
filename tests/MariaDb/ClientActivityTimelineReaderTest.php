<?php

use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Services\ClientActivityTimelineReader;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Tests\Support\ClientActivityTimelineScenario;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

it('produit sur MariaDB le snapshot de référence partagé avec SQLite', function (): void {
    ['actor' => $actor, 'client' => $client] = ClientActivityTimelineScenario::create();
    $reader = app(ClientActivityTimelineReader::class);
    $signature = [];
    $pageSizes = [];
    $uniqueEntries = [];

    foreach ([1, 2, 3] as $page) {
        $paginator = $reader->read($actor, $client, perPage: 25, page: $page);
        $pageSizes[] = count($paginator->items());
        $pageSignature = ClientActivityTimelineScenario::signatureOf($paginator->items());
        $signature = [...$signature, ...$pageSignature];

        foreach ($pageSignature as $entry) {
            $uniqueEntries[$entry['kind'].'-'.$entry['id']] = true;
        }
    }

    $outOfRange = $reader->read($actor, $client, perPage: 25, page: 99);

    expect($pageSizes)->toBe([25, 25, 14])
        ->and($signature)->toBe(ClientActivityTimelineScenario::expectedSignature())
        ->and($uniqueEntries)->toHaveCount(64)
        ->and($outOfRange->total())->toBe(64)
        ->and($outOfRange->items())->toBeEmpty();
});

it('applique les permissions avant le comptage MariaDB', function (): void {
    ['client' => $client] = ClientActivityTimelineScenario::create();
    $restrictedActor = User::factory()->create();
    $restrictedActor->givePermissionTo('clients.clients.view');

    $paginator = app(ClientActivityTimelineReader::class)
        ->read($restrictedActor, $client, perPage: 100);
    $entries = collect($paginator->items());

    expect($paginator->total())->toBe(32)
        ->and($entries)->toHaveCount(32)
        ->and($entries->every(fn ($entry): bool => $entry->log instanceof ClientActivityLog))->toBeTrue()
        ->and($entries->pluck('log.id')->all())
        ->not->toContain(8003)
        ->not->toContain(8005)
        ->not->toContain(8006)
        ->not->toContain(8007)
        ->not->toContain(8008)
        ->not->toContain(8009)
        ->and($entries->pluck('log.id')->all())->toContain(8001, 8002, 8004, 8010);
});

it('hydrate les trois sources et leurs relations sur MariaDB', function (): void {
    ['actor' => $actor, 'client' => $client] = ClientActivityTimelineScenario::create();

    $entries = collect(app(ClientActivityTimelineReader::class)
        ->read($actor, $client, perPage: 100)
        ->items());
    $logs = $entries->filter(fn ($entry): bool => $entry->log !== null)->keyBy(fn ($entry): int => (int) $entry->log->getKey());
    $notes = $entries->filter(fn ($entry): bool => $entry->note !== null)->keyBy(fn ($entry): int => (int) $entry->note->getKey());
    $interactions = $entries->filter(fn ($entry): bool => $entry->interaction !== null)->keyBy(fn ($entry): int => (int) $entry->interaction->getKey());

    expect($entries)->toHaveCount(64)
        ->and($logs)->toHaveCount(38)
        ->and($notes)->toHaveCount(13)
        ->and($interactions)->toHaveCount(13)
        ->and($logs->every(fn ($entry): bool => $entry->log->relationLoaded('actor')))->toBeTrue()
        ->and($notes->every(fn ($entry): bool => $entry->note->relationLoaded('user')))->toBeTrue()
        ->and($interactions->every(fn ($entry): bool => $entry->interaction->relationLoaded('actor')
            && $entry->interaction->relationLoaded('contact')))->toBeTrue()
        ->and($logs->get(8005)?->subjectLabel)->toBe('Agence archivée')
        ->and($logs->get(8006)?->subjectLabel)->toBe('Contact Archivé')
        ->and($logs->get(8007)?->subjectLabel)->toBe('Agence — Rennes')
        ->and($logs->get(8008)?->category)->toBe('Document')
        ->and($logs->get(8008)?->subjectLabel)->toBe('Contrat')
        ->and($notes->get(8103)?->note?->user)->toBeNull()
        ->and($interactions->get(8201)?->interaction?->contact?->first_name)->toBe('Camille')
        ->and($interactions->get(8203)?->interaction?->actor)->toBeNull()
        ->and($interactions->get(8203)?->interaction?->contact)->toBeNull();
});

it('filtre les catégories et périodes sur MariaDB avec des totaux cohérents', function (): void {
    ['actor' => $actor, 'client' => $client] = ClientActivityTimelineScenario::create();
    $reader = app(ClientActivityTimelineReader::class);

    $cases = [
        ['category' => 'client', 'from' => null, 'to' => null, 'total' => 30],
        ['category' => 'establishment', 'from' => null, 'to' => null, 'total' => 2],
        ['category' => 'contact', 'from' => null, 'to' => null, 'total' => 2],
        ['category' => 'address', 'from' => null, 'to' => null, 'total' => 2],
        ['category' => 'commercial_conditions', 'from' => null, 'to' => null, 'total' => 1],
        ['category' => 'document', 'from' => null, 'to' => null, 'total' => 1],
        ['category' => 'note', 'from' => null, 'to' => null, 'total' => 13],
        ['category' => 'interaction', 'from' => null, 'to' => null, 'total' => 13],
        ['category' => 'call', 'from' => null, 'to' => null, 'total' => 13],
        ['category' => null, 'from' => '2026-03-25', 'to' => null, 'total' => 20],
        ['category' => null, 'from' => null, 'to' => '2026-03-01', 'total' => 3],
        ['category' => null, 'from' => '2026-03-01', 'to' => '2026-03-01', 'total' => 3],
        ['category' => 'note', 'from' => '2026-03-01', 'to' => '2026-03-05', 'total' => 5],
        ['category' => 'interaction', 'from' => '2026-03-01', 'to' => '2026-03-05', 'total' => 5],
        ['category' => 'client', 'from' => '2026-03-01', 'to' => '2026-03-05', 'total' => 5],
        ['category' => 'client', 'from' => '2026-03-25', 'to' => '2026-03-28', 'total' => 4],
    ];

    foreach ($cases as $case) {
        $paginator = $reader->read(
            $actor,
            $client,
            perPage: 100,
            category: $case['category'],
            from: $case['from'],
            to: $case['to'],
        );

        expect($paginator->total())->toBe($case['total'])
            ->and($paginator->items())->toHaveCount($case['total']);
    }
});

it('pagine et compte les mêmes résultats filtrés sur MariaDB', function (): void {
    ['actor' => $actor, 'client' => $client] = ClientActivityTimelineScenario::create();
    $reader = app(ClientActivityTimelineReader::class);
    $sourceIds = [];

    foreach ([1, 2, 3] as $page) {
        $paginator = $reader->read($actor, $client, perPage: 5, page: $page, category: 'note');
        expect($paginator->total())->toBe(13);

        foreach ($paginator->items() as $entry) {
            $sourceIds[] = (int) $entry->note?->getKey();
        }
    }

    $outOfRange = $reader->read($actor, $client, perPage: 5, page: 4, category: 'note');

    expect($sourceIds)->toBe([
        8102, 8101, 8103, 8120, 8119,
        8118, 8117, 8116, 8115, 8114,
        8113, 8112, 8111,
    ])
        ->and($outOfRange->total())->toBe(13)
        ->and($outOfRange->items())->toBeEmpty();
});

it('applique les permissions avant les filtres sur MariaDB', function (): void {
    ['client' => $client] = ClientActivityTimelineScenario::create();
    $restrictedActor = User::factory()->create();
    $restrictedActor->givePermissionTo('clients.clients.view');
    $reader = app(ClientActivityTimelineReader::class);

    expect($reader->read($restrictedActor, $client, category: 'note')->total())->toBe(0)
        ->and($reader->read($restrictedActor, $client, category: 'note')->items())->toBeEmpty()
        ->and($reader->read($restrictedActor, $client, category: 'interaction')->total())->toBe(0)
        ->and($reader->read($restrictedActor, $client, category: 'document')->total())->toBe(0)
        ->and($reader->read($restrictedActor, $client, category: 'commercial_conditions')->total())->toBe(0)
        ->and($reader->read($restrictedActor, $client, category: 'contact')->total())->toBe(0)
        ->and($reader->read($restrictedActor, $client, category: 'client')->total())->toBe(30);

    expect(fn () => $reader->read($restrictedActor, $client, category: 'csv'))
        ->toThrow(InvalidArgumentException::class);
});
