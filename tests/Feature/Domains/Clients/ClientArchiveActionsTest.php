<?php

use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Actions\ArchiveClientAddress;
use App\Domains\Clients\Actions\ArchiveClientContact;
use App\Domains\Clients\Actions\ArchiveClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientArchiveDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

test('archive un client avec permission et journalise l’opération', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client à archiver']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create(['channel' => 'email', 'value' => 'contact@example.test']);
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    $note = $client->notes()->create(['content' => 'Note conservée', 'noted_at' => now()]);
    $actor = clientArchiveDirector();

    $archived = app(ArchiveClient::class)->handle($actor, $client);

    expect($archived->archived_at)->not->toBeNull()
        ->and(Client::query()->find($client->getKey()))->toBeNull()
        ->and(Client::withArchived()->find($client->getKey()))->not->toBeNull()
        ->and($establishment->fresh()->archived_at)->toBeNull()
        ->and($contact->fresh()->archived_at)->toBeNull()
        ->and($method->fresh()->archived_at)->toBeNull()
        ->and($address->fresh()->archived_at)->toBeNull()
        ->and(ClientNote::query()->find($note->getKey()))->not->toBeNull();

    $log = ClientActivityLog::query()->sole();

    expect($log->subject_type)->toBe(Client::class)
        ->and($log->subject_id)->toBe($client->getKey())
        ->and($log->action)->toBe('archived')
        ->and($log->actor_user_id)->toBe($actor->getKey())
        ->and($log->context)->toBeNull();
});

test('archive un établissement sans archiver automatiquement ses enfants', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client établissement']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    $actor = clientArchiveDirector();

    $archived = app(ArchiveClientEstablishment::class)->handle($actor, $client, $establishment->getKey());

    expect($archived->archived_at)->not->toBeNull()
        ->and($contact->fresh()->archived_at)->toBeNull()
        ->and($address->fresh()->archived_at)->toBeNull()
        ->and($establishment->fresh()->archived_at)->not->toBeNull();

    $log = ClientActivityLog::query()->sole();

    expect($log->subject_type)->toBe(ClientEstablishment::class)
        ->and($log->subject_id)->toBe($establishment->getKey())
        ->and($log->action)->toBe('archived')
        ->and($log->context)->toBe(['client_id' => $client->getKey()]);
});

test('archive un contact et une adresse avec les permissions prévues', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => 'Client contact adresse']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    $actor = clientArchiveDirector();

    $archivedContact = app(ArchiveClientContact::class)->handle($actor, $client, $contact->getKey());
    $archivedAddress = app(ArchiveClientAddress::class)->handle($actor, $client, $address->getKey());

    expect($archivedContact->archived_at)->not->toBeNull()
        ->and($archivedAddress->archived_at)->not->toBeNull();

    $logs = ClientActivityLog::query()->orderBy('id')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs[0]->subject_type)->toBe(ClientContact::class)
        ->and($logs[0]->action)->toBe('archived')
        ->and($logs[0]->context)->toBe([
            'client_id' => $client->getKey(),
            'client_establishment_id' => $establishment->getKey(),
        ])
        ->and($logs[1]->subject_type)->toBe(ClientAddress::class)
        ->and($logs[1]->action)->toBe('archived')
        ->and($logs[1]->context)->toBe([
            'client_id' => $client->getKey(),
            'client_establishment_id' => $establishment->getKey(),
        ]);
});

test('un second archivage est idempotent et ne duplique pas le journal', function (): void {
    $client = Client::factory()->create();
    $actor = clientArchiveDirector();

    $first = app(ArchiveClient::class)->handle($actor, $client);
    $archivedAt = $first->archived_at;
    $second = app(ArchiveClient::class)->handle($actor, $client);

    expect($second->archived_at->equalTo($archivedAt))->toBeTrue()
        ->and(ClientActivityLog::query()->count())->toBe(1);
});

test('refuse l’archivage sans permission', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => 'Client sans droit']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    $user = User::factory()->create();
    $user->assignRole('ADM');

    expect(fn () => app(ArchiveClient::class)->handle($user, $client))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(ArchiveClientEstablishment::class)->handle($user, $client, $establishment->getKey()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(ArchiveClientContact::class)->handle($user, $client, $contact->getKey()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(ArchiveClientAddress::class)->handle($user, $client, $address->getKey()))
        ->toThrow(AuthorizationException::class);

    expect($client->fresh()->archived_at)->toBeNull()
        ->and($establishment->fresh()->archived_at)->toBeNull()
        ->and($contact->fresh()->archived_at)->toBeNull()
        ->and($address->fresh()->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

test('refuse l’archivage d’une fiche fusionnée', function (): void {
    $client = Client::factory()->create();
    $target = Client::factory()->create();

    DB::table('clients')->where('id', $client->getKey())->update([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ]);

    expect(fn () => app(ArchiveClient::class)->handle(clientArchiveDirector(), $client->fresh()))
        ->toThrow(ValidationException::class);

    expect(ClientActivityLog::query()->count())->toBe(0);
});

test('annule l’archivage si l’écriture du journal échoue', function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        test()->markTestSkipped('Le déclencheur de test est spécifique à SQLite.');
    }

    $client = Client::factory()->create();

    DB::statement('DROP TRIGGER IF EXISTS fail_client_activity_log_insert');
    DB::statement("CREATE TRIGGER fail_client_activity_log_insert BEFORE INSERT ON client_activity_logs BEGIN SELECT RAISE(ABORT, 'journal failure'); END");

    try {
        expect(fn () => app(ArchiveClient::class)->handle(clientArchiveDirector(), $client))
            ->toThrow(QueryException::class);
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS fail_client_activity_log_insert');
    }

    expect(Client::withArchived()->find($client->getKey())?->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});
