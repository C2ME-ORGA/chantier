<?php

use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Actions\RestoreClient;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function mariaDbArchiveLifecycleDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

test('archive et restaure un client avec journal atomique sur le moteur configuré', function (): void {
    $actor = mariaDbArchiveLifecycleDirector();
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client MariaDB CHAN-52']);

    expect(app(ArchiveClient::class)->handle($actor, $client))->toBeTrue()
        ->and(Client::withArchived()->find($client->id)->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'archived')->count())->toBe(1);

    expect(app(RestoreClient::class)->handle($actor, $client))->toBeTrue()
        ->and(Client::withArchived()->find($client->id)->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'restored')->count())->toBe(1);
});

test('le guard bloque une écriture sous un client archivé sur le moteur configuré', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Guard MariaDB CHAN-52']);
    $client->archive();

    expect(fn () => $client->update(['type' => 'individual']))
        ->toThrow(ValidationException::class, 'Cette fiche archivée ne peut pas être modifiée.');
});
