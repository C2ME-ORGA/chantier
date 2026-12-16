<?php

use App\Domains\Clients\Services\ClientActivityTimelineReader;
use Database\Seeders\RbacCatalogSeeder;
use Tests\Support\ClientActivityTimelineScenario;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

it('produit sur SQLite le snapshot de référence partagé avec MariaDB', function (): void {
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
