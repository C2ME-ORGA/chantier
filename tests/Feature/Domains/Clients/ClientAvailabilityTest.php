<?php

use App\Domains\Clients\Contracts\ClientAvailability;
use App\Domains\Clients\Models\Client;

function clientAvailability(): ClientAvailability
{
    return app(ClientAvailability::class);
}

it('considère un client actif comme disponible', function (): void {
    $client = Client::factory()->create();

    expect(clientAvailability()->isAvailable((int) $client->getKey()))->toBeTrue();
});

it('considère un client inexistant comme indisponible', function (): void {
    expect(clientAvailability()->isAvailable(999999))->toBeFalse();
});

it('considère un identifiant non positif comme indisponible', function (): void {
    expect(clientAvailability()->isAvailable(0))->toBeFalse()
        ->and(clientAvailability()->isAvailable(-1))->toBeFalse();
});

it('considère un client archivé comme indisponible', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(clientAvailability()->isAvailable((int) $client->getKey()))->toBeFalse();
});

it('considère un client fusionné comme indisponible', function (): void {
    $source = Client::factory()->create();
    $target = Client::factory()->create();

    $source->markMergedInto($target, now());

    expect(clientAvailability()->isAvailable((int) $source->getKey()))->toBeFalse()
        ->and(clientAvailability()->isAvailable((int) $target->getKey()))->toBeTrue();
});

it('résout le contrat de disponibilité par le conteneur Laravel', function (): void {
    expect(app(ClientAvailability::class))->toBeInstanceOf(ClientAvailability::class);
});

it('verrouille et considère un client actif comme disponible', function (): void {
    $client = Client::factory()->create();

    expect(clientAvailability()->lockAvailable((int) $client->getKey()))->toBeTrue();
});

it('considère un client archivé comme indisponible sous verrou', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(clientAvailability()->lockAvailable((int) $client->getKey()))->toBeFalse();
});

it('considère un client fusionné comme indisponible sous verrou', function (): void {
    $source = Client::factory()->create();
    $target = Client::factory()->create();
    $source->markMergedInto($target, now());

    expect(clientAvailability()->lockAvailable((int) $source->getKey()))->toBeFalse()
        ->and(clientAvailability()->lockAvailable((int) $target->getKey()))->toBeTrue();
});

it('considère un identifiant non positif comme indisponible sous verrou', function (): void {
    expect(clientAvailability()->lockAvailable(0))->toBeFalse()
        ->and(clientAvailability()->lockAvailable(-1))->toBeFalse();
});
