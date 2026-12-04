<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientCompanyDetail;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunction;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use Illuminate\Validation\ValidationException;
use LogicException;

test('refuse la modification d’un client archivé par save, update et saveQuietly', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->archive();

    $client->type = 'individual';
    expect(fn () => $client->save())->toThrow(LogicException::class);

    $client->refresh();
    expect(fn () => $client->update(['type' => 'individual']))->toThrow(LogicException::class);

    $client->refresh();
    expect(fn () => $client->saveQuietly())->toThrow(LogicException::class);

    $client->refresh();
    expect(fn () => $client->updateQuietly(['type' => 'individual']))->toThrow(LogicException::class);

    $client->refresh();
    expect(fn () => Client::withoutEvents(fn () => $client->save()))->toThrow(LogicException::class);

    expect($client->fresh()->type)->toBe('company');
});

test('refuse la modification d’un établissement sous un client archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);
    $client->archive();

    $establishment->name = 'Nouveau nom';
    expect(fn () => $establishment->save())->toThrow(ValidationException::class);

    $establishment->refresh();
    expect(fn () => $establishment->update(['name' => 'Nouveau nom']))->toThrow(ValidationException::class);

    $establishment->refresh();
    expect(fn () => $establishment->saveQuietly())->toThrow(ValidationException::class);

    $establishment->refresh();
    expect(fn () => ClientEstablishment::withoutEvents(fn () => $establishment->save()))->toThrow(ValidationException::class);

    expect($establishment->fresh()->name)->toBe('Ancien nom');
});

test('refuse la modification d’un contact sous un client ou un établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $directContact = ClientContact::factory()->for($client)->create(['last_name' => 'Direct']);
    $establishmentContact = ClientContact::factory()->forEstablishment($establishment->id)->create(['last_name' => 'Établissement']);

    $client->archive();

    expect(fn () => $directContact->update(['last_name' => 'Modifié']))->toThrow(ValidationException::class);
    expect(fn () => $establishmentContact->update(['last_name' => 'Modifié']))->toThrow(ValidationException::class);

    $client->restoreArchived();
    $establishment->archive();

    expect(fn () => $establishmentContact->update(['last_name' => 'Modifié']))->toThrow(ValidationException::class);

    expect($directContact->fresh()->last_name)->toBe('Direct')
        ->and($establishmentContact->fresh()->last_name)->toBe('Établissement');
});

test('refuse la modification d’une adresse sous un client ou un établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $directAddress = ClientAddress::factory()->create(['client_id' => $client->getKey(), 'line_1' => 'Adresse directe']);
    $establishmentAddress = ClientAddress::factory()->forEstablishment($establishment->id)->create(['line_1' => 'Adresse établissement']);

    $client->archive();

    expect(fn () => $directAddress->update(['line_1' => 'Modifiée']))->toThrow(ValidationException::class);
    expect(fn () => $establishmentAddress->saveQuietly())->toThrow(ValidationException::class);

    $client->restoreArchived();
    $establishment->archive();

    $establishmentAddress->line_1 = 'Modifiée';
    expect(fn () => $establishmentAddress->save())->toThrow(ValidationException::class);

    expect($directAddress->fresh()->line_1)->toBe('Adresse directe')
        ->and($establishmentAddress->fresh()->line_1)->toBe('Adresse établissement');
});

test('refuse la création d’une note sous un client archivé', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(fn () => ClientNote::create([
        'client_id' => $client->getKey(),
        'content' => 'Note interdite',
        'noted_at' => now(),
    ]))->toThrow(ValidationException::class);

    expect(ClientNote::query()->count())->toBe(0);
});

test('refuse la création et la modification d’un moyen de contact sous un contact archivé', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create(['channel' => 'email', 'value' => 'ancien@example.test']);
    $contact->archive();

    expect(fn () => ClientContactMethod::create([
        'client_contact_id' => $contact->getKey(),
        'channel' => 'email',
        'value' => 'nouveau@example.test',
        'is_primary' => false,
    ]))->toThrow(ValidationException::class);

    $method->value = 'modifie@example.test';
    expect(fn () => $method->save())->toThrow(ValidationException::class);

    expect($method->fresh()->value)->toBe('ancien@example.test');
});

test('refuse les affectations de types d’adresse sous une adresse archivée', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->getKey()]);
    $type = ClientAddressType::factory()->create();
    $address->archive();

    expect(fn () => ClientAddressTypeAssignment::create([
        'client_address_id' => $address->getKey(),
        'client_address_type_id' => $type->getKey(),
        'is_primary' => false,
    ]))->toThrow(ValidationException::class);
});

test('refuse les affectations de fonctions sous un contact archivé', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $function = ClientContactFunction::factory()->create();
    $contact->archive();

    expect(fn () => ClientContactFunctionAssignment::create([
        'client_contact_id' => $contact->getKey(),
        'client_contact_function_id' => $function->getKey(),
        'is_primary' => false,
    ]))->toThrow(ValidationException::class);
});

test('refuse la restauration d’un moyen de contact principal en conflit', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $archivedPrimary = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professional',
        'value' => 'principal@example.test',
        'is_primary' => true,
    ]);

    $archivedPrimary->archive();

    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professional',
        'value' => 'autre@example.test',
        'is_primary' => true,
    ]);

    expect(fn () => $archivedPrimary->restoreArchived())
        ->toThrow(ValidationException::class, 'Un seul moyen principal est autorisé par contact, canal et type ; la restauration créerait un conflit.');

    expect($archivedPrimary->fresh()->archived_at)->not->toBeNull();
});

test('refuse la modification des informations société et individuelles d’un client archivé', function (): void {
    $company = Client::factory()->create(['type' => 'company']);
    $companyDetails = $company->companyDetails()->create(['legal_name' => 'Ancienne raison sociale']);
    $company->archive();

    $companyDetails->legal_name = 'Nouvelle raison sociale';

    expect(fn () => $companyDetails->save())->toThrow(ValidationException::class)
        ->and(fn () => ClientCompanyDetail::withoutEvents(fn () => $companyDetails->save()))->toThrow(ValidationException::class);

    expect($companyDetails->fresh()->legal_name)->toBe('Ancienne raison sociale');

    $individual = Client::factory()->create(['type' => 'individual']);
    $individualDetails = $individual->individualDetails()->create(['first_name' => 'Camille', 'last_name' => 'Martin']);
    $individual->archive();

    $individualDetails->first_name = 'Alex';

    expect(fn () => $individualDetails->save())->toThrow(ValidationException::class);

    expect($individualDetails->fresh()->first_name)->toBe('Camille');
});

test('refuse la modification d’une entité archivable déjà archivée', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);
    $contact = ClientContact::factory()->for($client)->create(['last_name' => 'Ancien nom']);
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create(['channel' => 'email', 'value' => 'ancien@example.test']);
    $address = ClientAddress::factory()->create(['client_id' => $client->getKey(), 'line_1' => 'Ancienne ligne']);
    $type = ClientAddressType::factory()->create(['name' => 'Ancien type']);

    $establishment->archive();
    $method->archive();
    $contact->archive();
    $address->archive();
    $type->archive();

    $establishment->name = 'Nouveau nom';
    $contact->last_name = 'Nouveau nom';
    $method->value = 'nouveau@example.test';
    $address->line_1 = 'Nouvelle ligne';
    $type->name = 'Nouveau type';

    expect(fn () => $establishment->save())->toThrow(LogicException::class)
        ->and(fn () => $contact->saveQuietly())->toThrow(LogicException::class)
        ->and(fn () => $method->save())->toThrow(LogicException::class)
        ->and(fn () => $address->update(['line_1' => 'Nouvelle ligne']))->toThrow(LogicException::class)
        ->and(fn () => $type->save())->toThrow(LogicException::class);

    expect($establishment->fresh()->name)->toBe('Ancien nom')
        ->and($contact->fresh()->last_name)->toBe('Ancien nom')
        ->and($method->fresh()->value)->toBe('ancien@example.test')
        ->and($address->fresh()->line_1)->toBe('Ancienne ligne')
        ->and($type->fresh()->name)->toBe('Ancien type');
});

test('refuse saveMany et la modification d’une note sous un client archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);
    $note = $client->notes()->create(['content' => 'Ancienne note', 'noted_at' => now()]);
    $client->archive();

    $establishment->name = 'Nouveau nom';
    expect(fn () => $client->establishments()->saveMany([$establishment]))->toThrow(ValidationException::class);

    $note->content = 'Nouvelle note';
    expect(fn () => $note->saveQuietly())->toThrow(ValidationException::class);

    expect($establishment->fresh()->name)->toBe('Ancien nom')
        ->and($note->fresh()->content)->toBe('Ancienne note');
});
