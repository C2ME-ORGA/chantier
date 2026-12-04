<?php

use App\Domains\Clients\Actions\CreateClient;
use App\Domains\Clients\Actions\UpdateClient;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientManagementUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

it('crée un client entreprise avec ses informations générales', function (): void {
    $client = app(CreateClient::class)->handle(clientManagementUser(), [
        'type' => 'company',
        'legal_name' => 'Société Création C2ME',
        'trade_name' => 'C2ME Création',
        'siren' => '123 456 782',
        'vat_number' => 'FR 11 123456782',
        'legal_form' => 'SARL',
        'share_capital' => '15000.50',
        'ape_code' => '4120A',
        'incorporation_date' => '2020-01-15',
        'website' => 'https://example.test',
    ]);

    expect($client->reference)->toMatch('/^CLI-\d{6,}$/')
        ->and($client->type)->toBe('company')
        ->and($client->companyDetails)->not->toBeNull()
        ->and($client->companyDetails->legal_name)->toBe('Société Création C2ME')
        ->and($client->companyDetails->siren)->toBe('123456782')
        ->and($client->companyDetails->vat_number)->toBe('FR11123456782')
        ->and($client->individualDetails)->toBeNull();
});

it('crée un client particulier avec son identité', function (): void {
    $client = app(CreateClient::class)->handle(clientManagementUser(), [
        'type' => 'individual',
        'title' => 'Mme',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    expect($client->type)->toBe('individual')
        ->and($client->individualDetails->first_name)->toBe('Camille')
        ->and($client->individualDetails->last_name)->toBe('Martin')
        ->and($client->companyDetails)->toBeNull();
});

it('met à jour un client sans permettre la modification de sa référence', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Ancienne raison sociale']);
    $reference = $client->reference;

    $updated = app(UpdateClient::class)->handle(clientManagementUser(), $client, [
        'type' => 'company',
        'legal_name' => 'Nouvelle raison sociale',
        'reference' => 'CLI-999999',
    ]);

    expect($updated->reference)->toBe($reference)
        ->and($updated->companyDetails->legal_name)->toBe('Nouvelle raison sociale');
});

it('refuse la modification d’un client archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Archivé']);
    $client->archive();

    expect(fn () => app(UpdateClient::class)->handle(clientManagementUser(), $client, [
        'type' => 'company',
        'legal_name' => 'Modification interdite',
    ]))->toThrow(ValidationException::class);
});

it('refuse la conversion en particulier lorsqu’un établissement existe', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Avec Établissement']);
    $establishment = ClientEstablishment::factory()->for($client)->create();

    expect(fn () => app(UpdateClient::class)->handle(clientManagementUser(), $client, [
        'type' => 'individual',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]))->toThrow(ValidationException::class, 'Ce client ne peut pas être converti en particulier tant qu’il possède des établissements.');

    expect($client->fresh()->type)->toBe('company')
        ->and($client->fresh()->companyDetails)->not->toBeNull()
        ->and($establishment->fresh())->not->toBeNull();
});

it('refuse la conversion en particulier lorsqu’un établissement archivé existe', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Établissement Archivé']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $establishment->archive();

    expect(fn () => app(UpdateClient::class)->handle(clientManagementUser(), $client, [
        'type' => 'individual',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]))->toThrow(ValidationException::class, 'Ce client ne peut pas être converti en particulier tant qu’il possède des établissements.');

    expect($client->fresh()->type)->toBe('company')
        ->and($establishment->fresh())->not->toBeNull();
});

it('contrôle la conversion à partir de l’état verrouillé du client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise État Verrouillé']);
    $establishment = ClientEstablishment::factory()->for($client)->create();

    // The in-memory type must not be trusted over the locked database state.
    $client->type = 'individual';

    expect(fn () => app(UpdateClient::class)->handle(clientManagementUser(), $client, [
        'type' => 'individual',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]))->toThrow(ValidationException::class, 'Ce client ne peut pas être converti en particulier tant qu’il possède des établissements.');

    expect($client->fresh()->type)->toBe('company')
        ->and($client->fresh()->companyDetails)->not->toBeNull()
        ->and($establishment->fresh())->not->toBeNull();
});

it('convertit une entreprise sans établissement en particulier sans toucher aux données directes', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Sans Établissement']);
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    $updated = app(UpdateClient::class)->handle(clientManagementUser(), $client, [
        'type' => 'individual',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    expect($updated->type)->toBe('individual')
        ->and($updated->individualDetails->last_name)->toBe('Martin')
        ->and($updated->companyDetails)->toBeNull()
        ->and($contact->fresh())->not->toBeNull()
        ->and($address->fresh())->not->toBeNull();
});

it('convertit un particulier en entreprise sans toucher aux données directes', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);
    $client->individualDetails()->create([
        'title' => 'Mme',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    $updated = app(UpdateClient::class)->handle(clientManagementUser(), $client, [
        'type' => 'company',
        'legal_name' => 'Entreprise Convertie',
    ]);

    expect($updated->type)->toBe('company')
        ->and($updated->companyDetails->legal_name)->toBe('Entreprise Convertie')
        ->and($updated->individualDetails)->toBeNull()
        ->and($contact->fresh())->not->toBeNull()
        ->and($address->fresh())->not->toBeNull();
});

it('refuse la création et la modification sans autorisation', function (): void {
    $user = User::factory()->create();
    $client = Client::factory()->create();

    expect(fn () => app(CreateClient::class)->handle($user, [
        'type' => 'company',
        'legal_name' => 'Société Non Autorisée',
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateClient::class)->handle($user, $client, [
        'type' => 'company',
        'legal_name' => 'Modification Non Autorisée',
    ]))->toThrow(AuthorizationException::class);
});

it('ne laisse aucun client partiel lorsque la fiche entreprise est invalide', function (): void {
    $before = Client::query()->count();

    expect(fn () => app(CreateClient::class)->handle(clientManagementUser(), [
        'type' => 'company',
        'legal_name' => 'Société SIREN Invalide',
        'siren' => '123456789',
    ]))->toThrow(ValidationException::class);

    expect(Client::query()->count())->toBe($before);
});
