<?php

use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Actions\RestoreClient;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientMariaDbLifecycleDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

test('archive et restaure un client avec journal sur la connexion moteur', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mariadb');

    $client = Client::factory()->create();
    $actor = clientMariaDbLifecycleDirector();

    $archived = app(ArchiveClient::class)->handle($actor, $client);

    expect($archived->archived_at)->not->toBeNull()
        ->and(Client::query()->find($client->getKey()))->toBeNull()
        ->and(Client::withArchived()->find($client->getKey()))->not->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'archived')->count())->toBe(1);

    $restored = app(RestoreClient::class)->handle($actor, $client);

    expect($restored->archived_at)->toBeNull()
        ->and(Client::query()->find($client->getKey()))->not->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'restored')->count())->toBe(1);
});

test('conserve l’idempotence de l’archivage sur la connexion moteur', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mariadb');

    $client = Client::factory()->create();
    $actor = clientMariaDbLifecycleDirector();

    $first = app(ArchiveClient::class)->handle($actor, $client);
    $second = app(ArchiveClient::class)->handle($actor, $client);

    expect($second->archived_at->equalTo($first->archived_at))->toBeTrue()
        ->and(ClientActivityLog::query()->count())->toBe(1);
});
