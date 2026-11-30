<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunction;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use Database\Seeders\ClientsDemoSeeder;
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

it('refuse un contact principal dont l’établissement est introuvable', function (): void {
    ClientContact::factory()->forEstablishment(999999)->create(['is_primary' => true]);
})->throws(ValidationException::class, 'L’établissement de rattachement du contact est introuvable.');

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

it('autorise une adresse principale distincte pour le client et chacun de ses établissements', function (): void {
    $client = Client::factory()->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $type = ClientAddressType::factory()->create();

    $clientAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $establishmentAddress = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    ClientAddressTypeAssignment::create([
        'client_address_id' => $clientAddress->id,
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    ClientAddressTypeAssignment::create([
        'client_address_id' => $establishmentAddress->id,
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    expect($clientAddress->fresh()->typeAssignments)->toHaveCount(1)
        ->and($establishmentAddress->fresh()->typeAssignments)->toHaveCount(1);
});

it('autorise une fonction principale identique sur deux établissements distincts', function (): void {
    $client = Client::factory()->create();
    $firstEstablishment = ClientEstablishment::factory()->for($client)->create();
    $secondEstablishment = ClientEstablishment::factory()->for($client)->create();
    $function = ClientContactFunction::factory()->create();
    $firstContact = ClientContact::factory()->forEstablishment($firstEstablishment->id)->create();
    $secondContact = ClientContact::factory()->forEstablishment($secondEstablishment->id)->create();

    ClientContactFunctionAssignment::create([
        'client_contact_id' => $firstContact->id,
        'client_contact_function_id' => $function->id,
        'is_primary' => true,
    ]);

    ClientContactFunctionAssignment::create([
        'client_contact_id' => $secondContact->id,
        'client_contact_function_id' => $function->id,
        'is_primary' => true,
    ]);

    expect($firstContact->fresh()->functionAssignments)->toHaveCount(1)
        ->and($secondContact->fresh()->functionAssignments)->toHaveCount(1);
});

it('refuse deux contacts privilégiés pour la même fonction et le même établissement', function (): void {
    $establishment = ClientEstablishment::factory()->create();
    $function = ClientContactFunction::factory()->create();
    $firstContact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $secondContact = ClientContact::factory()->forEstablishment($establishment->id)->create();

    ClientContactFunctionAssignment::create([
        'client_contact_id' => $firstContact->id,
        'client_contact_function_id' => $function->id,
        'is_primary' => true,
    ]);

    ClientContactFunctionAssignment::create([
        'client_contact_id' => $secondContact->id,
        'client_contact_function_id' => $function->id,
        'is_primary' => true,
    ]);
})->throws(ValidationException::class, 'Un seul contact privilégié est autorisé par fonction et par établissement.');

it('rend le seeder de démonstration répétable sans dupliquer les clients', function (): void {
    $seeder = app(ClientsDemoSeeder::class);

    $seeder->run();
    $seeder->run();

    expect(Client::withArchived()->whereIn('reference', [
        'DEMO-CLIENT-001',
        'DEMO-CLIENT-002',
        'DEMO-CLIENT-003',
    ])->count())->toBe(3);
});

it('refuse le seeder de démonstration en production', function (): void {
    $originalEnvironment = app()->environment();

    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect(fn () => app(ClientsDemoSeeder::class)->run())
            ->toThrow(LogicException::class, 'ClientsDemoSeeder is disabled in production.');
    } finally {
        app()->detectEnvironment(fn (): string => $originalEnvironment);
    }
});

it('permet de créer les associations contact/fonction avec leur factory et de naviguer dans les deux sens', function (): void {
    $contact = ClientContact::factory()->create();
    $function = ClientContactFunction::factory()->create();

    $assignment = ClientContactFunctionAssignment::factory()->create([
        'client_contact_id' => $contact->id,
        'client_contact_function_id' => $function->id,
    ]);

    expect($assignment->contact->is($contact))->toBeTrue()
        ->and($assignment->contactFunction->is($function))->toBeTrue()
        ->and($contact->fresh()->functionAssignments->first()->is($assignment))->toBeTrue()
        ->and($function->fresh()->assignments->first()->is($assignment))->toBeTrue();
});

it('permet de créer les associations adresse/usage avec leur factory et de naviguer dans les deux sens', function (): void {
    $address = ClientAddress::factory()->create();
    $type = ClientAddressType::factory()->create();

    $assignment = ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $address->id,
        'client_address_type_id' => $type->id,
    ]);

    expect($assignment->address->is($address))->toBeTrue()
        ->and($assignment->addressType->is($type))->toBeTrue()
        ->and($address->fresh()->typeAssignments->first()->is($assignment))->toBeTrue()
        ->and($type->fresh()->assignments->first()->is($assignment))->toBeTrue();
});
