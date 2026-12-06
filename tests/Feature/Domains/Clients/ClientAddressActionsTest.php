<?php

use App\Domains\Clients\Actions\CreateClientAddress;
use App\Domains\Clients\Actions\UpdateClientAddress;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function addressManagementUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

it('crée une adresse directe avec ses types d’adresse', function (): void {
    $client = Client::factory()->create();
    $billing = ClientAddressType::factory()->create(['name' => 'Facturation']);
    $delivery = ClientAddressType::factory()->create(['name' => 'Livraison']);

    $address = app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'label' => 'Siège',
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
        'country_code' => 'fr',
        'country' => 'France',
        'types' => [
            ['client_address_type_id' => $billing->id, 'is_primary' => true],
            ['client_address_type_id' => $delivery->id, 'is_primary' => false],
        ],
    ]);

    expect($address->client_id)->toBe($client->id)
        ->and($address->client_establishment_id)->toBeNull()
        ->and($address->country_code)->toBe('FR')
        ->and($address->typeAssignments)->toHaveCount(2);
});

it('crée une adresse rattachée à un établissement du client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Adresse']);
    $establishment = ClientEstablishment::factory()->for($client)->create();

    $address = app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'client_establishment_id' => $establishment->id,
        'line_1' => '10 rue des Ateliers',
        'country_code' => 'FR',
        'country' => 'France',
    ]);

    expect($address->client_id)->toBeNull()
        ->and($address->client_establishment_id)->toBe($establishment->id);
});

it('refuse un rattachement à un établissement d’un autre client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client A']);
    $otherClient = Client::factory()->create(['type' => 'company']);
    $otherClient->companyDetails()->create(['legal_name' => 'Client B']);
    $otherEstablishment = ClientEstablishment::factory()->for($otherClient)->create();

    expect(fn () => app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'client_establishment_id' => $otherEstablishment->id,
        'line_1' => 'Adresse interdite',
    ]))->toThrow(ValidationException::class);
});

it('met à jour une adresse et synchronise ses types', function (): void {
    $client = Client::factory()->create();
    $billing = ClientAddressType::factory()->create(['name' => 'Facturation']);
    $delivery = ClientAddressType::factory()->create(['name' => 'Livraison']);
    $address = ClientAddress::factory()->create(['client_id' => $client->id, 'line_1' => 'Ancienne ligne']);
    $billingAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $billing->id,
        'is_primary' => true,
    ]);
    $address->typeAssignments()->create([
        'client_address_type_id' => $delivery->id,
        'is_primary' => false,
    ]);

    $updated = app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Nouvelle ligne',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['id' => $billingAssignment->id, 'client_address_type_id' => $billing->id, 'is_primary' => false],
            ['client_address_type_id' => $delivery->id, 'is_primary' => true],
        ],
    ]);

    expect($updated->line_1)->toBe('Nouvelle ligne')
        ->and($updated->typeAssignments)->toHaveCount(2)
        ->and($updated->typeAssignments->firstWhere('client_address_type_id', $billing->id)->is_primary)->toBeFalse()
        ->and($updated->typeAssignments->firstWhere('client_address_type_id', $delivery->id)->is_primary)->toBeTrue();
});

it('refuse un type d’adresse désactivé', function (): void {
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create(['name' => 'Désactivé', 'is_active' => false]);

    expect(fn () => app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'line_1' => 'Adresse avec type désactivé',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['client_address_type_id' => $type->id, 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'Le type d’adresse sélectionné est désactivé.');
});

it('refuse un type d’adresse archivé', function (): void {
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create(['name' => 'Archivé']);
    $type->archive();

    expect(fn () => app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'line_1' => 'Adresse avec type archivé',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['client_address_type_id' => $type->id, 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'Le type d’adresse sélectionné est archivé.');
});

it('refuse un identifiant de type d’adresse mal formé', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'line_1' => 'Adresse avec identifiant invalide',
        'types' => [
            ['client_address_type_id' => 'invalide', 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'L’identifiant du type d’adresse est invalide.');
});

it('refuse un identifiant d’association de type d’adresse mal formé', function (): void {
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Adresse mise à jour',
        'types' => [
            ['id' => 'invalide', 'client_address_type_id' => $type->id, 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'L’identifiant d’une association de type d’adresse est invalide.');
});

it('refuse une association de type d’adresse appartenant à une autre adresse', function (): void {
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create();
    $firstAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $assignment = $firstAddress->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => false,
    ]);
    $secondAddress = ClientAddress::factory()->create(['client_id' => $client->id]);

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $secondAddress->id, [
        'line_1' => 'Adresse avec association étrangère',
        'types' => [
            ['id' => $assignment->id, 'client_address_type_id' => $type->id, 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class, 'Une association de type d’adresse est introuvable ou n’appartient pas à cette adresse.');

    expect($assignment->fresh())->not->toBeNull();
});

it('refuse deux adresses principales pour le même type et le même propriétaire', function (): void {
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create();
    $firstAddress = ClientAddress::factory()->create(['client_id' => $client->id]);
    $firstAddress->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    expect(fn () => app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'line_1' => 'Seconde adresse',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['client_address_type_id' => $type->id, 'is_primary' => true],
        ],
    ]))->toThrow(ValidationException::class, 'Une seule adresse principale est autorisée par type et propriétaire.');
});

it('préserve les associations de types désactivés lors d’une modification', function (): void {
    $client = Client::factory()->create();
    $activeType = ClientAddressType::factory()->create(['is_active' => true]);
    $inactiveType = ClientAddressType::factory()->create(['is_active' => false]);
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $inactiveAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $inactiveType->id,
        'is_primary' => false,
    ]);
    $activeAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $activeType->id,
        'is_primary' => false,
    ]);

    $updated = app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Adresse mise à jour',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['id' => $activeAssignment->id, 'client_address_type_id' => $activeType->id, 'is_primary' => false],
        ],
    ]);

    expect($updated->line_1)->toBe('Adresse mise à jour')
        ->and($inactiveAssignment->fresh())->not->toBeNull()
        ->and($updated->typeAssignments)->toHaveCount(2);
});

it('refuse une adresse rattachée à un client archivé', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(fn () => app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'line_1' => 'Adresse interdite',
        'country_code' => 'FR',
        'country' => 'France',
    ]))->toThrow(ValidationException::class);
});

it('refuse une structure de types d’adresse invalide sans modifier l’adresse', function (mixed $types): void {
    $client = Client::factory()->create();
    $activeType = ClientAddressType::factory()->create(['is_active' => true]);
    $inactiveType = ClientAddressType::factory()->create(['is_active' => false]);
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'line_1' => 'Ancienne ligne',
    ]);
    $activeAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $activeType->id,
        'is_primary' => false,
    ]);
    $inactiveAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $inactiveType->id,
        'is_primary' => false,
    ]);

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Nouvelle ligne',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => $types,
    ]))->toThrow(ValidationException::class, 'La structure des types d’adresse est invalide.');

    expect($address->fresh()->line_1)->toBe('Ancienne ligne')
        ->and($activeAssignment->fresh())->not->toBeNull()
        ->and($inactiveAssignment->fresh())->not->toBeNull();
})->with([
    'chaîne' => ['invalid'],
    'entier' => [123],
    'booléen' => [false],
    'objet' => [new stdClass],
]);

it('traite null et une liste vide de types comme une synchronisation vide', function (mixed $types): void {
    $client = Client::factory()->create();
    $activeType = ClientAddressType::factory()->create(['is_active' => true]);
    $inactiveType = ClientAddressType::factory()->create(['is_active' => false]);
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);
    $activeAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $activeType->id,
        'is_primary' => false,
    ]);
    $inactiveAssignment = $address->typeAssignments()->create([
        'client_address_type_id' => $inactiveType->id,
        'is_primary' => false,
    ]);

    $updated = app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Adresse mise à jour',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => $types,
    ]);

    expect($updated->line_1)->toBe('Adresse mise à jour')
        ->and($activeAssignment->fresh())->toBeNull()
        ->and($inactiveAssignment->fresh())->not->toBeNull();
})->with([
    'null' => [null],
    'tableau vide' => [[]],
]);

it('refuse la modification, le détachement et le déplacement d’une adresse sous établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Adresse Parent Archivé']);
    $archivedEstablishment = ClientEstablishment::factory()->for($client)->create();
    $targetEstablishment = ClientEstablishment::factory()->for($client)->create();
    $address = ClientAddress::factory()->forEstablishment($archivedEstablishment->id)->create([
        'line_1' => 'Ancienne ligne',
    ]);
    $archivedEstablishment->archive();

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Nouvelle ligne',
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Nouvelle ligne',
        'client_establishment_id' => null,
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Nouvelle ligne',
        'client_establishment_id' => $targetEstablishment->id,
    ]))->toThrow(ValidationException::class);

    expect($address->fresh()->line_1)->toBe('Ancienne ligne')
        ->and($address->fresh()->client_establishment_id)->toBe($archivedEstablishment->id);
});

it('refuse une adresse rattachée à un établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Adresse Archivée']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $establishment->archive();

    expect(fn () => app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'client_establishment_id' => $establishment->id,
        'line_1' => 'Adresse interdite',
    ]))->toThrow(ValidationException::class);
});

it('refuse la modification d’une adresse appartenant à un autre client', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $otherClient->id, 'line_1' => 'Adresse B']);

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Adresse modifiée',
    ]))->toThrow(ValidationException::class);

    expect($address->fresh()->line_1)->toBe('Adresse B');
});

it('ne laisse aucune adresse partielle lorsque le type est invalide', function (): void {
    $client = Client::factory()->create();
    $before = ClientAddress::query()->count();

    expect(fn () => app(CreateClientAddress::class)->handle(addressManagementUser(), $client, [
        'line_1' => 'Adresse avec type invalide',
        'country_code' => 'FR',
        'country' => 'France',
        'types' => [
            ['client_address_type_id' => 999999, 'is_primary' => false],
        ],
    ]))->toThrow(ValidationException::class);

    expect(ClientAddress::query()->count())->toBe($before);
});

it('refuse la modification d’une adresse archivée', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id, 'line_1' => 'Ancienne ligne']);
    $address->archive();

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Nouvelle ligne',
    ]))->toThrow(ValidationException::class);
});

it('refuse la modification d’une adresse lorsque le client parent est archivé', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id, 'line_1' => 'Ancienne ligne']);
    $client->archive();

    expect(fn () => app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Nouvelle ligne',
    ]))->toThrow(ValidationException::class, 'Le client est introuvable ou archivé.');

    expect($address->fresh()->line_1)->toBe('Ancienne ligne');
});

it('verrouille le client parent dans la transaction avant de résoudre l’adresse', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Verrouillage Adresse']);
    $address = ClientAddress::factory()->create(['client_id' => $client->id, 'line_1' => 'Ancienne ligne']);

    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [
            'sql' => $query->sql,
            'transaction_level' => DB::transactionLevel(),
        ];
    });

    app(UpdateClientAddress::class)->handle(addressManagementUser(), $client, $address->id, [
        'line_1' => 'Nouvelle ligne',
        'country_code' => 'FR',
        'country' => 'France',
    ]);

    $clientQueryIndex = collect($queries)->search(
        static fn (array $query): bool => str_contains($query['sql'], 'from "clients"'),
    );
    $addressQueryIndex = collect($queries)->search(
        static fn (array $query): bool => str_contains($query['sql'], 'from "client_addresses"')
            && str_contains($query['sql'], '"id" = ?'),
    );

    expect($clientQueryIndex)->not->toBeFalse()
        ->and($addressQueryIndex)->not->toBeFalse()
        ->and($clientQueryIndex)->toBeLessThan($addressQueryIndex)
        ->and($queries[$clientQueryIndex]['transaction_level'])->toBeGreaterThan(0)
        ->and($queries[$addressQueryIndex]['transaction_level'])->toBeGreaterThan(0);
});

it('refuse la gestion des adresses sans autorisation', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id, 'line_1' => 'Ancienne ligne']);
    $user = User::factory()->create();

    expect(fn () => app(CreateClientAddress::class)->handle($user, $client, [
        'line_1' => 'Adresse non autorisée',
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateClientAddress::class)->handle($user, $client, $address->id, [
        'line_1' => 'Modification non autorisée',
    ]))->toThrow(AuthorizationException::class);

    expect($address->fresh()->line_1)->toBe('Ancienne ligne');
});
