<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function createClientForSchemaTest(string $type = 'company'): int
{
    return DB::table('clients')->insertGetId([
        'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
        'type' => $type,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

test('le referentiel client expose les tables attendues', function (): void {
    $tables = [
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
    ];

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    expect(Schema::hasColumns('client_contacts', ['client_id', 'client_establishment_id', 'is_primary']))
        ->toBeTrue()
        ->and(Schema::hasColumns('client_addresses', ['client_id', 'client_establishment_id']))
        ->toBeTrue()
        ->and(Schema::hasColumns('client_interactions', [
            'client_id',
            'contact_id',
            'category',
            'title',
            'description',
            'occurred_at',
            'actor_user_id',
        ]))
        ->toBeTrue();
});

test('les détails entreprise et particulier sont uniques par client', function (): void {
    $companyId = createClientForSchemaTest();
    $individualId = createClientForSchemaTest('individual');

    DB::table('client_company_details')->insert([
        'client_id' => $companyId,
        'legal_name' => 'C2ME Test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('client_individual_details')->insert([
        'client_id' => $individualId,
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(DB::table('client_company_details')->where('client_id', $companyId)->count())->toBe(1)
        ->and(DB::table('client_individual_details')->where('client_id', $individualId)->count())->toBe(1);
});

test('les associations de contacts et usages d adresses acceptent les relations multiples', function (): void {
    $clientId = createClientForSchemaTest();

    $contactId = DB::table('client_contacts')->insertGetId([
        'client_id' => $clientId,
        'last_name' => 'Martin',
        'is_primary' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $functionIds = [];
    foreach (['billing', 'management'] as $code) {
        $functionIds[] = DB::table('client_contact_functions')->insertGetId([
            'code' => $code,
            'name' => ucfirst($code),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    foreach ($functionIds as $functionId) {
        DB::table('client_contact_function_assignments')->insert([
            'client_contact_id' => $contactId,
            'client_contact_function_id' => $functionId,
            'is_primary' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $addressId = DB::table('client_addresses')->insertGetId([
        'client_id' => $clientId,
        'line_1' => '1 rue des Ateliers',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach (['billing', 'delivery'] as $code) {
        $typeId = DB::table('client_address_types')->insertGetId([
            'code' => $code,
            'name' => ucfirst($code),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('client_address_type_assignments')->insert([
            'client_address_id' => $addressId,
            'client_address_type_id' => $typeId,
            'is_primary' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(DB::table('client_contact_function_assignments')->where('client_contact_id', $contactId)->count())
        ->toBe(2)
        ->and(DB::table('client_address_type_assignments')->where('client_address_id', $addressId)->count())
        ->toBe(2);
});

test('la suppression de l auteur conserve la note et neutralise user_id', function (): void {
    $clientId = createClientForSchemaTest();
    $user = User::factory()->create();

    $noteId = DB::table('client_notes')->insertGetId([
        'client_id' => $clientId,
        'user_id' => $user->id,
        'content' => 'Compte rendu conservé après suppression du compte auteur.',
        'noted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $user->delete();

    $note = DB::table('client_notes')->find($noteId);

    expect($note)->not->toBeNull()
        ->and($note->user_id)->toBeNull()
        ->and($note->content)->toBe('Compte rendu conservé après suppression du compte auteur.');
});

test('les notes empêchent la suppression physique du client référencé', function (): void {
    $clientId = createClientForSchemaTest();

    DB::table('client_notes')->insert([
        'client_id' => $clientId,
        'content' => 'Note historique',
        'noted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => DB::table('clients')->where('id', $clientId)->delete())
        ->toThrow(QueryException::class, 'FOREIGN KEY constraint failed');
});

test('les interactions conservent leur auteur et empêchent la suppression du client', function (): void {
    $clientId = createClientForSchemaTest();
    $user = User::factory()->create();

    $interactionId = DB::table('client_interactions')->insertGetId([
        'client_id' => $clientId,
        'contact_id' => null,
        'category' => 'call',
        'title' => 'Appel historique',
        'description' => null,
        'occurred_at' => now(),
        'actor_user_id' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $user->delete();

    expect(DB::table('client_interactions')->where('id', $interactionId)->value('actor_user_id'))->toBeNull();

    expect(fn () => DB::table('clients')->where('id', $clientId)->delete())
        ->toThrow(QueryException::class, 'FOREIGN KEY constraint failed');
});
