<?php

use App\Domains\Clients\Actions\CreateClient;
use App\Domains\Clients\Actions\UpdateClient;
use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Services\ClientCustomFieldRequirementValidator;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function customFieldRequirementDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function customFieldRequirementCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

it('crée un client avec les champs obligatoires renseignés', function (): void {
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create();

    $client = app(CreateClient::class)->handle(customFieldRequirementDirector(), [
        'type' => 'company',
        'legal_name' => 'Entreprise Avec Champ Obligatoire',
        'custom_fields' => [
            $required->code => 'Valeur obligatoire',
        ],
    ]);

    expect($client->companyDetails->legal_name)->toBe('Entreprise Avec Champ Obligatoire')
        ->and($client->customFieldValues()->where('definition_id', $required->getKey())->first()?->value_text)
        ->toBe('Valeur obligatoire');
});

it('refuse la création et annule tout le client lorsqu’un champ obligatoire manque', function (): void {
    ClientCustomFieldDefinition::factory()->text()->required()->create();

    expect(fn () => app(CreateClient::class)->handle(customFieldRequirementDirector(), [
        'type' => 'company',
        'legal_name' => 'Entreprise Incomplète',
    ]))->toThrow(ValidationException::class);

    expect(Client::query()->count())->toBe(0)
        ->and(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('accepte faux et zéro comme valeurs obligatoires à la création', function (): void {
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->required()->create();
    $integer = ClientCustomFieldDefinition::factory()->integer()->required()->create();

    $client = app(CreateClient::class)->handle(customFieldRequirementDirector(), [
        'type' => 'company',
        'legal_name' => 'Entreprise Booléen Zéro',
        'custom_fields' => [
            $boolean->code => false,
            $integer->code => 0,
        ],
    ]);

    $values = $client->customFieldValues()->get()->keyBy('definition_id');

    expect($values->get($boolean->getKey())->value_boolean)->toBeFalse()
        ->and($values->get($integer->getKey())->value_integer)->toBe(0);
});

it('ne bloque pas la création avec un champ obligatoire inactif ou hors périmètre', function (): void {
    ClientCustomFieldDefinition::factory()->text()->required()->inactive()->create();
    ClientCustomFieldDefinition::factory()->text()->required()->forIndividual()->create();

    $client = app(CreateClient::class)->handle(customFieldRequirementDirector(), [
        'type' => 'company',
        'legal_name' => 'Entreprise Hors Périmètre',
    ]);

    expect($client->exists)->toBeTrue();
});

it('valide une modification ordinaire lorsque les champs obligatoires sont déjà renseignés', function (): void {
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create();
    $client = customFieldRequirementCompany('Raison Initiale');
    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($required)->create([
        'value_text' => 'Déjà renseigné',
    ]);

    $updated = app(UpdateClient::class)->handle(customFieldRequirementDirector(), $client, [
        'type' => 'company',
        'legal_name' => 'Raison Modifiée',
    ]);

    expect($updated->companyDetails->legal_name)->toBe('Raison Modifiée')
        ->and($value->fresh()->value_text)->toBe('Déjà renseigné');
});

it('bloque une modification ordinaire sans régularisation d’un champ obligatoire manquant', function (): void {
    ClientCustomFieldDefinition::factory()->text()->required()->create();
    $client = customFieldRequirementCompany('Raison Bloquée');

    expect(fn () => app(UpdateClient::class)->handle(customFieldRequirementDirector(), $client, [
        'type' => 'company',
        'legal_name' => 'Modification Interdite',
    ]))->toThrow(ValidationException::class);

    expect($client->fresh()->companyDetails->legal_name)->toBe('Raison Bloquée')
        ->and(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('autorise la modification avec régularisation d’un champ obligatoire manquant', function (): void {
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create();
    $client = customFieldRequirementCompany('Raison À Régulariser');

    $updated = app(UpdateClient::class)->handle(customFieldRequirementDirector(), $client, [
        'type' => 'company',
        'legal_name' => 'Raison Régularisée',
        'custom_fields' => [
            $required->code => 'Valeur régularisée',
        ],
    ]);

    expect($updated->companyDetails->legal_name)->toBe('Raison Régularisée')
        ->and($updated->customFieldValues()->where('definition_id', $required->getKey())->first()?->value_text)
        ->toBe('Valeur régularisée');
});

it('applique le périmètre du type client lors du contrôle obligatoire', function (): void {
    $companyRequired = ClientCustomFieldDefinition::factory()->text()->required()->forCompany()->create();
    $client = customFieldRequirementCompany('Entreprise Convertie');

    $updated = app(UpdateClient::class)->handle(customFieldRequirementDirector(), $client, [
        'type' => 'individual',
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    expect($updated->type)->toBe('individual')
        ->and($client->fresh()->companyDetails)->toBeNull()
        ->and($companyRequired->values()->count())->toBe(0);
});

it('refuse la modification des valeurs sans la permission dédiée et annule la modification client', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $client = customFieldRequirementCompany('Raison Protégée');
    $user = User::factory()->create();
    $user->givePermissionTo('clients.clients.update');

    expect(fn () => app(UpdateClient::class)->handle($user, $client, [
        'type' => 'company',
        'legal_name' => 'Raison Piratée',
        'custom_fields' => [
            $definition->code => 'Valeur Piratée',
        ],
    ]))->toThrow(AuthorizationException::class);

    expect($client->fresh()->companyDetails->legal_name)->toBe('Raison Protégée')
        ->and(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('permet une modification ordinaire sans la permission des champs personnalisés', function (): void {
    $client = customFieldRequirementCompany('Raison Autorisée');
    $user = User::factory()->create();
    $user->givePermissionTo('clients.clients.update');

    $updated = app(UpdateClient::class)->handle($user, $client, [
        'type' => 'company',
        'legal_name' => 'Raison Mise À Jour',
    ]);

    expect($updated->companyDetails->legal_name)->toBe('Raison Mise À Jour');
});

it('compte les clients du périmètre sans valeur valide', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    $complete = Client::factory()->create(['type' => 'company']);
    Client::factory()->create(['type' => 'company']);
    Client::factory()->create(['type' => 'individual']);

    ClientCustomFieldValue::factory()->forClient($complete)->forDefinition($definition)->create([
        'value_text' => 'Valeur présente',
    ]);

    $validator = app(ClientCustomFieldRequirementValidator::class);

    expect($validator->missingClientCount($definition))->toBe(2);

    $definition->update(['scope' => ClientCustomFieldScope::Company]);

    expect($validator->missingClientCount($definition->fresh()))->toBe(1);
});

it('traite les valeurs textuelles absentes, vides ou blanches comme manquantes dans le comptage et la validation', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create();

    $nullClient = Client::factory()->create(['type' => 'company']);
    $emptyClient = Client::factory()->create(['type' => 'company']);
    $blankClient = Client::factory()->create(['type' => 'company']);
    $textClient = Client::factory()->create(['type' => 'company']);

    ClientCustomFieldValue::factory()->forClient($emptyClient)->forDefinition($definition)->create([
        'value_text' => '',
    ]);
    ClientCustomFieldValue::factory()->forClient($blankClient)->forDefinition($definition)->create([
        'value_text' => '   ',
    ]);
    ClientCustomFieldValue::factory()->forClient($textClient)->forDefinition($definition)->create([
        'value_text' => '  Valeur présente  ',
    ]);

    $validator = app(ClientCustomFieldRequirementValidator::class);

    $clientsRejectedByValidation = collect([$nullClient, $emptyClient, $blankClient, $textClient])
        ->filter(function (Client $client) use ($validator): bool {
            try {
                $validator->assertSatisfied($client);

                return false;
            } catch (ValidationException) {
                return true;
            }
        })
        ->count();

    expect($validator->missingClientCount($definition))->toBe(3)
        ->and($clientsRejectedByValidation)->toBe(3);
});

it('considère zéro et faux comme des valeurs valides dans le comptage et la validation', function (): void {
    $integer = ClientCustomFieldDefinition::factory()->integer()->required()->create();
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->required()->create();

    $complete = Client::factory()->create(['type' => 'company']);
    $missing = Client::factory()->create(['type' => 'company']);

    ClientCustomFieldValue::factory()->forClient($complete)->forDefinition($integer)->create([
        'value_integer' => 0,
    ]);
    ClientCustomFieldValue::factory()->forClient($complete)->forDefinition($boolean)->create([
        'value_boolean' => false,
    ]);

    $validator = app(ClientCustomFieldRequirementValidator::class);

    expect($validator->missingClientCount($integer))->toBe(1)
        ->and($validator->missingClientCount($boolean))->toBe(1);

    $validator->assertSatisfied($complete);

    expect(fn () => $validator->assertSatisfied($missing))
        ->toThrow(ValidationException::class);
});

it('compte les clients actifs d’une nouvelle définition selon le périmètre', function (): void {
    Client::factory()->count(2)->create(['type' => 'company']);
    Client::factory()->count(3)->create(['type' => 'individual']);
    Client::factory()->create(['type' => 'company'])->archive();

    $validator = app(ClientCustomFieldRequirementValidator::class);

    expect($validator->missingClientCountForNewDefinition(ClientCustomFieldScope::All))->toBe(5)
        ->and($validator->missingClientCountForNewDefinition(ClientCustomFieldScope::Company))->toBe(2)
        ->and($validator->missingClientCountForNewDefinition(ClientCustomFieldScope::Individual))->toBe(3);
});

it('explique la régularisation requise à un utilisateur sans permission des champs personnalisés', function (): void {
    ClientCustomFieldDefinition::factory()->text()->required()->create([
        'label' => 'Champ confidentiel obligatoire',
    ]);
    $client = customFieldRequirementCompany('Raison Bloquée Sans Droits');
    $user = User::factory()->create();
    $user->givePermissionTo('clients.clients.update');

    try {
        app(UpdateClient::class)->handle($user, $client, [
            'type' => 'company',
            'legal_name' => 'Modification Interdite',
        ]);

        $this->fail('La modification aurait dû être refusée.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('custom_fields')
            ->and($exception->errors()['custom_fields'][0])
            ->toContain('régularisés par un utilisateur disposant des droits');
    }

    expect($client->fresh()->companyDetails->legal_name)->toBe('Raison Bloquée Sans Droits');
});

it('refuse la fourniture de valeurs personnalisées à la création sans la permission dédiée', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('clients.clients.create');

    expect(fn () => app(CreateClient::class)->handle($user, [
        'type' => 'company',
        'legal_name' => 'Entreprise Piratée',
        'custom_fields' => [
            $definition->code => 'Valeur Piratée',
        ],
    ]))->toThrow(AuthorizationException::class);

    expect(Client::query()->count())->toBe(0)
        ->and(ClientCustomFieldValue::query()->count())->toBe(0);
});
