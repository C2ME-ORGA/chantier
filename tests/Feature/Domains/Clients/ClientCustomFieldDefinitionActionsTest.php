<?php

use App\Domains\Clients\Actions\CreateClientCustomFieldDefinition;
use App\Domains\Clients\Actions\DeleteClientCustomFieldDefinition;
use App\Domains\Clients\Actions\UpdateClientCustomFieldDefinition;
use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function customFieldDefinitionDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function customFieldDefinitionSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('SA');

    return $user;
}

function customFieldDefinitionAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

function customFieldDefinitionInput(array $overrides = []): array
{
    return array_merge([
        'label' => 'Numéro de contrat',
        'type' => 'text',
        'description' => 'Référence interne du contrat',
        'scope' => 'all',
        'is_required' => false,
        'is_active' => true,
        'sort_order' => 0,
    ], $overrides);
}

it('crée une définition et génère le code technique depuis le libellé', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(['sort_order' => 3, 'is_required' => true]),
    );

    expect($definition->code)->toBe('numero_de_contrat')
        ->and($definition->label)->toBe('Numéro de contrat')
        ->and($definition->description)->toBe('Référence interne du contrat')
        ->and($definition->type)->toBe(ClientCustomFieldType::Text)
        ->and($definition->scope)->toBe(ClientCustomFieldScope::All)
        ->and($definition->is_required)->toBeTrue()
        ->and($definition->is_active)->toBeTrue()
        ->and($definition->sort_order)->toBe(3);

    $this->assertDatabaseHas('client_custom_field_definitions', [
        'code' => 'numero_de_contrat',
        'label' => 'Numéro de contrat',
        'type' => 'text',
        'scope' => 'all',
    ]);
});

it('autorise SA à gérer les définitions', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionSuperAdmin(),
        customFieldDefinitionInput(['label' => 'Champ SA']),
    );

    expect($definition->code)->toBe('champ_sa');
});

it('préfixe un libellé exclusivement numérique pour produire un code non numérique', function (): void {
    $create = app(CreateClientCustomFieldDefinition::class);

    $first = $create->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(['label' => '2024']),
    );

    $second = $create->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(['label' => '2024']),
    );

    expect($first->code)->toBe('champ_2024')
        ->and($second->code)->toBe('champ_2024_2')
        ->and(ctype_digit($first->code))->toBeFalse()
        ->and(ctype_digit($second->code))->toBeFalse();
});

it('refuse ADM sur la gestion des définitions', function (): void {
    expect(fn () => app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionAdmin(),
        customFieldDefinitionInput(),
    ))->toThrow(AuthorizationException::class);

    expect(ClientCustomFieldDefinition::query()->count())->toBe(0);
});

it('translitère les accents et produit un identifiant en minuscules avec des underscores', function (): void {
    $create = app(CreateClientCustomFieldDefinition::class);

    $first = $create->handle(customFieldDefinitionDirector(), customFieldDefinitionInput([
        'label' => 'Décès / Naissance',
    ]));

    $second = $create->handle(customFieldDefinitionDirector(), customFieldDefinitionInput([
        'label' => 'Libellé à l’étranger',
    ]));

    expect($first->code)->toBe('deces_naissance')
        ->and($second->code)->toBe('libelle_a_l_etranger');
});

it('ajoute un suffixe croissant lorsque le code généré existe déjà', function (): void {
    $create = app(CreateClientCustomFieldDefinition::class);
    $codes = [];

    foreach (['Numéro de contrat', 'NUMERO DE CONTRAT', 'Numéro de contrat'] as $label) {
        $codes[] = $create->handle(
            customFieldDefinitionDirector(),
            customFieldDefinitionInput(['label' => $label]),
        )->code;
    }

    expect($codes)->toBe([
        'numero_de_contrat',
        'numero_de_contrat_2',
        'numero_de_contrat_3',
    ]);
});

it('conserve le code technique lorsque le libellé est modifié', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(),
    );

    $updated = app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['label' => 'Référence contractuelle'],
    );

    expect($updated->code)->toBe('numero_de_contrat')
        ->and($updated->label)->toBe('Référence contractuelle');
});

it('interdit la modification du code technique côté serveur', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(),
    );

    expect(fn () => $definition->update(['code' => 'code_detourne']))
        ->toThrow(ValidationException::class, 'Le code technique d’un champ personnalisé ne peut pas être modifié.');

    expect(fn () => app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['code' => 'code_detourne'],
    ))->toThrow(ValidationException::class);

    expect($definition->fresh()->code)->toBe('numero_de_contrat');
});

it('refuse la modification du type lorsqu’une valeur existe', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(),
    );

    ClientCustomFieldValue::factory()->forDefinition($definition)->create();

    expect(fn () => app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['type' => 'integer'],
    ))->toThrow(ValidationException::class, 'Le type d’un champ personnalisé possédant déjà des valeurs ne peut pas être modifié. Désactivez ce champ et créez-en un nouveau.');

    expect($definition->fresh()->type)->toBe(ClientCustomFieldType::Text)
        ->and(ClientCustomFieldValue::query()->count())->toBe(1);
});

it('autorise la modification du type lorsqu’aucune valeur n’existe', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(),
    );

    $updated = app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['type' => 'integer'],
    );

    expect($updated->type)->toBe(ClientCustomFieldType::Integer)
        ->and($updated->options)->toBeNull();
});

it('conserve les options stockées lors d’un changement de type', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'industrie', 'label' => 'Industrie'],
            ],
        ]),
    );

    $updated = app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['type' => 'text'],
    );

    expect($updated->type)->toBe(ClientCustomFieldType::Text)
        ->and($updated->optionList())->toHaveCount(2)
        ->and($updated->optionList()[0]->value)->toBe('btp')
        ->and($updated->optionList()[1]->value)->toBe('industrie');
});

it('désactive une définition sans supprimer ses valeurs', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(),
    );

    $value = ClientCustomFieldValue::factory()->forDefinition($definition)->create();

    $updated = app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['is_active' => false],
    );

    expect($updated->is_active)->toBeFalse()
        ->and(ClientCustomFieldValue::query()->whereKey($value->getKey())->exists())->toBeTrue()
        ->and($updated->values()->count())->toBe(1);
});

it('refuse la suppression physique d’une définition utilisée', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(),
    );

    $value = ClientCustomFieldValue::factory()->forDefinition($definition)->create();

    expect(fn () => app(DeleteClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
    ))->toThrow(ValidationException::class, 'Ce champ personnalisé possède des valeurs : la suppression est interdite. Désactivez-le pour préserver les données existantes.');

    expect(ClientCustomFieldDefinition::query()->whereKey($definition->getKey())->exists())->toBeTrue()
        ->and(ClientCustomFieldValue::query()->whereKey($value->getKey())->exists())->toBeTrue();
});

it('autorise la suppression physique d’une définition sans valeur', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput(),
    );

    $deleted = app(DeleteClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
    );

    expect($deleted)->toBeTrue()
        ->and(ClientCustomFieldDefinition::query()->whereKey($definition->getKey())->exists())->toBeFalse();
});

it('crée les options d’une liste de choix dans l’ordre soumis', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
            ],
        ]),
    );

    expect($definition->options)->toBe([
        ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
    ])->and($definition->optionList())->toHaveCount(2);
});

it('met à jour les options en conservant l’ordre et les valeurs déjà utilisées', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'industrie', 'label' => 'Industrie'],
            ],
        ]),
    );

    $value = ClientCustomFieldValue::factory()->forDefinition($definition)->create();

    $updated = app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        [
            'options' => [
                ['value' => 'btp', 'label' => 'BTP rénové', 'is_active' => false],
                ['value' => 'services', 'label' => 'Services'],
            ],
        ],
    );

    expect($updated->options)->toBe([
        ['value' => 'btp', 'label' => 'BTP rénové', 'is_active' => false],
        ['value' => 'services', 'label' => 'Services', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
    ])->and($value->fresh()->value_text)->toBe('btp');
});

it('conserve une option utilisée lorsqu’elle est retirée de la configuration', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'industrie', 'label' => 'Industrie'],
            ],
        ]),
    );

    $value = ClientCustomFieldValue::factory()->forDefinition($definition)->create();

    $updated = app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['options' => [['value' => 'industrie', 'label' => 'Industrie']]],
    );

    expect($updated->optionList())->toHaveCount(2)
        ->and($updated->optionList()[0]->value)->toBe('industrie')
        ->and($updated->optionList()[1]->value)->toBe('btp')
        ->and($updated->optionList()[1]->isActive)->toBeFalse()
        ->and($value->fresh()->value_text)->toBe('btp')
        ->and($definition->fresh()->optionLabel('btp'))->toBe('BTP');
});

it('conserve une option inutilisée lorsqu’elle est retirée de la configuration', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'industrie', 'label' => 'Industrie'],
            ],
        ]),
    );

    $updated = app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['options' => [['value' => 'btp', 'label' => 'BTP rénové']]],
    );

    expect($updated->optionList())->toHaveCount(2)
        ->and($updated->optionList()[0]->value)->toBe('btp')
        ->and($updated->optionList()[0]->label)->toBe('BTP rénové')
        ->and($updated->optionList()[0]->isActive)->toBeTrue()
        ->and($updated->optionList()[1]->value)->toBe('industrie')
        ->and($updated->optionList()[1]->isActive)->toBeFalse();
});

it('refuse deux options partageant la même valeur technique', function (): void {
    expect(fn () => app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'btp', 'label' => 'BTP bis'],
            ],
        ]),
    ))->toThrow(ValidationException::class);

    expect(ClientCustomFieldDefinition::query()->count())->toBe(0);
});

it('refuse des options sur un type qui n’est pas une liste de choix', function (): void {
    expect(fn () => app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'type' => 'text',
            'options' => [['value' => 'btp', 'label' => 'BTP']],
        ]),
    ))->toThrow(ValidationException::class);

    expect(ClientCustomFieldDefinition::query()->count())->toBe(0);
});

it('réessaie avec un suffixe différent après une collision concurrente de code', function (): void {
    $inserted = false;
    $event = 'eloquent.creating: '.ClientCustomFieldDefinition::class;

    Event::listen($event, function (ClientCustomFieldDefinition $definition) use (&$inserted): void {
        if ($inserted) {
            return;
        }

        $inserted = true;

        DB::table('client_custom_field_definitions')->insert([
            'code' => $definition->code,
            'label' => 'Création concurrente',
            'description' => null,
            'type' => 'text',
            'scope' => 'all',
            'is_required' => false,
            'is_active' => true,
            'sort_order' => 0,
            'options' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        $definition = app(CreateClientCustomFieldDefinition::class)->handle(
            customFieldDefinitionDirector(),
            customFieldDefinitionInput(),
        );
    } finally {
        Event::forget($event);
    }

    expect($definition->code)->toBe('numero_de_contrat_2')
        ->and(ClientCustomFieldDefinition::query()->count())->toBe(1);
});

it('échoue avec une erreur métier après le nombre maximal de tentatives de code', function (): void {
    $event = 'eloquent.creating: '.ClientCustomFieldDefinition::class;

    Event::listen($event, function (ClientCustomFieldDefinition $definition): void {
        DB::table('client_custom_field_definitions')->insert([
            'code' => $definition->code,
            'label' => 'Création concurrente permanente',
            'description' => null,
            'type' => 'text',
            'scope' => 'all',
            'is_required' => false,
            'is_active' => true,
            'sort_order' => 0,
            'options' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        expect(fn () => app(CreateClientCustomFieldDefinition::class)->handle(
            customFieldDefinitionDirector(),
            customFieldDefinitionInput(),
        ))->toThrow(
            ValidationException::class,
            'Le code technique du champ personnalisé n’a pas pu être généré de manière unique après plusieurs tentatives. Réessayez.',
        );
    } finally {
        Event::forget($event);
    }

    expect(ClientCustomFieldDefinition::query()->count())->toBe(0);
});

it('refuse une nouvelle option qui réutilise la valeur d’une option conservée', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'industrie', 'label' => 'Industrie'],
            ],
        ]),
    );

    expect(fn () => app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['options' => [
            ['value' => 'btp', 'label' => 'BTP'],
            ['value' => 'btp', 'label' => 'BTP bis'],
        ]],
    ))->toThrow(ValidationException::class);

    expect($definition->fresh()->options)->toHaveCount(2);
});

it('refuse une modification forgée de la valeur technique d’une option existante', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'industrie', 'label' => 'Industrie'],
            ],
        ]),
    );

    expect(fn () => app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['options' => [
            ['value' => 'btp_modifie', 'label' => 'BTP', 'original_value' => 'btp'],
            ['value' => 'industrie', 'label' => 'Industrie', 'original_value' => 'industrie'],
        ]],
    ))->toThrow(ValidationException::class);

    $definition->refresh();

    expect($definition->optionList())->toHaveCount(2)
        ->and($definition->optionList()[0]->value)->toBe('btp')
        ->and($definition->optionList()[0]->label)->toBe('BTP')
        ->and($definition->optionList()[1]->value)->toBe('industrie');
});

it('conserve la valeur technique et permet de désactiver une option existante', function (): void {
    $definition = app(CreateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        customFieldDefinitionInput([
            'label' => 'Secteur',
            'type' => 'select',
            'options' => [
                ['value' => 'btp', 'label' => 'BTP'],
                ['value' => 'industrie', 'label' => 'Industrie'],
            ],
        ]),
    );

    $updated = app(UpdateClientCustomFieldDefinition::class)->handle(
        customFieldDefinitionDirector(),
        $definition,
        ['options' => [
            ['value' => 'btp', 'label' => 'BTP rénové', 'is_active' => false, 'original_value' => 'btp'],
            ['value' => 'industrie', 'label' => 'Industrie', 'original_value' => 'industrie'],
        ]],
    );

    expect($updated->optionList()[0]->value)->toBe('btp')
        ->and($updated->optionList()[0]->label)->toBe('BTP rénové')
        ->and($updated->optionList()[0]->isActive)->toBeFalse()
        ->and($updated->optionList()[1]->value)->toBe('industrie')
        ->and($updated->optionList()[1]->isActive)->toBeTrue();
});
