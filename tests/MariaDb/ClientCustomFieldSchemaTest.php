<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('crée les tables et les types de colonnes attendus sur le moteur SQL', function (): void {
    $columns = DB::select(
        "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('client_custom_field_definitions', 'client_custom_field_values')"
    );

    $map = collect($columns)->keyBy(
        static fn (object $column): string => $column->TABLE_NAME.'.'.$column->COLUMN_NAME,
    );

    expect($map->has('client_custom_field_definitions.code'))->toBeTrue()
        ->and($map['client_custom_field_definitions.code']->DATA_TYPE)->toBe('varchar')
        ->and((int) $map['client_custom_field_definitions.code']->CHARACTER_MAXIMUM_LENGTH)->toBe(64)
        ->and($map['client_custom_field_definitions.label']->DATA_TYPE)->toBe('varchar')
        ->and($map['client_custom_field_definitions.type']->DATA_TYPE)->toBe('varchar')
        ->and($map['client_custom_field_definitions.scope']->DATA_TYPE)->toBe('varchar')
        ->and($map['client_custom_field_definitions.options']->DATA_TYPE)->toBeIn(['json', 'longtext'])
        ->and($map['client_custom_field_values.value_text']->DATA_TYPE)->toBe('longtext')
        ->and($map['client_custom_field_values.value_integer']->DATA_TYPE)->toBe('bigint')
        ->and($map['client_custom_field_values.value_decimal']->DATA_TYPE)->toBe('decimal')
        ->and((int) $map['client_custom_field_values.value_decimal']->NUMERIC_PRECISION)->toBe(18)
        ->and((int) $map['client_custom_field_values.value_decimal']->NUMERIC_SCALE)->toBe(4)
        ->and($map['client_custom_field_values.value_date']->DATA_TYPE)->toBe('date')
        ->and($map['client_custom_field_values.value_boolean']->DATA_TYPE)->toBe('tinyint');
});

it('déclare les clés étrangères restrictives et l’unicité client/définition', function (): void {
    $foreignKeys = DB::select(
        "SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_custom_field_values'
           AND REFERENCED_TABLE_NAME IS NOT NULL"
    );

    $foreignKeyMap = collect($foreignKeys)->mapWithKeys(
        static fn (object $foreignKey): array => [
            $foreignKey->TABLE_NAME.'.'.$foreignKey->COLUMN_NAME => $foreignKey->REFERENCED_TABLE_NAME,
        ],
    );

    expect($foreignKeyMap['client_custom_field_values.client_id'])->toBe('clients')
        ->and($foreignKeyMap['client_custom_field_values.definition_id'])->toBe('client_custom_field_definitions');

    $deleteRules = DB::select(
        "SELECT DELETE_RULE
         FROM information_schema.REFERENTIAL_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_custom_field_values'"
    );

    expect(collect($deleteRules)->pluck('DELETE_RULE')->every(
        static fn (string $rule): bool => in_array($rule, ['RESTRICT', 'NO ACTION'], true),
    ))->toBeTrue();

    $index = DB::select(
        "SELECT COLUMN_NAME, NON_UNIQUE
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_custom_field_values'
           AND INDEX_NAME = 'client_custom_field_values_client_definition_unique'
         ORDER BY SEQ_IN_INDEX"
    );

    expect(collect($index)->pluck('COLUMN_NAME')->all())->toBe(['client_id', 'definition_id'])
        ->and(collect($index)->map(static fn (object $row): int => (int) $row->NON_UNIQUE)->unique()->all())
        ->toBe([0]);
});

it('applique la contrainte d’une seule colonne typée renseignée', function (): void {
    $checks = DB::select(
        "SELECT CONSTRAINT_NAME
         FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_custom_field_values'
           AND CONSTRAINT_TYPE = 'CHECK'"
    );

    expect(collect($checks)->pluck('CONSTRAINT_NAME'))
        ->toContain('client_custom_field_values_single_value_check');

    $client = Client::factory()->create();
    $definition = ClientCustomFieldDefinition::factory()->create();

    $base = [
        'client_id' => $client->id,
        'definition_id' => $definition->id,
        'value_text' => null,
        'value_integer' => null,
        'value_decimal' => null,
        'value_date' => null,
        'value_boolean' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ];

    expect(fn () => DB::table('client_custom_field_values')->insert($base))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('client_custom_field_values')->insert(array_merge($base, [
        'value_text' => 'texte',
        'value_integer' => 1,
    ])))->toThrow(QueryException::class);

    $id = DB::table('client_custom_field_values')->insertGetId(array_merge($base, [
        'value_text' => 'texte',
    ]));

    expect(fn () => DB::table('client_custom_field_values')->where('id', $id)->update([
        'value_text' => null,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('client_custom_field_values')->where('id', $id)->update([
        'value_integer' => 1,
    ]))->toThrow(QueryException::class);
});

it('empêche la suppression d’une définition ou d’un client utilisé', function (): void {
    $client = Client::factory()->create();
    $definition = ClientCustomFieldDefinition::factory()->create();

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create();

    expect(fn () => DB::table('client_custom_field_definitions')->where('id', $definition->id)->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('clients')->where('id', $client->id)->delete())
        ->toThrow(QueryException::class);
});

it('conserve les options JSON et la précision décimale sur le moteur SQL', function (): void {
    $definition = ClientCustomFieldDefinition::factory()
        ->select([
            ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
            ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
        ])
        ->create();

    expect($definition->fresh()->options)->toEqual([
        ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
    ]);

    $value = ClientCustomFieldValue::factory()
        ->forDefinition(ClientCustomFieldDefinition::factory()->decimal()->create())
        ->create(['value_decimal' => '12345678901234.5678']);

    expect($value->fresh()->value_decimal)->toBe('12345678901234.5678');
});
