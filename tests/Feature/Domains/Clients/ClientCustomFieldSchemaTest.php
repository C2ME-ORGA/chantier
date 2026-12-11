<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('crée les deux tables et leurs colonnes principales', function (): void {
    expect(Schema::hasTable('client_custom_field_definitions'))->toBeTrue()
        ->and(Schema::hasTable('client_custom_field_values'))->toBeTrue()
        ->and(Schema::hasColumns('client_custom_field_definitions', [
            'code',
            'label',
            'description',
            'type',
            'scope',
            'is_required',
            'is_active',
            'sort_order',
            'options',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('client_custom_field_values', [
            'client_id',
            'definition_id',
            'value_text',
            'value_integer',
            'value_decimal',
            'value_date',
            'value_boolean',
        ]))->toBeTrue();
});

it('refuse deux valeurs pour le même client et la même définition', function (): void {
    $client = Client::factory()->create();
    $definition = ClientCustomFieldDefinition::factory()->create();

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create();

    expect(fn () => ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create())
        ->toThrow(QueryException::class);
});

it('garantit qu’une valeur renseigne exactement une colonne typée', function (): void {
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
        'value_integer' => 12,
    ])))->toThrow(QueryException::class);

    $id = DB::table('client_custom_field_values')->insertGetId(array_merge($base, [
        'value_text' => 'texte',
    ]));

    expect(DB::table('client_custom_field_values')->where('id', $id)->count())->toBe(1);

    expect(fn () => DB::table('client_custom_field_values')->where('id', $id)->update([
        'value_text' => null,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('client_custom_field_values')->where('id', $id)->update([
        'value_integer' => 12,
    ]))->toThrow(QueryException::class);
});

it('empêche la suppression d’une définition utilisée et du client porteur', function (): void {
    $client = Client::factory()->create();
    $definition = ClientCustomFieldDefinition::factory()->create();

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($definition)->create();

    expect(fn () => DB::table('client_custom_field_definitions')->where('id', $definition->id)->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('clients')->where('id', $client->id)->delete())
        ->toThrow(QueryException::class);
});

it('autorise la suppression d’une définition sans valeur', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->create();

    $definition->delete();

    expect(ClientCustomFieldDefinition::query()->find($definition->id))->toBeNull();
});
