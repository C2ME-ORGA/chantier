<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('le schema client est présent sur MariaDB 10.11', function (): void {
    expect(DB::connection()->getDriverName())->toBeIn(['mysql', 'mariadb']);

    foreach ([
        'clients',
        'client_company_details',
        'client_individual_details',
        'client_establishments',
        'client_contacts',
        'client_contact_methods',
        'client_contact_functions',
        'client_contact_function_assignments',
        'client_addresses',
        'client_address_types',
        'client_address_type_assignments',
        'client_notes',
        'client_interactions',
        'client_custom_field_definitions',
        'client_custom_field_values',
        'client_commercial_conditions',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
});

test('les clés étrangères client et établissement sont présentes sur MariaDB', function (): void {
    $contactForeignKeys = DB::select(
        "SELECT COLUMN_NAME, REFERENCED_TABLE_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_contacts'
           AND REFERENCED_TABLE_NAME IS NOT NULL"
    );

    $addressForeignKeys = DB::select(
        "SELECT COLUMN_NAME, REFERENCED_TABLE_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_addresses'
           AND REFERENCED_TABLE_NAME IS NOT NULL"
    );

    expect(collect($contactForeignKeys)->pluck('COLUMN_NAME')->all())
        ->toContain('client_id', 'client_establishment_id')
        ->and(collect($addressForeignKeys)->pluck('COLUMN_NAME')->all())
        ->toContain('client_id', 'client_establishment_id');
});

test('les clés étrangères des interactions sont présentes sur MariaDB', function (): void {
    $foreignKeys = DB::select(
        "SELECT COLUMN_NAME, REFERENCED_TABLE_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_interactions'
           AND REFERENCED_TABLE_NAME IS NOT NULL"
    );

    expect(collect($foreignKeys)->pluck('REFERENCED_TABLE_NAME', 'COLUMN_NAME')->all())
        ->toMatchArray([
            'client_id' => 'clients',
            'contact_id' => 'client_contacts',
            'actor_user_id' => 'users',
        ]);
});

test('les identifiants techniques utilisent BIGINT UNSIGNED sur MariaDB', function (): void {
    $columns = DB::select(
        "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND ((TABLE_NAME = 'clients' AND COLUMN_NAME = 'id')
             OR (TABLE_NAME = 'client_company_details' AND COLUMN_NAME = 'client_id'))"
    );

    expect($columns)->toHaveCount(2);

    foreach ($columns as $column) {
        expect($column->DATA_TYPE)->toBe('bigint')
            ->and($column->COLUMN_TYPE)->toContain('unsigned');
    }
});
