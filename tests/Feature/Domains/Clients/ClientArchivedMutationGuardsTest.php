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
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Illuminate\Validation\ValidationException;

function guardedLifecycleCompany(): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Guards CHAN-52']);

    return $client;
}

it('bloque toutes les écritures Eloquent sur un client archivé', function (): void {
    $client = guardedLifecycleCompany();
    $client->archive();

    expect(fn () => $client->save())->toThrow(ValidationException::class, 'Cette fiche archivée ne peut pas être modifiée.');
    expect(fn () => $client->saveQuietly())->toThrow(ValidationException::class);
    expect(fn () => $client->updateQuietly(['type' => 'individual']))->toThrow(ValidationException::class);
    expect(fn () => Client::withoutEvents(fn () => $client->save()))->toThrow(ValidationException::class);
    expect(fn () => $client->update(['type' => 'individual']))->toThrow(ValidationException::class);
});

it('bloque la création et la modification d’établissements sous un client archivé', function (): void {
    $client = guardedLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $client->archive();

    expect(fn () => $establishment->update(['name' => 'Nom interdit']))
        ->toThrow(ValidationException::class, 'Le client parent est archivé : aucune modification n’est autorisée.');

    expect(fn () => $client->establishments()->saveMany([
        new ClientEstablishment(['name' => 'Création interdite']),
    ]))->toThrow(ValidationException::class);
});

it('bloque les contacts sous un client ou un établissement archivé', function (): void {
    $client = guardedLifecycleCompany();
    $directContact = ClientContact::factory()->for($client)->create();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $establishmentContact = ClientContact::factory()->forEstablishment($establishment->id)->create();

    $client->archive();

    expect(fn () => $directContact->update(['last_name' => 'Interdit']))
        ->toThrow(ValidationException::class, 'Le client parent est archivé : aucune modification n’est autorisée.');

    $client->restoreArchived();
    $establishment->archive();

    expect(fn () => $establishmentContact->update(['last_name' => 'Interdit']))
        ->toThrow(ValidationException::class, 'L’établissement parent est archivé : aucune modification n’est autorisée.');
});

it('bloque les adresses sous un client ou un établissement archivé', function (): void {
    $client = guardedLifecycleCompany();
    $directAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $establishmentAddress = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    $client->archive();

    expect(fn () => $directAddress->update(['line_1' => 'Interdite']))
        ->toThrow(ValidationException::class, 'Le client parent est archivé : aucune modification n’est autorisée.');

    $client->restoreArchived();
    $establishment->archive();

    expect(fn () => $establishmentAddress->update(['line_1' => 'Interdite']))
        ->toThrow(ValidationException::class, 'L’établissement parent est archivé : aucune modification n’est autorisée.');
});

it('bloque les détails et les notes sous un client archivé', function (): void {
    $client = guardedLifecycleCompany();
    $companyDetails = $client->companyDetails()->firstOrFail();
    $note = ClientNote::factory()->for($client)->create();

    $individualClient = Client::factory()->create(['type' => 'individual']);
    $individualDetails = $individualClient->individualDetails()->create([
        'title' => 'M.',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
    ]);

    $client->archive();
    $individualClient->archive();

    expect(fn () => $companyDetails->update(['legal_name' => 'Interdit']))
        ->toThrow(ValidationException::class);
    expect(fn () => $individualDetails->update(['last_name' => 'Interdit']))
        ->toThrow(ValidationException::class);
    expect(fn () => $note->update(['content' => 'Interdit']))
        ->toThrow(ValidationException::class);
});

it('bloque les moyens de contact et les affectations sous un parent archivé', function (): void {
    $client = guardedLifecycleCompany();
    $contact = ClientContact::factory()->for($client)->create();
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create();
    $function = ClientContactFunction::factory()->create();
    $functionAssignment = ClientContactFunctionAssignment::factory()->create([
        'client_contact_id' => $contact->id,
        'client_contact_function_id' => $function->id,
    ]);

    $contact->archive();

    expect(fn () => $method->update(['value' => 'interdit@example.test']))
        ->toThrow(ValidationException::class, 'Le contact parent est archivé : aucune modification n’est autorisée.');
    expect(fn () => $functionAssignment->update(['is_primary' => false]))
        ->toThrow(ValidationException::class, 'Le contact parent est archivé : aucune modification n’est autorisée.');
});

it('bloque les affectations de types d’adresse sous une adresse archivée', function (): void {
    $client = guardedLifecycleCompany();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $type = ClientAddressType::factory()->create();
    $assignment = ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $address->id,
        'client_address_type_id' => $type->id,
    ]);

    $address->archive();

    expect(fn () => $assignment->update(['is_primary' => false]))
        ->toThrow(ValidationException::class, 'L’adresse parente est archivée : aucune modification n’est autorisée.');
});

it('bloque les écritures d’une fiche fusionnée et de ses enfants', function (): void {
    $source = guardedLifecycleCompany();
    $target = guardedLifecycleCompany();
    $contact = ClientContact::factory()->for($source)->create();

    $source->forceFill([
        'merged_into_client_id' => $target->id,
        'merged_at' => now(),
    ])->save();

    expect(fn () => $source->update(['type' => 'individual']))
        ->toThrow(ValidationException::class, 'Cette fiche client fusionnée ne peut pas être modifiée.');
    expect(fn () => $contact->update(['last_name' => 'Interdit']))
        ->toThrow(ValidationException::class, 'Le client parent est fusionné : aucune modification n’est autorisée.');
});

it('permet de créer les dépendances sous un client actif', function (): void {
    $client = guardedLifecycleCompany();
    $contact = ClientContact::factory()->for($client)->create();
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $type = ClientAddressType::factory()->create();
    $assignment = ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $address->id,
        'client_address_type_id' => $type->id,
    ]);
    $note = ClientNote::factory()->for($client)->create();
    $user = User::factory()->create();

    expect($contact->exists)->toBeTrue()
        ->and($method->exists)->toBeTrue()
        ->and($assignment->exists)->toBeTrue()
        ->and($note->exists)->toBeTrue()
        ->and($user->exists)->toBeTrue();
});
