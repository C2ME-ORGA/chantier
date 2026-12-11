<?php

use App\Domains\Clients\Actions\MergeClients;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Services\ClientMergePreflightService;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function mariaDbCustomFieldMergeDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function mariaDbCustomFieldMergeCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

test('transfère et valide un champ obligatoire source uniquement sous verrou MariaDB', function (): void {
    $actor = mariaDbCustomFieldMergeDirector();
    $target = mariaDbCustomFieldMergeCompany('Cible');
    $source = mariaDbCustomFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    $sourceValue = ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'Valeur source',
    ]);

    $result = app(MergeClients::class)->handle($actor, $target, $source);

    expect($result->transferred['custom_fields'])->toBe(1)
        ->and($sourceValue->fresh()->client_id)->toBe($target->getKey())
        ->and($target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first()?->value_text)
        ->toBe('Valeur source')
        ->and(Client::withArchived()->find($source->getKey())->merged_at)->not->toBeNull();
});

test('refuse une fusion avec champ obligatoire vide sans écriture sur MariaDB', function (): void {
    $actor = mariaDbCustomFieldMergeDirector();
    $target = mariaDbCustomFieldMergeCompany('Cible');
    $source = mariaDbCustomFieldMergeCompany('Cible');
    ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    expect(fn () => app(MergeClients::class)->handle($actor, $target, $source))
        ->toThrow(ValidationException::class, 'doit être renseigné sur la fiche cible');

    expect(ClientCustomFieldValue::query()->count())->toBe(0)
        ->and(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull()
        ->and(Client::withArchived()->find($target->getKey())->merged_at)->toBeNull();
});

test('refuse un plan devenu obsolète après modification d’une valeur personnalisée sur MariaDB', function (): void {
    $actor = mariaDbCustomFieldMergeDirector();
    $target = mariaDbCustomFieldMergeCompany('Cible');
    $source = mariaDbCustomFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    $value = ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create([
        'value_text' => 'Valeur cible',
    ]);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);

    $value->update(['value_text' => 'Valeur modifiée']);

    expect(fn () => app(MergeClients::class)->handle(
        $actor,
        $target,
        $source,
        [],
        $plan->fingerprint,
    ))->toThrow(ValidationException::class, 'depuis la préparation');

    expect(ClientCustomFieldValue::query()->where('client_id', $target->getKey())->count())->toBe(1)
        ->and(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull();
});

test('annule intégralement la fusion si le transfert personnalisé échoue sur MariaDB', function (): void {
    $actor = mariaDbCustomFieldMergeDirector();
    $target = mariaDbCustomFieldMergeCompany('Cible');
    $source = mariaDbCustomFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    $value = ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'Valeur à transférer',
    ]);

    $event = 'eloquent.updating: '.ClientCustomFieldValue::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé MariaDB du transfert personnalisé.');
    });

    try {
        expect(fn () => app(MergeClients::class)->handle($actor, $target, $source))
            ->toThrow(RuntimeException::class, 'Échec simulé MariaDB du transfert personnalisé.');
    } finally {
        Event::forget($event);
    }

    expect($value->fresh()->client_id)->toBe($source->getKey())
        ->and($target->fresh()->customFieldValues()->count())->toBe(0)
        ->and(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull();
});
