<?php

use App\Domains\Clients\Contracts\ClientSummaries;
use App\Domains\Clients\Contracts\ClientSummary;
use App\Domains\Clients\Models\Client;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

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

it('propose uniquement les clients actifs et non fusionnés à la sélection', function (): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo('clients.clients.view');

    $active = Client::factory()->create();
    $active->companyDetails()->create(['legal_name' => 'Atelier Actif']);

    $archived = Client::factory()->create();
    $archived->companyDetails()->create(['legal_name' => 'Atelier Archivé']);
    $archived->archive();

    $merged = Client::factory()->create();
    $merged->companyDetails()->create(['legal_name' => 'Atelier Fusionné']);
    DB::table('clients')->where('id', $merged->id)->update([
        'merged_into_client_id' => $active->id,
        'merged_at' => now(),
    ]);

    $contract = app(ClientSummaries::class);

    expect($contract->searchAvailable($actor, 'Atelier'))->toHaveKey($active->id)
        ->and($contract->searchAvailable($actor, 'Atelier'))->not->toHaveKeys([$archived->id, $merged->id])
        ->and($contract->searchAvailable($actor, $active->reference))->toHaveKey($active->id)
        ->and($contract->findAvailable($actor, $active->id)?->displayName)->toBe('Atelier Actif')
        ->and($contract->findAvailable($actor, $archived->id))->toBeNull()
        ->and($contract->findAvailable($actor, $merged->id))->toBeNull()
        ->and($contract->findAvailable($actor, 0))->toBeNull();
});

it('refuse la sélection client sans permission de consultation', function (): void {
    $actor = User::factory()->create();

    expect(fn () => app(ClientSummaries::class)->searchAvailable($actor, 'Atelier'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(ClientSummaries::class)->findAvailable($actor, 1))
        ->toThrow(AuthorizationException::class);
});
