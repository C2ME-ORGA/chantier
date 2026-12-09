<?php

use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

it('expose les relations entre client, définition et valeur', function (): void {
    $definition = ClientCustomFieldDefinition::factory()
        ->select([
            ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
            ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
        ])
        ->forCompany()
        ->required()
        ->create();

    $client = Client::factory()->create();
    $value = ClientCustomFieldValue::factory()
        ->forClient($client)
        ->forDefinition($definition)
        ->create();

    expect($client->customFieldValues->first()->is($value))->toBeTrue()
        ->and($definition->values->first()->is($value))->toBeTrue()
        ->and($value->client->is($client))->toBeTrue()
        ->and($value->definition->is($definition))->toBeTrue();
});

it('caste les attributs de définition et conserve les options JSON', function (): void {
    $definition = ClientCustomFieldDefinition::factory()
        ->select([
            ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
            ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
        ])
        ->forCompany()
        ->required()
        ->create();

    expect($definition->type)->toBe(ClientCustomFieldType::Select)
        ->and($definition->scope)->toBe(ClientCustomFieldScope::Company)
        ->and($definition->is_required)->toBeTrue()
        ->and($definition->is_active)->toBeTrue()
        ->and($definition->sort_order)->toBeInt()
        ->and($definition->options)->toEqual([
            ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
            ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
        ])
        ->and($definition->optionLabel('btp'))->toBe('BTP')
        ->and($definition->optionLabel('inconnu'))->toBeNull()
        ->and($definition->optionList())->toHaveCount(2)
        ->and($definition->optionList()[1]->isActive)->toBeFalse();
});

it('caste les cinq colonnes typées de valeur', function (): void {
    $integer = ClientCustomFieldValue::factory()
        ->forDefinition(ClientCustomFieldDefinition::factory()->integer()->create())
        ->create();

    $decimal = ClientCustomFieldValue::factory()
        ->forDefinition(ClientCustomFieldDefinition::factory()->decimal()->create())
        ->create();

    $date = ClientCustomFieldValue::factory()
        ->forDefinition(ClientCustomFieldDefinition::factory()->date()->create())
        ->create();

    $boolean = ClientCustomFieldValue::factory()
        ->forDefinition(ClientCustomFieldDefinition::factory()->boolean()->create())
        ->create();

    $text = ClientCustomFieldValue::factory()
        ->forDefinition(ClientCustomFieldDefinition::factory()->longText()->create())
        ->create();

    expect($integer->value_integer)->toBeInt()
        ->and($decimal->value_decimal)->toBeString()
        ->and($date->value_date)->toBeInstanceOf(CarbonInterface::class)
        ->and($boolean->value_boolean)->toBeBool()
        ->and($text->value_text)->toBeString();
});

it('refuse une valeur rattachée à un client archivé', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(fn () => ClientCustomFieldValue::factory()->forClient($client)->create())
        ->toThrow(ValidationException::class);
});

it('transfère une valeur vers un autre client pour la fusion', function (): void {
    $source = Client::factory()->create();
    $target = Client::factory()->create();
    $value = ClientCustomFieldValue::factory()->forClient($source)->create();

    $value->transferOwnershipToClient($target);

    expect($value->fresh()->client_id)->toBe($target->id);
});
