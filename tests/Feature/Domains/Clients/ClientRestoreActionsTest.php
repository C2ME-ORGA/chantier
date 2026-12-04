<?php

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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientRestoreDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

test('restaure un client avec permission et journalise l’opération sans restaurer ses enfants', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client à restaurer']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    $contact->archive();
    $address->archive();
    $establishment->archive();
    $client->archive();

    $actor = clientRestoreDirector();
    $restored = app(RestoreClient::class)->handle($actor, $client);

    expect($restored->archived_at)->toBeNull()
        ->and($establishment->fresh()->archived_at)->not->toBeNull()
        ->and($contact->fresh()->archived_at)->not->toBeNull()
        ->and($address->fresh()->archived_at)->not->toBeNull();

    $log = ClientActivityLog::query()->sole();

    expect($log->subject_type)->toBe(Client::class)
        ->and($log->subject_id)->toBe($client->getKey())
        ->and($log->action)->toBe('restored')
        ->and($log->actor_user_id)->toBe($actor->getKey());
});

test('restaure un établissement, un contact et une adresse avec journalisation', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client enfants']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    $contact->archive();
    $address->archive();
    $establishment->archive();

    $actor = clientRestoreDirector();
    $restoredEstablishment = app(RestoreClientEstablishment::class)->handle($actor, $client, $establishment->getKey());
    $restoredContact = app(RestoreClientContact::class)->handle($actor, $client, $contact->getKey());
    $restoredAddress = app(RestoreClientAddress::class)->handle($actor, $client, $address->getKey());

    expect($restoredEstablishment->archived_at)->toBeNull()
        ->and($restoredContact->archived_at)->toBeNull()
        ->and($restoredAddress->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'restored')->count())->toBe(3);
});

test('refuse la restauration d’un enfant dont le client est archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client archivé']);
    $establishment = ClientEstablishment::factory()->for($client)->create();

    $establishment->archive();
    $client->archive();

    expect(fn () => app(RestoreClientEstablishment::class)->handle(clientRestoreDirector(), $client, $establishment->getKey()))
        ->toThrow(ValidationException::class);

    expect($establishment->fresh()->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

test('refuse la restauration d’un contact ou d’une adresse dont l’établissement est archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client établissement archivé']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    $contact->archive();
    $address->archive();
    $establishment->archive();

    expect(fn () => app(RestoreClientContact::class)->handle(clientRestoreDirector(), $client, $contact->getKey()))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(RestoreClientAddress::class)->handle(clientRestoreDirector(), $client, $address->getKey()))
        ->toThrow(ValidationException::class);

    expect($contact->fresh()->archived_at)->not->toBeNull()
        ->and($address->fresh()->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

test('refuse la restauration d’un contact ou d’une adresse directe sous un client archivé', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->getKey()]);

    $contact->archive();
    $address->archive();
    $client->archive();

    expect(fn () => app(RestoreClientContact::class)->handle(clientRestoreDirector(), $client, $contact->getKey()))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(RestoreClientAddress::class)->handle(clientRestoreDirector(), $client, $address->getKey()))
        ->toThrow(ValidationException::class);

    expect($contact->fresh()->archived_at)->not->toBeNull()
        ->and($address->fresh()->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

test('refuse la restauration d’une fiche client fusionnée', function (): void {
    $client = Client::factory()->create();
    $target = Client::factory()->create();

    DB::table('clients')->where('id', $client->getKey())->update([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
        'archived_at' => now(),
    ]);

    expect(fn () => app(RestoreClient::class)->handle(clientRestoreDirector(), $client->fresh()))
        ->toThrow(ValidationException::class);

    expect(ClientActivityLog::query()->count())->toBe(0);
});

test('refuse la restauration d’un contact principal en conflit', function (): void {
    $client = Client::factory()->create();
    $archivedPrimary = ClientContact::factory()->for($client)->create(['is_primary' => true]);
    $archivedPrimary->archive();

    ClientContact::factory()->for($client)->create(['is_primary' => true]);

    expect(fn () => app(RestoreClientContact::class)->handle(clientRestoreDirector(), $client, $archivedPrimary->getKey()))
        ->toThrow(ValidationException::class, 'Un seul contact principal est autorisé par client ; la restauration créerait un conflit.');

    expect($archivedPrimary->fresh()->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

test('refuse la restauration d’une adresse principale en conflit', function (): void {
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create();
    $archivedAddress = ClientAddress::factory()->create(['client_id' => $client->getKey()]);
    $archivedAddress->types()->attach($type->getKey(), ['is_primary' => true]);
    $archivedAddress->archive();

    $activeAddress = ClientAddress::factory()->create(['client_id' => $client->getKey()]);
    $activeAddress->types()->attach($type->getKey(), ['is_primary' => true]);

    expect(fn () => app(RestoreClientAddress::class)->handle(clientRestoreDirector(), $client, $archivedAddress->getKey()))
        ->toThrow(ValidationException::class, 'Une seule adresse principale est autorisée par type et propriétaire ; la restauration créerait un conflit.');

    expect($archivedAddress->fresh()->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

test('refuse la restauration sans permission', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    $contact->archive();
    $address->archive();
    $establishment->archive();
    $client->archive();

    $user = User::factory()->create();
    $user->assignRole('ADM');

    expect(fn () => app(RestoreClient::class)->handle($user, $client))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(RestoreClientEstablishment::class)->handle($user, $client, $establishment->getKey()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(RestoreClientContact::class)->handle($user, $client, $contact->getKey()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(RestoreClientAddress::class)->handle($user, $client, $address->getKey()))
        ->toThrow(AuthorizationException::class);

    expect($client->fresh()->archived_at)->not->toBeNull()
        ->and($establishment->fresh()->archived_at)->not->toBeNull()
        ->and($contact->fresh()->archived_at)->not->toBeNull()
        ->and($address->fresh()->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

test('la restauration d’une entité active est idempotente sans journal', function (): void {
    $client = Client::factory()->create();

    $restored = app(RestoreClient::class)->handle(clientRestoreDirector(), $client);

    expect($restored->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});
