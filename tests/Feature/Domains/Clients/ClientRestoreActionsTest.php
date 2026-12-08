<?php

use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Actions\ArchiveClientAddress;
use App\Domains\Clients\Actions\ArchiveClientContact;
use App\Domains\Clients\Actions\ArchiveClientEstablishment;
use App\Domains\Clients\Actions\RestoreClient;
use App\Domains\Clients\Actions\RestoreClientAddress;
use App\Domains\Clients\Actions\RestoreClientContact;
use App\Domains\Clients\Actions\RestoreClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function restoreLifecycleDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function restoreLifecycleAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function restoreLifecycleWithoutArchiveAccess(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo([
        'clients.clients.restore',
        'clients.contacts.restore',
    ]);

    return $user;
}

function restoreLifecycleCompany(): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Restauration CHAN-52']);

    return $client;
}

it('refuse la restauration des quatre entités sans la permission dédiée', function (): void {
    $director = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    app(ArchiveClientContact::class)->handle($director, $contact);
    app(ArchiveClientAddress::class)->handle($director, $address);
    app(ArchiveClientEstablishment::class)->handle($director, $establishment);
    app(ArchiveClient::class)->handle($director, $client);

    $actor = restoreLifecycleAdmin();

    expect(fn () => app(RestoreClient::class)->handle($actor, $client))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(RestoreClientEstablishment::class)->handle($actor, $establishment))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(RestoreClientContact::class)->handle($actor, $contact))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(RestoreClientAddress::class)->handle($actor, $address))
        ->toThrow(AuthorizationException::class);

    expect(Client::withArchived()->find($client->id)->archived_at)->not->toBeNull()
        ->and(ClientEstablishment::withArchived()->find($establishment->id)->archived_at)->not->toBeNull()
        ->and(ClientContact::withArchived()->find($contact->id)->archived_at)->not->toBeNull()
        ->and(ClientAddress::withArchived()->find($address->id)->archived_at)->not->toBeNull();
});

it('refuse la restauration sans permission de consultation des archives', function (): void {
    $director = restoreLifecycleDirector();
    $actor = restoreLifecycleWithoutArchiveAccess();
    $client = restoreLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    app(ArchiveClientEstablishment::class)->handle($director, $establishment);
    app(ArchiveClientContact::class)->handle($director, $contact);
    app(ArchiveClientAddress::class)->handle($director, $address);

    expect(fn () => app(RestoreClientEstablishment::class)->handle($actor, $establishment))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(RestoreClientContact::class)->handle($actor, $contact))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(RestoreClientAddress::class)->handle($actor, $address))
        ->toThrow(AuthorizationException::class);

    expect(ClientEstablishment::withArchived()->find($establishment->id)->archived_at)->not->toBeNull()
        ->and(ClientContact::withArchived()->find($contact->id)->archived_at)->not->toBeNull()
        ->and(ClientAddress::withArchived()->find($address->id)->archived_at)->not->toBeNull();
});

it('refuse la restauration d’un client sans permission de consultation des archives', function (): void {
    $director = restoreLifecycleDirector();
    $actor = restoreLifecycleWithoutArchiveAccess();
    $client = restoreLifecycleCompany();

    app(ArchiveClient::class)->handle($director, $client);

    expect(fn () => app(RestoreClient::class)->handle($actor, $client))
        ->toThrow(AuthorizationException::class);

    expect(Client::withArchived()->find($client->id)->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'restored')->count())->toBe(0);
});

it('restaure un client sans restaurer automatiquement ses enfants', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    app(ArchiveClientContact::class)->handle($actor, $contact);
    app(ArchiveClientAddress::class)->handle($actor, $address);
    app(ArchiveClientEstablishment::class)->handle($actor, $establishment);
    app(ArchiveClient::class)->handle($actor, $client);

    expect(app(RestoreClient::class)->handle($actor, $client))->toBeTrue();

    expect(Client::withArchived()->find($client->id)->archived_at)->toBeNull()
        ->and(ClientEstablishment::withArchived()->find($establishment->id)->archived_at)->not->toBeNull()
        ->and(ClientContact::withArchived()->find($contact->id)->archived_at)->not->toBeNull()
        ->and(ClientAddress::withArchived()->find($address->id)->archived_at)->not->toBeNull();

    $log = ClientActivityLog::query()
        ->where('action', 'restored')
        ->where('subject_type', Client::class)
        ->sole();

    expect($log->context)->toBe(['client_id' => $client->id])
        ->and($log->actor_user_id)->toBe($actor->id);
});

it('restaure un établissement sans restaurer ses contacts et adresses', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    app(ArchiveClientContact::class)->handle($actor, $contact);
    app(ArchiveClientAddress::class)->handle($actor, $address);
    app(ArchiveClientEstablishment::class)->handle($actor, $establishment);

    expect(app(RestoreClientEstablishment::class)->handle($actor, $establishment))->toBeTrue();

    expect(ClientEstablishment::withArchived()->find($establishment->id)->archived_at)->toBeNull()
        ->and(ClientContact::withArchived()->find($contact->id)->archived_at)->not->toBeNull()
        ->and(ClientAddress::withArchived()->find($address->id)->archived_at)->not->toBeNull();
});

it('restaure les contacts et adresses et journalise leur contexte', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    app(ArchiveClientContact::class)->handle($actor, $contact);
    app(ArchiveClientAddress::class)->handle($actor, $address);

    expect(app(RestoreClientContact::class)->handle($actor, $contact))->toBeTrue()
        ->and(app(RestoreClientAddress::class)->handle($actor, $address))->toBeTrue();

    $contactLog = ClientActivityLog::query()
        ->where('action', 'restored')
        ->where('subject_type', ClientContact::class)
        ->sole();
    $addressLog = ClientActivityLog::query()
        ->where('action', 'restored')
        ->where('subject_type', ClientAddress::class)
        ->sole();

    expect($contactLog->context)->toBe([
        'client_id' => $client->id,
        'client_establishment_id' => $establishment->id,
    ])->and($addressLog->context)->toBe([
        'client_id' => $client->id,
        'client_establishment_id' => $establishment->id,
    ]);
});

it('est idempotent à la restauration sans produire un second événement', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();

    app(ArchiveClient::class)->handle($actor, $client);

    expect(app(RestoreClient::class)->handle($actor, $client))->toBeTrue()
        ->and(app(RestoreClient::class)->handle($actor, $client))->toBeFalse()
        ->and(ClientActivityLog::query()->where('action', 'restored')->count())->toBe(1);
});

it('refuse la restauration d’un enfant sous un parent archivé', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    app(ArchiveClientContact::class)->handle($actor, $contact);
    app(ArchiveClientAddress::class)->handle($actor, $address);
    app(ArchiveClientEstablishment::class)->handle($actor, $establishment);

    expect(fn () => app(RestoreClientContact::class)->handle($actor, $contact))
        ->toThrow(ValidationException::class, 'L’établissement parent est archivé : cette opération est interdite.');
    expect(fn () => app(RestoreClientAddress::class)->handle($actor, $address))
        ->toThrow(ValidationException::class, 'L’établissement parent est archivé : cette opération est interdite.');

    app(ArchiveClient::class)->handle($actor, $client);

    expect(fn () => app(RestoreClientEstablishment::class)->handle($actor, $establishment))
        ->toThrow(ValidationException::class, 'Le client parent est archivé : cette opération est interdite.');
});

it('refuse la restauration d’une fiche client fusionnée', function (): void {
    $actor = restoreLifecycleDirector();
    $source = restoreLifecycleCompany();
    $target = restoreLifecycleCompany();

    $source->forceFill([
        'merged_into_client_id' => $target->id,
        'merged_at' => now(),
    ])->save();

    expect(fn () => app(RestoreClient::class)->handle($actor, $source))
        ->toThrow(ValidationException::class, 'Une fiche client fusionnée ne peut pas être restaurée comme une fiche indépendante.');
});

it('refuse la restauration d’un contact principal en conflit', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $archivedPrimary = ClientContact::factory()->for($client)->create(['is_primary' => true]);

    app(ArchiveClientContact::class)->handle($actor, $archivedPrimary);

    ClientContact::factory()->for($client)->create(['is_primary' => true]);

    expect(fn () => app(RestoreClientContact::class)->handle($actor, $archivedPrimary))
        ->toThrow(ValidationException::class, 'Un contact principal actif existe déjà pour ce client.');

    expect(ClientContact::withArchived()->find($archivedPrimary->id)->archived_at)->not->toBeNull();
});

it('refuse la restauration d’une adresse principale en conflit', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $type = ClientAddressType::factory()->create();
    $archivedAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $archivedAddress->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    app(ArchiveClientAddress::class)->handle($actor, $archivedAddress);

    $activeAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $activeAddress->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    expect(fn () => app(RestoreClientAddress::class)->handle($actor, $archivedAddress))
        ->toThrow(ValidationException::class, 'Une adresse principale active existe déjà pour l’un des types de cette adresse.');

    expect(ClientAddress::withArchived()->find($archivedAddress->id)->archived_at)->not->toBeNull();
});

it('ignore un contact principal actif rattaché à un établissement archivé', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $archivedPrimary = ClientContact::factory()->for($client)->create(['is_primary' => true]);

    app(ArchiveClientContact::class)->handle($actor, $archivedPrimary);

    expect(ClientContact::withArchived()->findOrFail($archivedPrimary->id)->archived_at)->not->toBeNull()
        ->and(ClientContact::query()->where('is_primary', true)->count())->toBe(0);

    $establishment = ClientEstablishment::factory()->for($client)->create();
    ClientContact::factory()->forEstablishment($establishment->id)->create(['is_primary' => true]);

    app(ArchiveClientEstablishment::class)->handle($actor, $establishment);

    expect(ClientEstablishment::withArchived()->findOrFail($establishment->id)->archived_at)->not->toBeNull()
        ->and(ClientEstablishment::query()->whereKey($establishment->id)->exists())->toBeFalse();

    expect(app(RestoreClientContact::class)->handle($actor, $archivedPrimary))->toBeTrue();
});

it('bloque encore un contact principal actif rattaché à un établissement actif', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $archivedPrimary = ClientContact::factory()->for($client)->create(['is_primary' => true]);

    app(ArchiveClientContact::class)->handle($actor, $archivedPrimary);

    $establishment = ClientEstablishment::factory()->for($client)->create();
    ClientContact::factory()->forEstablishment($establishment->id)->create(['is_primary' => true]);

    expect(fn () => app(RestoreClientContact::class)->handle($actor, $archivedPrimary))
        ->toThrow(ValidationException::class, 'Un contact principal actif existe déjà pour ce client.');
});

it('ignore une adresse principale active rattachée à un établissement archivé', function (): void {
    $actor = restoreLifecycleDirector();
    $client = restoreLifecycleCompany();
    $type = ClientAddressType::factory()->create();
    $archivedPrimary = ClientAddress::factory()->create(['client_id' => $client->id]);
    $archivedPrimary->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    app(ArchiveClientAddress::class)->handle($actor, $archivedPrimary);

    $establishment = ClientEstablishment::factory()->for($client)->create();
    $addressUnderArchivedEstablishment = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    $addressUnderArchivedEstablishment->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    app(ArchiveClientEstablishment::class)->handle($actor, $establishment);

    expect(app(RestoreClientAddress::class)->handle($actor, $archivedPrimary))->toBeTrue();
});
