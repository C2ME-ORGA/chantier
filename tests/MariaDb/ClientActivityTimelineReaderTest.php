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
