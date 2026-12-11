<?php

use App\Domains\Clients\Actions\CreateClientCommercialCondition;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function chan101CommercialConditionActor(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

it('traduit une violation concurrente d’unicité en erreur métier sur MariaDB', function (): void {
    $client = Client::factory()->create();
    $inserted = false;
    $event = 'eloquent.creating: '.ClientCommercialCondition::class;

    Event::listen($event, function (ClientCommercialCondition $condition) use (&$inserted, $client): void {
        if ($inserted) {
            return;
        }

        $inserted = true;

        DB::table('client_commercial_conditions')->insert([
            'client_id' => $client->id,
            'currency' => 'EUR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        expect(fn () => app(CreateClientCommercialCondition::class)->handle(
            chan101CommercialConditionActor(),
            $client,
            [],
        ))->toThrow(ValidationException::class, 'Ce client possède déjà une fiche de conditions commerciales.');
    } finally {
        Event::forget($event);
    }

    expect(ClientCommercialCondition::query()->where('client_id', $client->id)->count())->toBe(0);
});
