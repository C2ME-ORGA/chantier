<?php

use App\Domains\Clients\Actions\MergeClients;
use App\Domains\Clients\Data\ClientMergeConflictType;
use App\Domains\Clients\Data\ClientMergeFieldState;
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

function customFieldMergeDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function customFieldMergeCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

function customFieldMergeKey(ClientCustomFieldDefinition $definition): string
{
    return 'custom_field:'.$definition->getKey();
}

it('prévoit le transfert automatique d’une valeur présente uniquement sur la source', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create(['label' => 'Numéro de contrat']);

    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'Valeur source',
    ]);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);
    $field = $plan->field(customFieldMergeKey($definition));

    expect($field?->state)->toBe(ClientMergeFieldState::SourceOnly)
        ->and($field?->requiresDecision())->toBeFalse()
        ->and($field?->targetValue)->toBeNull()
        ->and($field?->sourceValue)->toBe('Valeur source')
        ->and($field?->sourceDisplayValue)->toBe('Valeur source')
        ->and($field?->typeLabel)->toBe('Texte court')
        ->and($field?->isCustomField())->toBeTrue()
        ->and($plan->isExecutable())->toBeTrue()
        ->and($plan->requiredDecisionKeys())->not->toContain(customFieldMergeKey($definition));
});

it('conserve la valeur cible lorsque la source est vide', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create([
        'value_text' => 'Valeur cible',
    ]);

    $field = app(ClientMergePreflightService::class)->prepare($target, $source)
        ->field(customFieldMergeKey($definition));

    expect($field?->state)->toBe(ClientMergeFieldState::TargetOnly)
        ->and($field?->requiresDecision())->toBeFalse()
        ->and($field?->targetValue)->toBe('Valeur cible')
        ->and($field?->sourceValue)->toBeNull();
});

it('ne requiert aucun arbitrage lorsque les deux valeurs sont identiques', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Commune']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Commune']);

    $field = app(ClientMergePreflightService::class)->prepare($target, $source)
        ->field(customFieldMergeKey($definition));

    expect($field?->state)->toBe(ClientMergeFieldState::Identical)
        ->and($field?->requiresDecision())->toBeFalse();
});

it('exige une décision explicite pour deux valeurs divergentes', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Source']);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);
    $field = $plan->field(customFieldMergeKey($definition));

    expect($field?->state)->toBe(ClientMergeFieldState::Different)
        ->and($field?->requiresDecision())->toBeTrue()
        ->and($plan->isExecutable())->toBeFalse()
        ->and($plan->requiredDecisionKeys())->toContain(customFieldMergeKey($definition))
        ->and(collect($plan->conflicts)->contains(
            fn ($conflict): bool => $conflict->type === ClientMergeConflictType::MissingDecision
                && $conflict->fieldKey === customFieldMergeKey($definition),
        ))->toBeTrue();
});

it('accepte une décision de champ personnalisé conforme au plan', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Source']);

    $key = customFieldMergeKey($definition);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source, [[
        'key' => $key,
        'value' => 'source',
        'expected_target_value' => 'Cible',
        'expected_source_value' => 'Source',
    ]]);

    expect($plan->isExecutable())->toBeTrue()
        ->and($plan->decisions)->toHaveKey($key)
        ->and($plan->requiredDecisionKeys())->toBe([]);
});

it('refuse une décision de champ personnalisé devenue obsolète', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Source']);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source, [[
        'key' => customFieldMergeKey($definition),
        'value' => 'source',
        'expected_target_value' => 'Ancienne cible',
        'expected_source_value' => 'Source',
    ]]);

    expect($plan->isExecutable())->toBeFalse()
        ->and(collect($plan->conflicts)->contains(
            fn ($conflict): bool => $conflict->type === ClientMergeConflictType::StaleDecision,
        ))->toBeTrue();
});

it('distingue absence, faux et zéro dans les champs personnalisés', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->create(['label' => 'Booléen']);
    $integer = ClientCustomFieldDefinition::factory()->integer()->create(['label' => 'Entier']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($boolean)->create(['value_boolean' => false]);
    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($integer)->create(['value_integer' => 0]);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);
    $booleanField = $plan->field(customFieldMergeKey($boolean));
    $integerField = $plan->field(customFieldMergeKey($integer));

    expect($booleanField?->state)->toBe(ClientMergeFieldState::TargetOnly)
        ->and($booleanField?->targetValue)->toBe('0')
        ->and($booleanField?->sourceValue)->toBeNull()
        ->and($integerField?->state)->toBe(ClientMergeFieldState::TargetOnly)
        ->and($integerField?->targetValue)->toBe('0')
        ->and($integerField?->sourceValue)->toBeNull();
});

it('compare les décimaux sans perte de précision', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->decimal()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_decimal' => '1234.5000']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_decimal' => '1234.5000']);

    expect(app(ClientMergePreflightService::class)->prepare($target, $source)
        ->field(customFieldMergeKey($definition))?->state)->toBe(ClientMergeFieldState::Identical);

    ClientCustomFieldValue::query()->where('client_id', $source->getKey())->update(['value_decimal' => '1234.5001']);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);

    expect($plan->field(customFieldMergeKey($definition))?->state)->toBe(ClientMergeFieldState::Different)
        ->and($plan->isExecutable())->toBeFalse();
});

it('ignore une définition inactive ou hors périmètre vide mais conserve sa valeur historique', function (): void {
    $target = Client::factory()->individual()->create();
    $target->individualDetails()->create(['first_name' => 'Camille', 'last_name' => 'Martin']);
    $source = Client::factory()->individual()->create();
    $source->individualDetails()->create(['first_name' => 'Camille', 'last_name' => 'Martin']);

    $inactiveEmpty = ClientCustomFieldDefinition::factory()->text()->inactive()->create(['label' => 'Inactif vide']);
    $outOfScopeEmpty = ClientCustomFieldDefinition::factory()->text()->forCompany()->create(['label' => 'Entreprise vide']);
    $outOfScopeValue = ClientCustomFieldDefinition::factory()->text()->forCompany()->create(['label' => 'Entreprise historique']);

    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($outOfScopeValue)->create([
        'value_text' => 'Valeur historique',
    ]);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);

    expect($plan->field(customFieldMergeKey($inactiveEmpty)))->toBeNull()
        ->and($plan->field(customFieldMergeKey($outOfScopeEmpty)))->toBeNull()
        ->and($plan->field(customFieldMergeKey($outOfScopeValue))?->state)->toBe(ClientMergeFieldState::SourceOnly)
        ->and($plan->field(customFieldMergeKey($outOfScopeValue))?->sourceValue)->toBe('Valeur historique');
});

it('rend le fingerprint sensible aux valeurs personnalisées et aux décisions', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    $sourceValue = ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'Source',
    ]);

    $first = app(ClientMergePreflightService::class)->prepare($target, $source)->fingerprint;
    $second = app(ClientMergePreflightService::class)->prepare($target, $source)->fingerprint;

    $withDecision = app(ClientMergePreflightService::class)->prepare($target, $source, [[
        'key' => customFieldMergeKey($definition),
        'value' => 'source',
        'expected_target_value' => 'Cible',
        'expected_source_value' => 'Source',
    ]])->fingerprint;

    $sourceValue->update(['value_text' => 'Source modifiée']);

    $third = app(ClientMergePreflightService::class)->prepare($target, $source)->fingerprint;

    expect($second)->toBe($first)
        ->and($withDecision)->not->toBe($first)
        ->and($third)->not->toBe($first);
});

it('autorise la fusion lorsqu’un champ obligatoire n’est renseigné que sur la source', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'Valeur source',
    ]);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);

    expect($plan->isExecutable())->toBeTrue()
        ->and(collect($plan->conflicts)->contains(
            fn ($conflict): bool => $conflict->type === ClientMergeConflictType::RequiredCustomFieldMissing,
        ))->toBeFalse();
});

it('autorise la fusion lorsqu’un champ obligatoire n’est renseigné que sur la cible', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create([
        'value_text' => 'Valeur cible',
    ]);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);

    expect($plan->isExecutable())->toBeTrue();
});

it('autorise la fusion lorsque les deux champs obligatoires sont identiques', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Commune']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Commune']);

    expect(app(ClientMergePreflightService::class)->prepare($target, $source)->isExecutable())->toBeTrue();
});

it('autorise la fusion après arbitrage d’un champ obligatoire divergent', function (string $choice): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Source']);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source, [[
        'key' => customFieldMergeKey($definition),
        'value' => $choice,
        'expected_target_value' => 'Cible',
        'expected_source_value' => 'Source',
    ]]);

    expect($plan->isExecutable())->toBeTrue();
})->with(['source', 'target']);

it('bloque la fusion lorsqu’un champ obligatoire est vide des deux côtés', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);
    $conflict = collect($plan->conflicts)->first(
        fn ($conflict): bool => $conflict->type === ClientMergeConflictType::RequiredCustomFieldMissing,
    );

    expect($plan->isExecutable())->toBeFalse()
        ->and($conflict)->not->toBeNull()
        ->and($conflict?->fieldKey)->toBe(customFieldMergeKey($definition))
        ->and($conflict?->blocking)->toBeTrue()
        ->and($conflict?->requiresDecision())->toBeFalse()
        ->and($plan->requiredDecisionKeys())->not->toContain(customFieldMergeKey($definition));
});

it('considère zéro et faux comme des champs obligatoires renseignés', function (): void {
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->required()->create(['label' => 'Booléen requis']);
    $integer = ClientCustomFieldDefinition::factory()->integer()->required()->create(['label' => 'Entier requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($boolean)->create(['value_boolean' => false]);
    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($integer)->create(['value_integer' => 0]);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);

    expect($plan->isExecutable())->toBeTrue()
        ->and($plan->field(customFieldMergeKey($boolean))?->state)->toBe(ClientMergeFieldState::TargetOnly)
        ->and($plan->field(customFieldMergeKey($integer))?->state)->toBe(ClientMergeFieldState::TargetOnly);
});

it('n’impose aucune obligation pour un champ obligatoire inactif ou hors périmètre', function (): void {
    $target = Client::factory()->individual()->create();
    $target->individualDetails()->create(['first_name' => 'Camille', 'last_name' => 'Martin']);
    $source = Client::factory()->individual()->create();
    $source->individualDetails()->create(['first_name' => 'Camille', 'last_name' => 'Martin']);

    ClientCustomFieldDefinition::factory()->text()->required()->inactive()->create(['label' => 'Inactif requis']);
    ClientCustomFieldDefinition::factory()->text()->required()->forCompany()->create(['label' => 'Entreprise requis']);

    expect(app(ClientMergePreflightService::class)->prepare($target, $source)->isExecutable())->toBeTrue();
});

it('transfère automatiquement une valeur source uniquement', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    $sourceValue = ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'À transférer',
    ]);

    $result = app(MergeClients::class)->handle($actor, $target, $source);

    expect($result->transferred['custom_fields'])->toBe(1)
        ->and($sourceValue->fresh()->client_id)->toBe($target->getKey())
        ->and($target->customFieldValues()->where('definition_id', $definition->getKey())->first()?->value_text)
        ->toBe('À transférer');
});

it('fusionne avec un champ obligatoire renseigné uniquement sur la source', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'Valeur source',
    ]);

    app(MergeClients::class)->handle($actor, $target, $source);

    expect($target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first()?->value_text)
        ->toBe('Valeur source');
});

it('fusionne avec un champ obligatoire renseigné uniquement sur la cible', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create([
        'value_text' => 'Valeur cible',
    ]);

    app(MergeClients::class)->handle($actor, $target, $source);

    expect($target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first()?->value_text)
        ->toBe('Valeur cible');
});

it('fusionne avec un champ obligatoire identique des deux côtés', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Commune']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Commune']);

    app(MergeClients::class)->handle($actor, $target, $source);

    expect($target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->count())->toBe(1)
        ->and($target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first()?->value_text)
        ->toBe('Commune');
});

it('fusionne après arbitrage source d’un champ obligatoire divergent', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Source']);

    app(MergeClients::class)->handle($actor, $target, $source, [[
        'key' => customFieldMergeKey($definition),
        'value' => 'source',
        'expected_target_value' => 'Cible',
        'expected_source_value' => 'Source',
    ]]);

    expect($target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first()?->value_text)
        ->toBe('Source');
});

it('fusionne après arbitrage cible d’un champ obligatoire divergent', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Source']);

    app(MergeClients::class)->handle($actor, $target, $source, [[
        'key' => customFieldMergeKey($definition),
        'value' => 'target',
        'expected_target_value' => 'Cible',
        'expected_source_value' => 'Source',
    ]]);

    expect($target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first()?->value_text)
        ->toBe('Cible');
});

it('refuse la fusion et n’écrit rien lorsqu’un champ obligatoire est vide des deux côtés', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    $targetSnapshot = $target->fresh()->getAttributes();
    $sourceSnapshot = $source->fresh()->getAttributes();

    expect(fn () => app(MergeClients::class)->handle($actor, $target, $source))
        ->toThrow(ValidationException::class, 'doit être renseigné sur la fiche cible');

    expect($target->fresh()->getAttributes())->toBe($targetSnapshot)
        ->and($source->fresh()->getAttributes())->toBe($sourceSnapshot)
        ->and(ClientCustomFieldValue::query()->count())->toBe(0)
        ->and($target->fresh()->customFieldValues()->count())->toBe(0);
});

it('fusionne avec des champs obligatoires faux et zéro', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->required()->create();
    $integer = ClientCustomFieldDefinition::factory()->integer()->required()->create();

    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($boolean)->create(['value_boolean' => false]);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($integer)->create(['value_integer' => 0]);

    app(MergeClients::class)->handle($actor, $target, $source);

    $values = $target->fresh()->customFieldValues()->get()->keyBy('definition_id');

    expect($values->get($boolean->getKey())->value_boolean)->toBeFalse()
        ->and($values->get($integer->getKey())->value_integer)->toBe(0);
});

it('refuse l’exécution si un champ obligatoire devient vide après la préparation', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create(['label' => 'Champ requis']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Valeur cible']);

    $plan = app(ClientMergePreflightService::class)->prepare($target, $source);

    ClientCustomFieldValue::query()
        ->where('client_id', $target->getKey())
        ->where('definition_id', $definition->getKey())
        ->delete();

    expect(fn () => app(MergeClients::class)->handle(
        $actor,
        $target,
        $source,
        [],
        $plan->fingerprint,
    ))->toThrow(ValidationException::class);

    expect(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull()
        ->and($target->fresh()->customFieldValues()->count())->toBe(0);
});

it('conserve la cible et retire la valeur source sur décision cible', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Source']);

    $key = customFieldMergeKey($definition);

    $result = app(MergeClients::class)->handle($actor, $target, $source, [[
        'key' => $key,
        'value' => 'target',
        'expected_target_value' => 'Cible',
        'expected_source_value' => 'Source',
    ]]);

    $targetValue = $target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first();

    expect($result->transferred['custom_fields'])->toBe(1)
        ->and($targetValue?->value_text)->toBe('Cible')
        ->and(ClientCustomFieldValue::query()->where('client_id', $source->getKey())->count())->toBe(0);
});

it('remplace la cible par la source sur décision source', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Source']);

    $key = customFieldMergeKey($definition);

    app(MergeClients::class)->handle($actor, $target, $source, [[
        'key' => $key,
        'value' => 'source',
        'expected_target_value' => 'Cible',
        'expected_source_value' => 'Source',
    ]]);

    $targetValue = $target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first();

    expect($targetValue?->value_text)->toBe('Source')
        ->and(ClientCustomFieldValue::query()->where('client_id', $source->getKey())->count())->toBe(0);
});

it('transfère les décimaux, faux et zéro sans perte', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $decimal = ClientCustomFieldDefinition::factory()->decimal()->create();
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->create();
    $integer = ClientCustomFieldDefinition::factory()->integer()->create();

    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($decimal)->create(['value_decimal' => '1234.5000']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($boolean)->create(['value_boolean' => false]);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($integer)->create(['value_integer' => 0]);

    app(MergeClients::class)->handle($actor, $target, $source);

    $values = $target->fresh()->customFieldValues()->get()->keyBy('definition_id');

    expect($values->get($decimal->getKey())->value_decimal)->toBe('1234.5000')
        ->and($values->get($boolean->getKey())->value_boolean)->toBeFalse()
        ->and($values->get($integer->getKey())->value_integer)->toBe(0);
});

it('refuse l’exécution si une valeur personnalisée change après le plan', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    $value = ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'Valeur initiale',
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

    expect(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull()
        ->and($value->fresh()->client_id)->toBe($source->getKey());
});

it('annule toute la fusion si le transfert d’une valeur personnalisée échoue', function (): void {
    $actor = customFieldMergeDirector();
    $target = customFieldMergeCompany('Cible');
    $source = customFieldMergeCompany('Cible');
    $definition = ClientCustomFieldDefinition::factory()->text()->create();

    $value = ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'Valeur à transférer',
    ]);

    $event = 'eloquent.updating: '.ClientCustomFieldValue::class;

    Event::listen($event, static function (): void {
        throw new RuntimeException('Échec simulé du transfert du champ personnalisé.');
    });

    try {
        expect(fn () => app(MergeClients::class)->handle($actor, $target, $source))
            ->toThrow(RuntimeException::class, 'Échec simulé du transfert du champ personnalisé.');
    } finally {
        Event::forget($event);
    }

    expect(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull()
        ->and($value->fresh()->client_id)->toBe($source->getKey())
        ->and($target->fresh()->customFieldValues()->count())->toBe(0);
});
