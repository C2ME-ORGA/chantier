<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Services\ClientCustomFieldRequirementValidator;

it('compte les valeurs textuelles vides ou blanches comme manquantes sur MariaDB', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->text()->required()->create();

    $blank = Client::factory()->create(['type' => 'company']);
    $complete = Client::factory()->create(['type' => 'company']);

    ClientCustomFieldValue::factory()->forClient($blank)->forDefinition($definition)->create([
        'value_text' => '   ',
    ]);
    ClientCustomFieldValue::factory()->forClient($complete)->forDefinition($definition)->create([
        'value_text' => '  Valeur présente  ',
    ]);

    $validator = app(ClientCustomFieldRequirementValidator::class);

    expect($validator->missingClientCount($definition))->toBe(1);
});
