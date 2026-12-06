<?php

use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Actions\ArchiveClientAddress;
use App\Domains\Clients\Actions\ArchiveClientContact;
use App\Domains\Clients\Actions\ArchiveClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use RuntimeException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function archiveLifecycleDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function archiveLifecycleAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function archiveLifecycleCompany(): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Archive CHAN-52']);

    return $client;
}

it('refuse l’archivage des quatre entités sans la permission dédiée', function (): void {
    $client = archiveLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $actor = archiveLifecycleAdmin();

    expect(fn () => app(ArchiveClient::class)->handle($actor, $client))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(ArchiveClientEstablishment::class)->handle($actor, $establishment))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(ArchiveClientContact::class)->handle($actor, $contact))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(ArchiveClientAddress::class)->handle($actor, $address))
        ->toThrow(AuthorizationException::class);

    expect(Client::query()->find($client->id))->not->toBeNull()
        ->and(ClientEstablishment::query()->find($establishment->id))->not->toBeNull()
        ->and(ClientContact::query()->find($contact->id))->not->toBeNull()
        ->and(ClientAddress::query()->find($address->id))->not->toBeNull();
});

it('archive un client sans archiver en cascade ses enfants et journalise l’action', function (): void {
    $actor = archiveLifecycleDirector();
    $client = archiveLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    expect(app(ArchiveClient::class)->handle($actor, $client))->toBeTrue();

    expect(Client::withArchived()->find($client->id)->archived_at)->not->toBeNull()
        ->and(ClientEstablishment::withArchived()->find($establishment->id)->archived_at)->toBeNull()
        ->and(ClientContact::withArchived()->find($contact->id)->archived_at)->toBeNull()
        ->and(ClientAddress::withArchived()->find($address->id)->archived_at)->toBeNull();

    $log = ClientActivityLog::query()->sole();

    expect($log->subject_type)->toBe(Client::class)
        ->and($log->subject_id)->toBe($client->id)
        ->and($log->action)->toBe('archived')
        ->and($log->actor_user_id)->toBe($actor->id)
        ->and($log->context)->toBe(['client_id' => $client->id])
        ->and($log->occurred_at)->not->toBeNull();
});

it('archive un établissement sans archiver ses contacts et adresses', function (): void {
    $actor = archiveLifecycleDirector();
    $client = archiveLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    expect(app(ArchiveClientEstablishment::class)->handle($actor, $establishment))->toBeTrue();

    expect(ClientEstablishment::withArchived()->find($establishment->id)->archived_at)->not->toBeNull()
        ->and(ClientContact::withArchived()->find($contact->id)->archived_at)->toBeNull()
        ->and(ClientAddress::withArchived()->find($address->id)->archived_at)->toBeNull();

    $log = ClientActivityLog::query()->sole();

    expect($log->subject_type)->toBe(ClientEstablishment::class)
        ->and($log->subject_id)->toBe($establishment->id)
        ->and($log->action)->toBe('archived')
        ->and($log->context)->toBe([
            'client_id' => $client->id,
            'client_establishment_id' => $establishment->id,
        ]);
});

it('archive un contact et une adresse avec le contexte de leur établissement', function (): void {
    $actor = archiveLifecycleDirector();
    $client = archiveLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();

    expect(app(ArchiveClientContact::class)->handle($actor, $contact))->toBeTrue()
        ->and(app(ArchiveClientAddress::class)->handle($actor, $address))->toBeTrue();

    $contactLog = ClientActivityLog::query()
        ->where('subject_type', ClientContact::class)
        ->where('subject_id', $contact->id)
        ->sole();
    $addressLog = ClientActivityLog::query()
        ->where('subject_type', ClientAddress::class)
        ->where('subject_id', $address->id)
        ->sole();

    expect($contactLog->context)->toBe([
        'client_id' => $client->id,
        'client_establishment_id' => $establishment->id,
    ])->and($addressLog->context)->toBe([
        'client_id' => $client->id,
        'client_establishment_id' => $establishment->id,
    ]);
});

it('est idempotent à l’archivage sans produire un second événement', function (): void {
    $actor = archiveLifecycleDirector();
    $client = archiveLifecycleCompany();

    expect(app(ArchiveClient::class)->handle($actor, $client))->toBeTrue()
        ->and(app(ArchiveClient::class)->handle($actor, $client))->toBeFalse()
        ->and(ClientActivityLog::query()->where('action', 'archived')->count())->toBe(1);
});

it('refuse l’archivage d’une fiche fusionnée', function (): void {
    $actor = archiveLifecycleDirector();
    $source = archiveLifecycleCompany();
    $target = archiveLifecycleCompany();

    $source->forceFill([
        'merged_into_client_id' => $target->id,
        'merged_at' => now(),
    ])->save();

    expect(fn () => app(ArchiveClient::class)->handle($actor, $source))
        ->toThrow(ValidationException::class, 'Une fiche client fusionnée ne peut pas être archivée.');

    expect(Client::withArchived()->find($source->id)->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse l’archivage d’un enfant sous un parent archivé', function (): void {
    $actor = archiveLifecycleDirector();
    $client = archiveLifecycleCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();

    app(ArchiveClientEstablishment::class)->handle($actor, $establishment);
    app(ArchiveClient::class)->handle($actor, $client);

    expect(fn () => app(ArchiveClientContact::class)->handle($actor, $contact))
        ->toThrow(ValidationException::class, 'Le client parent est archivé : cette opération est interdite.');
});

it('annule la modification et le journal si la journalisation échoue', function (): void {
    $actor = archiveLifecycleDirector();
    $client = archiveLifecycleCompany();
    $eventName = 'eloquent.creating: '.ClientActivityLog::class;

    Event::listen($eventName, static function (): void {
        throw new RuntimeException('Échec simulé de journalisation.');
    });

    try {
        expect(fn () => app(ArchiveClient::class)->handle($actor, $client))
            ->toThrow(RuntimeException::class, 'Échec simulé de journalisation.');
    } finally {
        Event::forget($eventName);
    }

    expect(Client::withArchived()->find($client->id)->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});
