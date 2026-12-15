<?php

use App\Domains\Clients\Contracts\ClientSummaries;
use App\Domains\Clients\Contracts\ClientSummary;
use App\Domains\Clients\Models\Client;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

it('retourne les résumés publics des clients avec leur nom d affichage', function (): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo('clients.clients.view');

    $company = Client::factory()->create();
    $company->companyDetails()->create([
        'legal_name' => 'Bâtir Ouest Construction',
    ]);

    $tradeNameOnly = Client::factory()->create();
    $tradeNameOnly->companyDetails()->create([
        'legal_name' => '',
        'trade_name' => 'Atelier Métal',
    ]);

    $individual = Client::factory()->individual()->create();
    $individual->individualDetails()->create([
        'first_name' => 'Camille',
        'last_name' => 'Durand',
    ]);

    $summaries = app(ClientSummaries::class)->read($actor, [
        $company->id,
        $tradeNameOnly->id,
        $individual->id,
    ]);

    expect($summaries)->toHaveKeys([$company->id, $tradeNameOnly->id, $individual->id])
        ->and($summaries[$company->id])->toBeInstanceOf(ClientSummary::class)
        ->and($summaries[$company->id]->reference)->toBe($company->reference)
        ->and($summaries[$company->id]->displayName)->toBe('Bâtir Ouest Construction')
        ->and($summaries[$company->id]->type)->toBe('company')
        ->and($summaries[$tradeNameOnly->id]->displayName)->toBe('Atelier Métal')
        ->and($summaries[$individual->id]->displayName)->toBe('Camille Durand')
        ->and($summaries[$individual->id]->type)->toBe('individual');
});

it('résout aussi un client archivé pour un document existant', function (): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo('clients.clients.view');

    $client = Client::factory()->create();
    $client->companyDetails()->create([
        'legal_name' => 'Client Archivé',
    ]);
    $client->archive();

    $summary = app(ClientSummaries::class)->read($actor, [$client->id])[$client->id] ?? null;

    expect($summary)->toBeInstanceOf(ClientSummary::class)
        ->and($summary->displayName)->toBe('Client Archivé');
});

it('refuse la lecture des résumés clients sans permission', function (): void {
    $actor = User::factory()->create();
    $client = Client::factory()->create();

    expect(fn () => app(ClientSummaries::class)->read($actor, [$client->id]))
        ->toThrow(AuthorizationException::class);
});

it('ignore les identifiants invalides et retourne un tableau vide sans identifiant', function (): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo('clients.clients.view');

    expect(app(ClientSummaries::class)->read($actor, []))->toBe([])
        ->and(app(ClientSummaries::class)->read($actor, [0, -1]))->toBe([]);
});
