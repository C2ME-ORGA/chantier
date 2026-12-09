<?php

use App\Domains\Clients\Actions\CreateClientCustomFieldDefinition;
use App\Domains\Clients\Actions\DeleteClientCustomFieldValue;
use App\Domains\Clients\Actions\UpdateClient;
use App\Domains\Clients\Actions\UpdateClientCustomFieldDefinition;
use App\Domains\Clients\Actions\UpdateClientCustomFieldValues;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Services\ClientCustomFieldFormData;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function customFieldValueDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function customFieldValueAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function customFieldValueSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('SA');

    return $user;
}

it('valide et enregistre les huit types de champ', function (): void {
    $client = Client::factory()->create(['type' => 'company']);

    $text = ClientCustomFieldDefinition::factory()->text()->create();
    $longText = ClientCustomFieldDefinition::factory()->longText()->create();
    $integer = ClientCustomFieldDefinition::factory()->integer()->create();
    $decimal = ClientCustomFieldDefinition::factory()->decimal()->create();
    $date = ClientCustomFieldDefinition::factory()->date()->create();
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->create();
    $select = ClientCustomFieldDefinition::factory()
        ->select([
            ['value' => 'btp', 'label' => 'BTP'],
            ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
        ])
        ->create();
    $url = ClientCustomFieldDefinition::factory()->url()->create();

    app(UpdateClientCustomFieldValues::class)->handle(customFieldValueDirector(), $client, [
        $text->getKey() => '  Texte court  ',
        $longText->getKey() => 'Texte long',
        $integer->getKey() => 0,
        $decimal->getKey() => '1234.5678',
        $date->getKey() => '2026-03-15',
        $boolean->getKey() => false,
        $select->getKey() => 'btp',
        $url->getKey() => 'https://example.test/page',
    ]);

    $values = $client->customFieldValues()->get()->keyBy('definition_id');

    expect($values)->toHaveCount(8)
        ->and($values->get($text->getKey())->value_text)->toBe('Texte court')
        ->and($values->get($longText->getKey())->value_text)->toBe('Texte long')
        ->and($values->get($integer->getKey())->value_integer)->toBe(0)
        ->and($values->get($decimal->getKey())->value_decimal)->toBe('1234.5678')
        ->and($values->get($date->getKey())->value_date?->format('Y-m-d'))->toBe('2026-03-15')
        ->and($values->get($boolean->getKey())->value_boolean)->toBeFalse()
        ->and($values->get($select->getKey())->value_text)->toBe('btp')
        ->and($values->get($url->getKey())->value_text)->toBe('https://example.test/page');
});

it('refuse une valeur incompatible avec le type de la définition', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $integer = ClientCustomFieldDefinition::factory()->integer()->create();

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$integer->getKey() => 'pas-un-entier'],
    ))->toThrow(ValidationException::class);

    expect(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('respecte la précision decimal(18,4)', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $decimal = ClientCustomFieldDefinition::factory()->decimal()->create();

    $action = app(UpdateClientCustomFieldValues::class);

    expect(fn () => $action->handle(customFieldValueDirector(), $client, [$decimal->getKey() => '1.23456']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $action->handle(customFieldValueDirector(), $client, [$decimal->getKey() => '123456789012345.0']))
        ->toThrow(ValidationException::class);

    expect(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('normalise les chaînes vides et supprime la ligne devenue vide', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $text = ClientCustomFieldDefinition::factory()->text()->create();
    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($text)->create([
        'value_text' => 'valeur initiale',
    ]);

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$text->getKey() => '   '],
    );

    expect(ClientCustomFieldValue::query()->whereKey($value->getKey())->exists())->toBeFalse();
});

it('conserve zéro et faux comme valeurs valides', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $integer = ClientCustomFieldDefinition::factory()->integer()->create();
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->create();

    app(UpdateClientCustomFieldValues::class)->handle(customFieldValueDirector(), $client, [
        $integer->getKey() => '0',
        $boolean->getKey() => '0',
    ]);

    $values = $client->customFieldValues()->get()->keyBy('definition_id');

    expect($values)->toHaveCount(2)
        ->and($values->get($integer->getKey())->value_integer)->toBe(0)
        ->and($values->get($boolean->getKey())->value_boolean)->toBeFalse();
});

it('refuse une valeur dont le périmètre ne correspond pas au type du client', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);
    $definition = ClientCustomFieldDefinition::factory()->text()->forCompany()->create();

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'valeur'],
    ))->toThrow(ValidationException::class);

    expect(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('conserve une valeur existante dont le périmètre ne correspond plus au type du client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->forCompany()->create();
    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create([
        'value_text' => 'valeur historique',
    ]);

    $client->update(['type' => 'individual']);

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client->fresh(),
        [$definition->getKey() => 'valeur historique'],
    );

    expect($value->fresh()->value_text)->toBe('valeur historique');

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client->fresh(),
        [$definition->getKey() => 'nouvelle valeur'],
    ))->toThrow(ValidationException::class);
});

it('refuse la modification d’une valeur portée par une définition inactive', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create([
        'value_text' => 'ancienne valeur',
    ]);

    app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldValueDirector(),
        $definition,
        ['is_active' => false],
    );

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'ancienne valeur'],
    );

    expect($value->fresh()->value_text)->toBe('ancienne valeur');

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'nouvelle valeur'],
    ))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => null],
    ))->toThrow(ValidationException::class);
});

it('refuse une nouvelle sélection d’une option inactive mais conserve l’ancienne valeur', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()
        ->select([
            ['value' => 'btp', 'label' => 'BTP'],
            ['value' => 'industrie', 'label' => 'Industrie'],
        ])
        ->create();

    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create([
        'value_text' => 'industrie',
    ]);

    app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldValueDirector(),
        $definition,
        ['options' => [
            ['value' => 'btp', 'label' => 'BTP'],
            ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
        ]],
    );

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'industrie'],
    );

    expect($value->fresh()->value_text)->toBe('industrie');

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'btp'],
    );

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'industrie'],
    ))->toThrow(ValidationException::class);
});

it('refuse une option inexistante', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()
        ->select([['value' => 'btp', 'label' => 'BTP']])
        ->create();

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'inconnue'],
    ))->toThrow(ValidationException::class);

    expect(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('bloque l’enregistrement lorsqu’un champ obligatoire est absent de l’état final', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create();
    $optional = ClientCustomFieldDefinition::factory()->text()->create();

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$optional->getKey() => 'renseigné'],
    ))->toThrow(ValidationException::class);

    expect(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('prend en compte une valeur obligatoire déjà enregistrée même absente du payload', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create();
    $optional = ClientCustomFieldDefinition::factory()->text()->create();

    $requiredValue = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($required)->create([
        'value_text' => 'déjà renseigné',
    ]);

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$optional->getKey() => 'autre champ'],
    );

    expect($requiredValue->fresh()->value_text)->toBe('déjà renseigné')
        ->and($client->customFieldValues()->where('definition_id', $optional->getKey())->exists())->toBeTrue();
});

it('ignore les champs obligatoires désactivés ou hors périmètre', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);
    $inactive = ClientCustomFieldDefinition::factory()->text()->required()->inactive()->create();
    $companyOnly = ClientCustomFieldDefinition::factory()->text()->required()->forCompany()->create();
    $optional = ClientCustomFieldDefinition::factory()->text()->create();

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$optional->getKey() => 'valeur'],
    );

    expect(ClientCustomFieldValue::query()->count())->toBe(1)
        ->and($inactive->is_active)->toBeFalse()
        ->and($companyOnly->scope->value)->toBe('company');
});

it('considère faux et zéro comme des valeurs obligatoires renseignées', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $requiredBoolean = ClientCustomFieldDefinition::factory()->boolean()->required()->create();
    $requiredInteger = ClientCustomFieldDefinition::factory()->integer()->required()->create();
    $optional = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($requiredBoolean)->create([
        'value_boolean' => false,
    ]);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($requiredInteger)->create([
        'value_integer' => 0,
    ]);

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$optional->getKey() => 'valeur'],
    );

    expect(ClientCustomFieldValue::query()->count())->toBe(3);
});

it('refuse la modification des valeurs sans la permission dédiée', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueSuperAdmin(),
        $client,
        [$definition->getKey() => 'valeur'],
    ))->toThrow(AuthorizationException::class);

    $withoutRole = User::factory()->create();

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        $withoutRole,
        $client,
        [$definition->getKey() => 'valeur'],
    ))->toThrow(AuthorizationException::class);

    expect(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('autorise ADM à modifier les valeurs sans lui donner la gestion des définitions', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $admin = customFieldValueAdmin();

    $updated = app(UpdateClientCustomFieldValues::class)->handle(
        $admin,
        $client,
        [$definition->getKey() => 'valeur administrative'],
    );

    expect($updated->is($client))->toBeTrue()
        ->and($client->customFieldValues()->first()->value_text)->toBe('valeur administrative')
        ->and($admin->can('clients.champs_personnalises.manage'))->toBeFalse();
});

it('refuse de modifier les valeurs d’un client archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $client->archive();

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'valeur'],
    ))->toThrow(ValidationException::class);
});

it('empêche la modification indirecte des valeurs via la mise à jour du client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Raison sociale initiale']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create([
        'value_text' => 'origine',
    ]);

    $user = User::factory()->create();
    $user->givePermissionTo('clients.clients.update');

    expect(fn () => app(UpdateClient::class)->handle($user, $client, [
        'type' => 'company',
        'legal_name' => 'Raison sociale modifiée',
        'custom_fields' => [$definition->getKey() => 'piraté'],
        'custom_field_values' => [$definition->getKey() => 'piraté'],
    ]))->toThrow(AuthorizationException::class);

    expect($value->fresh()->value_text)->toBe('origine')
        ->and($client->fresh()->companyDetails->legal_name)->toBe('Raison sociale initiale');
});

it('supprime une valeur non obligatoire via l’action dédiée', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create();

    $deleted = app(DeleteClientCustomFieldValue::class)->handle(
        customFieldValueDirector(),
        $client,
        $definition,
    );

    expect($deleted)->toBeTrue()
        ->and(ClientCustomFieldValue::query()->whereKey($value->getKey())->exists())->toBeFalse()
        ->and(app(DeleteClientCustomFieldValue::class)->handle(
            customFieldValueDirector(),
            $client,
            $definition,
        ))->toBeFalse();
});

it('refuse la suppression d’une valeur obligatoire', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create();
    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create();

    expect(fn () => app(DeleteClientCustomFieldValue::class)->handle(
        customFieldValueDirector(),
        $client,
        $definition,
    ))->toThrow(ValidationException::class);

    expect(ClientCustomFieldValue::query()->whereKey($value->getKey())->exists())->toBeTrue();
});

it('protège les suppressions directes sur un client archivé ou fusionné', function (): void {
    $archivedClient = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $archivedValue = ClientCustomFieldValue::factory()->forClient($archivedClient)->forDefinition($definition)->create();
    $archivedClient->archive();

    expect(fn () => $archivedValue->delete())->toThrow(ValidationException::class)
        ->and(fn () => app(DeleteClientCustomFieldValue::class)->handle(
            customFieldValueDirector(),
            $archivedClient,
            $definition,
        ))->toThrow(ValidationException::class);

    $mergedClient = Client::factory()->create(['type' => 'company']);
    $target = Client::factory()->create(['type' => 'company']);
    $mergedValue = ClientCustomFieldValue::factory()->forClient($mergedClient)->forDefinition($definition)->create();

    $mergedClient->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();

    expect(fn () => $mergedValue->delete())->toThrow(ValidationException::class, 'Le client parent est fusionné : aucune modification n’est autorisée.');
});

it('refuse la suppression d’une valeur portée par une définition inactive', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();
    $value = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create();

    app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldValueDirector(),
        $definition,
        ['is_active' => false],
    );

    expect(fn () => app(DeleteClientCustomFieldValue::class)->handle(
        customFieldValueDirector(),
        $client,
        $definition,
    ))->toThrow(ValidationException::class);

    expect(ClientCustomFieldValue::query()->whereKey($value->getKey())->exists())->toBeTrue();
});

it('accepte les identifiants et les codes techniques comme clés de valeurs', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->code => 'par code'],
    );

    expect($client->customFieldValues()->first()->value_text)->toBe('par code');

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        ['code_inconnu' => 'valeur'],
    ))->toThrow(ValidationException::class);
});

it('n’accepte pas deux clés pour la même définition', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    expect(fn () => app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [$definition->getKey() => 'première', $definition->code => 'seconde'],
    ))->toThrow(ValidationException::class);
});

it('enregistre et restitue la valeur d’un champ dont le libellé est numérique', function (): void {
    $client = Client::factory()->create(['type' => 'company']);

    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldValueDirector(),
        [
            'label' => '2024',
            'type' => 'text',
            'scope' => 'all',
        ],
    );

    $formData = app(ClientCustomFieldFormData::class)->forClient($client);

    expect($definition->code)->toBe('champ_2024')
        ->and($formData)->toHaveKey('champ_2024')
        ->and($formData)->not->toHaveKey(2024);

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        ['champ_2024' => 'Valeur 2024'],
    );

    $value = $client->customFieldValues()
        ->where('definition_id', $definition->getKey())
        ->first();

    $reloadedFormData = app(ClientCustomFieldFormData::class)->forClient($client->fresh());

    expect($value?->value_text)->toBe('Valeur 2024')
        ->and($reloadedFormData['champ_2024'])->toBe('Valeur 2024');
});

it('distingue un code numérique historique de l’identifiant d’une autre définition', function (): void {
    $client = Client::factory()->create(['type' => 'company']);

    $legacyDefinition = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => '2',
        'label' => 'Code numérique historique',
    ]);

    $otherDefinition = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => 'autre_champ',
        'label' => 'Autre champ',
    ]);

    expect($legacyDefinition->getKey())->toBe(1)
        ->and($otherDefinition->getKey())->toBe(2);

    $formData = app(ClientCustomFieldFormData::class)->forClient($client);

    expect($formData)->toHaveKey('code:2')
        ->and($formData)->not->toHaveKey(2);

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        ['code:2' => 'Valeur historique'],
    );

    app(UpdateClientCustomFieldValues::class)->handle(
        customFieldValueDirector(),
        $client,
        [2 => 'Valeur par identifiant'],
    );

    $values = $client->customFieldValues()->get()->keyBy('definition_id');
    $reloadedFormData = app(ClientCustomFieldFormData::class)->forClient($client->fresh());

    expect($values->get($legacyDefinition->getKey())?->value_text)->toBe('Valeur historique')
        ->and($values->get($otherDefinition->getKey())?->value_text)->toBe('Valeur par identifiant')
        ->and($reloadedFormData['code:2'])->toBe('Valeur historique')
        ->and($reloadedFormData['autre_champ'])->toBe('Valeur par identifiant');
});
