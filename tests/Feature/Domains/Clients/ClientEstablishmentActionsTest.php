<?php

use App\Domains\Clients\Actions\CreateClientEstablishment;
use App\Domains\Clients\Actions\UpdateClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function establishmentManagementUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

it('crée un établissement en normalisant son SIRET cohérent avec le SIREN', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement', 'siren' => '123456782']);

    $establishment = app(CreateClientEstablishment::class)->handle(establishmentManagementUser(), $client, [
        'name' => 'Siège social',
        'siret' => '123 456 782 00002',
        'is_head_office' => true,
    ]);

    expect($establishment->siret)->toBe('12345678200002')
        ->and($establishment->is_head_office)->toBeTrue()
        ->and($establishment->client_id)->toBe($client->id);
});

it('refuse un SIRET incohérent avec le SIREN du client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise SIRET Incohérent', 'siren' => '123456782']);

    expect(fn () => app(CreateClientEstablishment::class)->handle(establishmentManagementUser(), $client, [
        'name' => 'Établissement incohérent',
        'siret' => '98765432400001',
    ]))->toThrow(ValidationException::class, 'Le SIRET ne correspond pas au SIREN de l’entreprise.');
});

it('refuse un établissement rattaché à un particulier', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);

    expect(fn () => app(CreateClientEstablishment::class)->handle(establishmentManagementUser(), $client, [
        'name' => 'Établissement interdit',
    ]))->toThrow(ValidationException::class);
});

it('refuse la création et la modification sur un client archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Archivée']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $client->archive();

    expect(fn () => app(CreateClientEstablishment::class)->handle(establishmentManagementUser(), $client, [
        'name' => 'Nouvel établissement',
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateClientEstablishment::class)->handle(
        establishmentManagementUser(),
        $client,
        $establishment->id,
        ['name' => 'Modification interdite'],
    ))->toThrow(ValidationException::class);
});

it('refuse la modification d’un établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement Archivé']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);
    $establishment->archive();

    expect(fn () => app(UpdateClientEstablishment::class)->handle(
        establishmentManagementUser(),
        $client,
        $establishment->id,
        ['name' => 'Nouveau nom'],
    ))->toThrow(ValidationException::class);
});

it('refuse la modification d’un établissement appartenant à un autre client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client A']);
    $otherClient = Client::factory()->create(['type' => 'company']);
    $otherClient->companyDetails()->create(['legal_name' => 'Client B']);
    $establishment = ClientEstablishment::factory()->for($otherClient)->create();

    expect(fn () => app(UpdateClientEstablishment::class)->handle(
        establishmentManagementUser(),
        $client,
        $establishment->id,
        ['name' => 'Tentative de rattachement croisé'],
    ))->toThrow(ValidationException::class);

    expect($establishment->fresh()->name)->not->toBe('Tentative de rattachement croisé');
});

it('refuse la gestion des établissements sans autorisation', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Sans Droit']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);
    $user = User::factory()->create();

    expect(fn () => app(CreateClientEstablishment::class)->handle($user, $client, [
        'name' => 'Établissement non autorisé',
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateClientEstablishment::class)->handle($user, $client, $establishment->id, [
        'name' => 'Modification non autorisée',
    ]))->toThrow(AuthorizationException::class);

    expect($establishment->fresh()->name)->toBe('Ancien nom');
});
