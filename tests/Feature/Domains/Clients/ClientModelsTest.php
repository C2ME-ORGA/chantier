<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use Illuminate\Validation\ValidationException;
use LogicException;

it('expose les relations principales du référentiel clients', function (): void {
    $client = Client::factory()->create();
    $details = $client->companyDetails()->create(['legal_name' => 'C2ME Exemple']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    expect($client->companyDetails->is($details))->toBeTrue()
        ->and($client->establishments)->toHaveCount(1)
        ->and($establishment->contacts->first()->is($contact))->toBeTrue()
        ->and($contact->methods->first()->is($method))->toBeTrue()
        ->and($establishment->addresses->first()->is($address))->toBeTrue();
});

it('refuse un contact sans rattachement exclusif', function (): void {
    ClientContact::factory()->create(['client_id' => null, 'client_establishment_id' => null]);
})->throws(ValidationException::class);

it('refuse une adresse rattachée simultanément au client et à un établissement', function (): void {
    $establishment = ClientEstablishment::factory()->create();
    ClientAddress::factory()->create(['client_id' => $establishment->client_id, 'client_establishment_id' => $establishment->id]);
})->throws(ValidationException::class);

it('archive et restaure un client sans le supprimer', function (): void {
    $client = Client::factory()->create();

    expect($client->archive())->toBeTrue()
        ->and(Client::query()->find($client->id))->toBeNull()
        ->and(Client::onlyArchived()->find($client->id))->not->toBeNull()
        ->and($client->restoreArchived())->toBeTrue()
        ->and(Client::query()->find($client->id))->not->toBeNull();
});

it('protège les suppressions physiques des modèles archivables', function (): void {
    Client::factory()->create()->delete();
})->throws(LogicException::class);

it('refuse deux contacts principaux pour un même client', function (): void {
    $client = Client::factory()->create();
    ClientContact::factory()->create(['client_id' => $client->id, 'is_primary' => true]);
    ClientContact::factory()->create(['client_id' => $client->id, 'is_primary' => true]);
})->throws(ValidationException::class);

it('refuse deux moyens principaux de même canal et type pour un contact', function (): void {
    $contact = ClientContact::factory()->create();
    ClientContactMethod::factory()->for($contact, 'contact')->create(['channel' => 'email', 'type' => 'professional', 'is_primary' => true]);
    ClientContactMethod::factory()->for($contact, 'contact')->create(['channel' => 'email', 'type' => 'professional', 'is_primary' => true]);
})->throws(ValidationException::class);
