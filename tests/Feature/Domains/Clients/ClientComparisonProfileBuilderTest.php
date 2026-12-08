<?php

use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientComparisonProfileBuilder;
use Illuminate\Support\Facades\DB;

it('construit le profil complet d’une société avec ses relations', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => '  École  de l’Été & Fils SARL ',
        'trade_name' => '  C2ME  BTP ',
        'siren' => '732 829 320',
        'vat_number' => 'fr44 732.829.320',
        'legal_form' => 'SARL',
        'website' => 'https://example.test',
    ]);

    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Agence de l’Ouest',
        'siret' => '732 829 320 00074',
    ]);
    $secondEstablishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Siège social',
        'siret' => null,
    ]);

    $directAddress = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'client_establishment_id' => null,
        'line_1' => ' 12   Rue de l’Église ',
        'postal_code' => ' 75 001 ',
        'city' => 'Saint-Étienne',
        'country_code' => 'fr',
        'country' => 'France',
    ]);
    $establishmentAddress = ClientAddress::factory()->forEstablishment($establishment->id)->create([
        'line_1' => '10 Av. de la République',
        'postal_code' => '69001',
        'city' => 'Lyon',
        'country_code' => 'FR',
        'country' => 'France',
    ]);

    $directContact = ClientContact::factory()->for($client)->create([
        'first_name' => 'Élodie',
        'last_name' => 'Martin',
    ]);
    $establishmentContact = ClientContact::factory()->forEstablishment($establishment->id)->create([
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
    ]);

    $legacyEmailId = DB::table('client_contact_methods')->insertGetId([
        'client_contact_id' => $directContact->id,
        'channel' => 'email',
        'type' => 'professional',
        'value' => ' Contact@C2ME.FR ',
        'is_primary' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $secondEmail = ClientContactMethod::factory()->for($directContact, 'contact')->create([
        'channel' => 'email',
        'type' => 'other',
        'value' => 'second@c2me.fr',
    ]);
    $legacyPhoneId = DB::table('client_contact_methods')->insertGetId([
        'client_contact_id' => $directContact->id,
        'channel' => 'phone',
        'type' => 'mobile',
        'value' => '02 51 00 12 34',
        'is_primary' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $establishmentPhone = ClientContactMethod::factory()->for($establishmentContact, 'contact')->create([
        'channel' => 'phone',
        'type' => 'professional',
        'value' => '+33 2 40 00 00 00',
    ]);

    $profile = app(ClientComparisonProfileBuilder::class)->build($client);

    expect($profile->clientId)->toBe($client->id)
        ->and($profile->clientType)->toBe('company')
        ->and($profile->reference)->toBe($client->reference)
        ->and($profile->archived)->toBeFalse()
        ->and($profile->merged)->toBeFalse()
        ->and($profile->mergedIntoClientId)->toBeNull()
        ->and($profile->isCompany())->toBeTrue()
        ->and($profile->isIndividual())->toBeFalse()
        ->and($profile->legalName)->toBe('  École  de l’Été & Fils SARL ')
        ->and($profile->legalNameNormalized)->toBe('ecole de l ete et fils sarl')
        ->and($profile->legalNameWithoutLegalForm)->toBe('ecole de l ete et fils')
        ->and($profile->tradeName)->toBe('  C2ME  BTP ')
        ->and($profile->tradeNameNormalized)->toBe('c2me btp')
        ->and($profile->legalForm)->toBe('SARL')
        ->and($profile->siren)->toBe('732829320')
        ->and($profile->normalizedSiren)->toBe('732829320')
        ->and($profile->vatNumber)->toBe('FR44732829320')
        ->and($profile->normalizedVatNumber)->toBe('FR44732829320')
        ->and($profile->website)->toBe('https://example.test')
        ->and($profile->firstName)->toBeNull()
        ->and($profile->lastName)->toBeNull();

    expect($profile->establishments)->toHaveCount(2);

    $establishmentData = collect($profile->establishments)->firstWhere('establishmentId', $establishment->id);
    $secondEstablishmentData = collect($profile->establishments)->firstWhere('establishmentId', $secondEstablishment->id);

    expect($establishmentData->name)->toBe('Agence de l’Ouest')
        ->and($establishmentData->normalizedName)->toBe('agence de l ouest')
        ->and($establishmentData->siret)->toBe('73282932000074')
        ->and($establishmentData->normalizedSiret)->toBe('73282932000074')
        ->and($secondEstablishmentData->normalizedName)->toBe('siege social')
        ->and($secondEstablishmentData->siret)->toBeNull()
        ->and($secondEstablishmentData->normalizedSiret)->toBeNull();

    expect($profile->addresses)->toHaveCount(2);

    $directAddressData = collect($profile->addresses)->firstWhere('addressId', $directAddress->id);
    $establishmentAddressData = collect($profile->addresses)->firstWhere('addressId', $establishmentAddress->id);

    expect($directAddressData->line1)->toBe(' 12   Rue de l’Église ')
        ->and($directAddressData->line1Normalized)->toBe('12 rue de l eglise')
        ->and($directAddressData->postalCode)->toBe(' 75 001 ')
        ->and($directAddressData->postalCodeNormalized)->toBe('75001')
        ->and($directAddressData->city)->toBe('Saint-Étienne')
        ->and($directAddressData->cityNormalized)->toBe('saint etienne')
        ->and($directAddressData->countryCode)->toBe('fr')
        ->and($directAddressData->countryCodeNormalized)->toBe('FR')
        ->and($directAddressData->country)->toBe('France')
        ->and($directAddressData->countryNormalized)->toBe('france')
        ->and($directAddressData->ownerType)->toBe('client')
        ->and($directAddressData->ownerId)->toBe($client->id)
        ->and($establishmentAddressData->line1Normalized)->toBe('10 av de la republique')
        ->and($establishmentAddressData->postalCodeNormalized)->toBe('69001')
        ->and($establishmentAddressData->cityNormalized)->toBe('lyon')
        ->and($establishmentAddressData->ownerType)->toBe('establishment')
        ->and($establishmentAddressData->ownerId)->toBe($establishment->id);

    expect($profile->contacts)->toHaveCount(2);

    $directContactData = collect($profile->contacts)->firstWhere('contactId', $directContact->id);
    $establishmentContactData = collect($profile->contacts)->firstWhere('contactId', $establishmentContact->id);
    $directMethods = collect($directContactData->methods)->keyBy('contactMethodId');

    expect($directContactData->firstName)->toBe('Élodie')
        ->and($directContactData->lastName)->toBe('Martin')
        ->and($directContactData->normalizedFullName)->toBe('elodie martin')
        ->and($directContactData->ownerType)->toBe('client')
        ->and($directContactData->ownerId)->toBe($client->id)
        ->and($directContactData->emails())->toContain('contact@c2me.fr')
        ->and($directContactData->emails())->toContain('second@c2me.fr')
        ->and($directContactData->phones())->toContain('+33251001234')
        ->and($directMethods[$legacyEmailId]->channel)->toBe('email')
        ->and($directMethods[$legacyEmailId]->type)->toBe('professional')
        ->and($directMethods[$legacyEmailId]->value)->toBe(' Contact@C2ME.FR ')
        ->and($directMethods[$legacyEmailId]->normalizedValue)->toBe('contact@c2me.fr')
        ->and($directMethods[$secondEmail->id]->normalizedValue)->toBe('second@c2me.fr')
        ->and($directMethods[$legacyPhoneId]->channel)->toBe('phone')
        ->and($directMethods[$legacyPhoneId]->value)->toBe('02 51 00 12 34')
        ->and($directMethods[$legacyPhoneId]->normalizedValue)->toBe('+33251001234')
        ->and($establishmentContactData->normalizedFullName)->toBe('jean dupont')
        ->and($establishmentContactData->ownerType)->toBe('establishment')
        ->and($establishmentContactData->ownerId)->toBe($establishment->id)
        ->and($establishmentContactData->phones())->toContain('+33240000000')
        ->and(collect($establishmentContactData->methods)->firstWhere('contactMethodId', $establishmentPhone->id)->value)
        ->toBe('+33240000000');

    expect(DB::table('client_contact_methods')->where('id', $legacyEmailId)->value('value'))
        ->toBe(' Contact@C2ME.FR ')
        ->and(DB::table('client_addresses')->where('id', $directAddress->id)->value('line_1'))
        ->toBe(' 12   Rue de l’Église ');
});

it('construit le profil d’un particulier sans données société', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);
    $client->individualDetails()->create([
        'title' => 'Mme',
        'first_name' => 'Élodie',
        'last_name' => 'Dupont',
    ]);

    $profile = app(ClientComparisonProfileBuilder::class)->build($client);

    expect($profile->isIndividual())->toBeTrue()
        ->and($profile->isCompany())->toBeFalse()
        ->and($profile->legalName)->toBeNull()
        ->and($profile->siren)->toBeNull()
        ->and($profile->normalizedSiren)->toBeNull()
        ->and($profile->firstName)->toBe('Élodie')
        ->and($profile->firstNameNormalized)->toBe('elodie')
        ->and($profile->lastName)->toBe('Dupont')
        ->and($profile->lastNameNormalized)->toBe('dupont')
        ->and($profile->establishments)->toBe([])
        ->and($profile->addresses)->toBe([])
        ->and($profile->contacts)->toBe([]);
});

it('expose un SIREN normalisé nul et aucun conflit lorsque le SIREN est absent', function (): void {
    $first = Client::factory()->create(['type' => 'company']);
    $first->companyDetails()->create(['legal_name' => 'Sans SIREN A']);
    $second = Client::factory()->create(['type' => 'company']);
    $second->companyDetails()->create(['legal_name' => 'Sans SIREN B']);

    $builder = app(ClientComparisonProfileBuilder::class);
    $firstProfile = $builder->build($first);
    $secondProfile = $builder->build($second);

    expect($firstProfile->normalizedSiren)->toBeNull()
        ->and($firstProfile->hasConflictingSirenWith($secondProfile))->toBeFalse()
        ->and($firstProfile->hasSameClientTypeAs($secondProfile))->toBeTrue();
});

it('distingue les types et signale deux SIREN différents sans décider d’une fusion', function (): void {
    $first = Client::factory()->create(['type' => 'company']);
    $first->companyDetails()->create(['legal_name' => 'Entreprise A', 'siren' => '732829320']);
    $second = Client::factory()->create(['type' => 'company']);
    $second->companyDetails()->create(['legal_name' => 'Entreprise B', 'siren' => '123456782']);
    $individual = Client::factory()->create(['type' => 'individual']);
    $individual->individualDetails()->create([
        'first_name' => 'Élodie',
        'last_name' => 'Martin',
    ]);

    $builder = app(ClientComparisonProfileBuilder::class);
    $firstProfile = $builder->build($first);
    $secondProfile = $builder->build($second);
    $individualProfile = $builder->build($individual);

    expect($firstProfile->hasSameClientTypeAs($secondProfile))->toBeTrue()
        ->and($firstProfile->hasConflictingSirenWith($secondProfile))->toBeTrue()
        ->and($firstProfile->hasConflictingSirenWith($individualProfile))->toBeFalse()
        ->and($firstProfile->hasSameClientTypeAs($individualProfile))->toBeFalse();
});

it('exclut les enfants archivés en mode actif et les inclut en mode archives', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Archivage CHAN-52']);

    $activeEstablishment = ClientEstablishment::factory()->for($client)->create();
    $activeContact = ClientContact::factory()->forEstablishment($activeEstablishment->id)->create();
    $activeMethod = ClientContactMethod::factory()->for($activeContact, 'contact')->create([
        'channel' => 'email',
        'value' => 'active@example.test',
    ]);
    $archivedMethodOnActiveContact = ClientContactMethod::factory()->for($activeContact, 'contact')->create([
        'channel' => 'email',
        'value' => 'archive@example.test',
    ]);
    $archivedMethodOnActiveContact->archive();
    $activeAddress = ClientAddress::factory()->forEstablishment($activeEstablishment->id)->create();

    $archivedEstablishment = ClientEstablishment::factory()->for($client)->create();
    $archivedContact = ClientContact::factory()->forEstablishment($archivedEstablishment->id)->create();
    $archivedContactMethod = ClientContactMethod::factory()->for($archivedContact, 'contact')->create([
        'channel' => 'phone',
        'value' => '+33240000000',
    ]);
    $archivedContactMethod->archive();
    $archivedContact->archive();
    $archivedAddress = ClientAddress::factory()->forEstablishment($archivedEstablishment->id)->create();
    $archivedAddress->archive();
    $archivedEstablishment->archive();

    $builder = app(ClientComparisonProfileBuilder::class);
    $activeProfile = $builder->build($client);
    $archivesProfile = $builder->build($client, ClientComparisonMode::Archives);

    expect($activeProfile->establishments)->toHaveCount(1)
        ->and($activeProfile->addresses)->toHaveCount(1)
        ->and($activeProfile->contacts)->toHaveCount(1)
        ->and($activeProfile->contacts[0]->methods)->toHaveCount(1)
        ->and($activeProfile->contacts[0]->methods[0]->contactMethodId)->toBe($activeMethod->id);

    expect($archivesProfile->establishments)->toHaveCount(2)
        ->and($archivesProfile->addresses)->toHaveCount(2)
        ->and($archivesProfile->contacts)->toHaveCount(2)
        ->and(collect($archivesProfile->addresses)->pluck('addressId')->all())
        ->toContain($activeAddress->id, $archivedAddress->id)
        ->and(collect($archivesProfile->contacts)->pluck('contactId')->all())
        ->toContain($activeContact->id, $archivedContact->id);

    $archivedContactData = collect($archivesProfile->contacts)->firstWhere('contactId', $archivedContact->id);

    expect(collect($archivesProfile->contacts)->firstWhere('contactId', $activeContact->id)->methods)
        ->toHaveCount(2)
        ->and($archivedContactData->methods)->toHaveCount(1)
        ->and($archivedContactData->methods[0]->contactMethodId)->toBe($archivedContactMethod->id)
        ->and($archivedContactData->methods[0]->normalizedValue)->toBe('+33240000000');
});

it('refuse un client archivé en mode actif et l’accepte en mode archives', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Archivé CHAN-52']);
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $client->archive();

    $builder = app(ClientComparisonProfileBuilder::class);

    expect(fn () => $builder->build($client))
        ->toThrow(InvalidArgumentException::class, 'Un client archivé ne peut pas être comparé en mode actif.');

    $profile = $builder->build($client, ClientComparisonMode::Archives);

    expect($profile->archived)->toBeTrue()
        ->and($profile->isArchived())->toBeTrue()
        ->and($profile->contacts)->toHaveCount(1)
        ->and($profile->contacts[0]->contactId)->toBe($contact->id)
        ->and($profile->addresses)->toHaveCount(1)
        ->and($profile->addresses[0]->addressId)->toBe($address->id);
});

it('refuse les clients fusionnés dans les deux modes', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Fusionné CHAN-52']);
    $target = Client::factory()->create();
    $client->forceFill([
        'merged_into_client_id' => $target->id,
        'merged_at' => now(),
    ])->save();

    $builder = app(ClientComparisonProfileBuilder::class);

    expect(fn () => $builder->build($client))
        ->toThrow(InvalidArgumentException::class, 'Un client fusionné ne peut pas être comparé.');
    expect(fn () => $builder->build($client, ClientComparisonMode::Archives))
        ->toThrow(InvalidArgumentException::class, 'Un client fusionné ne peut pas être comparé.');
});
