<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Filament\Pages\ClientMergePage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function customFieldMergeUiDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function customFieldMergeUiCompany(string $legalName = 'Société Fusion Champs'): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

function customFieldMergeUiPage(Client $target, Client $source, User $actor): mixed
{
    return Livewire::actingAs($actor)
        ->test(ClientMergePage::class, [
            'target' => $target->getKey(),
            'source' => $source->getKey(),
        ])
        ->call('preview');
}

it('affiche et arbitre un conflit de champ personnalisé dans la fusion', function (): void {
    $actor = customFieldMergeUiDirector();
    $target = customFieldMergeUiCompany();
    $source = customFieldMergeUiCompany();
    $definition = ClientCustomFieldDefinition::factory()->text()->create(['label' => 'Numéro de contrat']);

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Contrat cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Contrat source']);

    $key = 'custom_field:'.$definition->getKey();

    $component = customFieldMergeUiPage($target, $source, $actor)
        ->assertSee('Numéro de contrat')
        ->assertSee('Texte court')
        ->assertSee('Contrat cible')
        ->assertSee('Contrat source')
        ->assertSee('Divergent')
        ->assertSee('Conserver la cible')
        ->assertSee('Reprendre la source');

    $component
        ->call('chooseField', $key, 'source')
        ->call('openConfirmation')
        ->assertSet('step', 'confirm')
        ->set('confirmationChecked', true)
        ->call('merge')
        ->assertSet('step', 'result')
        ->assertNotified('Fusion réalisée');

    $targetValue = $target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first();

    expect($targetValue?->value_text)->toBe('Contrat source')
        ->and(Client::withArchived()->find($source->getKey())->merged_into_client_id)->toBe($target->getKey());
});

it('affiche le transfert automatique d’une valeur uniquement présente sur la source', function (): void {
    $actor = customFieldMergeUiDirector();
    $target = customFieldMergeUiCompany();
    $source = customFieldMergeUiCompany();
    $definition = ClientCustomFieldDefinition::factory()->select([
        ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
    ])->create(['label' => 'Secteur']);

    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create([
        'value_text' => 'industrie',
    ]);

    customFieldMergeUiPage($target, $source, $actor)
        ->assertSee('Secteur')
        ->assertSee('Liste de choix')
        ->assertSee('Industrie')
        ->assertSee('Transfert automatique')
        ->call('openConfirmation')
        ->assertSet('step', 'confirm')
        ->set('confirmationChecked', true)
        ->call('merge')
        ->assertSet('step', 'result');

    $targetValue = $target->fresh()->customFieldValues()->where('definition_id', $definition->getKey())->first();

    expect($targetValue?->value_text)->toBe('industrie');
});
