<?php

use App\Domains\Clients\Actions\UpdateClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

it('verrouille le client puis l’établissement avec for update', function (): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo(
        Permission::findOrCreate('clients.clients.update', 'web'),
    );
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Verrou Établissement']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        app(UpdateClientEstablishment::class)->handle($actor, $client, $establishment->id, [
            'name' => 'Nouveau nom',
            'is_head_office' => false,
        ]);
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $clientLockIndex = null;
    $establishmentLockIndex = null;

    foreach ($queries as $index => $query) {
        $sql = strtolower((string) $query['query']);

        if ($clientLockIndex === null
            && str_contains($sql, 'from `clients`')
            && str_contains($sql, 'for update')) {
            $clientLockIndex = $index;
        }

        if ($establishmentLockIndex === null
            && str_contains($sql, 'from `client_establishments`')
            && str_contains($sql, 'for update')) {
            $establishmentLockIndex = $index;
        }
    }

    expect($clientLockIndex)->not->toBeNull()
        ->and($establishmentLockIndex)->not->toBeNull()
        ->and($clientLockIndex)->toBeLessThan($establishmentLockIndex)
        ->and($establishment->fresh()->name)->toBe('Nouveau nom')
        ->and(DB::transactionLevel())->toBeGreaterThan(0);
});
