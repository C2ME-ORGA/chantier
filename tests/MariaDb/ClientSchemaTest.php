<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('le schema client est présent sur MariaDB 10.11', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql');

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
