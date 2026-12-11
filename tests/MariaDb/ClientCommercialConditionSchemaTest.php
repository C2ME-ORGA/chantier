<?php

use Illuminate\Support\Facades\DB;

/**
 * @return array<string, object>
 */
function chan101CommercialConditionColumns(): array
{
    $columns = DB::select(
        "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, NUMERIC_PRECISION, NUMERIC_SCALE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_commercial_conditions'"
    );

    return collect($columns)->keyBy(static fn (object $column): string => $column->COLUMN_NAME)->all();
}

it('crée la table des conditions commerciales avec les types et précisions attendus sur MariaDB', function (): void {
    $columns = chan101CommercialConditionColumns();

    expect(array_keys($columns))->toContain(
        'id',
        'client_id',
        'payment_term_days',
        'payment_due_rule',
        'payment_method',
        'billing_address_id',
        'late_payment_penalty_rate',
        'recovery_fee_amount',
        'discount_type',
        'discount_value',
        'pricing_category',
        'currency',
        'billing_notes',
        'commercial_notes',
        'created_at',
        'updated_at',
    )
        ->and($columns['client_id']->COLUMN_TYPE)->toContain('bigint')->toContain('unsigned')
        ->and($columns['payment_term_days']->COLUMN_TYPE)->toContain('int')->toContain('unsigned')
        ->and($columns['payment_due_rule']->COLUMN_TYPE)->toBe('varchar(20)')
        ->and($columns['payment_method']->COLUMN_TYPE)->toBe('varchar(50)')
        ->and($columns['billing_address_id']->COLUMN_TYPE)->toContain('bigint')->toContain('unsigned')
        ->and($columns['late_payment_penalty_rate']->COLUMN_TYPE)->toBe('decimal(5,2)')
        ->and($columns['recovery_fee_amount']->COLUMN_TYPE)->toBe('decimal(15,2)')
        ->and($columns['discount_type']->COLUMN_TYPE)->toBe('varchar(20)')
        ->and($columns['discount_value']->COLUMN_TYPE)->toBe('decimal(15,2)')
        ->and($columns['pricing_category']->COLUMN_TYPE)->toBe('varchar(100)')
        ->and($columns['currency']->COLUMN_TYPE)->toBe('char(3)')
        ->and($columns['billing_notes']->COLUMN_TYPE)->toBe('text')
        ->and($columns['commercial_notes']->COLUMN_TYPE)->toBe('text');
});

it('rend nullables les champs facultatifs et impose le client et la devise sur MariaDB', function (): void {
    $columns = chan101CommercialConditionColumns();

    expect($columns['client_id']->IS_NULLABLE)->toBe('NO')
        ->and($columns['currency']->IS_NULLABLE)->toBe('NO')
        ->and($columns['currency']->COLUMN_DEFAULT)->toContain('EUR')
        ->and($columns['payment_term_days']->IS_NULLABLE)->toBe('YES')
        ->and($columns['payment_due_rule']->IS_NULLABLE)->toBe('YES')
        ->and($columns['payment_method']->IS_NULLABLE)->toBe('YES')
        ->and($columns['billing_address_id']->IS_NULLABLE)->toBe('YES')
        ->and($columns['late_payment_penalty_rate']->IS_NULLABLE)->toBe('YES')
        ->and($columns['recovery_fee_amount']->IS_NULLABLE)->toBe('YES')
        ->and($columns['discount_type']->IS_NULLABLE)->toBe('YES')
        ->and($columns['discount_value']->IS_NULLABLE)->toBe('YES')
        ->and($columns['pricing_category']->IS_NULLABLE)->toBe('YES')
        ->and($columns['billing_notes']->IS_NULLABLE)->toBe('YES')
        ->and($columns['commercial_notes']->IS_NULLABLE)->toBe('YES');
});

it('déclare les clés étrangères et leurs règles de suppression sur MariaDB', function (): void {
    $foreignKeys = DB::select(
        "SELECT COLUMN_NAME, REFERENCED_TABLE_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_commercial_conditions'
           AND REFERENCED_TABLE_NAME IS NOT NULL"
    );

    $foreignKeyMap = collect($foreignKeys)->mapWithKeys(
        static fn (object $foreignKey): array => [
            $foreignKey->COLUMN_NAME => $foreignKey->REFERENCED_TABLE_NAME,
        ],
    );

    expect($foreignKeyMap['client_id'])->toBe('clients')
        ->and($foreignKeyMap['billing_address_id'])->toBe('client_addresses');

    $deleteRules = DB::select(
        "SELECT REFERENCED_TABLE_NAME, DELETE_RULE
         FROM information_schema.REFERENTIAL_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_commercial_conditions'"
    );

    $deleteRuleMap = collect($deleteRules)->mapWithKeys(
        static fn (object $constraint): array => [
            $constraint->REFERENCED_TABLE_NAME => $constraint->DELETE_RULE,
        ],
    );

    expect($deleteRuleMap['clients'])->toBeIn(['RESTRICT', 'NO ACTION'])
        ->and($deleteRuleMap['client_addresses'])->toBe('SET NULL');
});

it('garantit une seule fiche de conditions par client sur MariaDB', function (): void {
    $index = DB::select(
        "SELECT COLUMN_NAME, NON_UNIQUE
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'client_commercial_conditions'
           AND INDEX_NAME = 'client_commercial_conditions_client_id_unique'
         ORDER BY SEQ_IN_INDEX"
    );

    expect($index)->toHaveCount(1)
        ->and($index[0]->COLUMN_NAME)->toBe('client_id')
        ->and((int) $index[0]->NON_UNIQUE)->toBe(0);
});
