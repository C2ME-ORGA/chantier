<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Filament\Pages\ClientCustomFieldDefinitionsPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function customFieldAdminUser(string $role = 'DIR'): User
{
    $user = User::factory()->create();
    $user->assignRole($role);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function customFieldAdminPayload(array $overrides = []): array
{
    return array_merge([
        'label' => 'Numéro de contrat',
        'description' => 'Référence interne du contrat',
        'type' => 'text',
        'scope' => 'all',
        'is_required' => false,
        'is_active' => true,
        'sort_order' => 0,
        'options' => [],
    ], $overrides);
}

it('autorise DIR et SA à accéder à l’administration des définitions', function (): void {
    foreach (['DIR', 'SA'] as $role) {
        $user = customFieldAdminUser($role);
        $this->actingAs($user);

        expect(ClientCustomFieldDefinitionsPage::canAccess())->toBeTrue();

        $this->get(ClientCustomFieldDefinitionsPage::getUrl())
            ->assertOk()
            ->assertSee('Champs personnalisés des clients');
    }
});

it('refuse ADM sur l’administration des définitions', function (): void {
    $user = customFieldAdminUser('ADM');
    $this->actingAs($user);

    expect(ClientCustomFieldDefinitionsPage::canAccess())->toBeFalse();

    $this->get(ClientCustomFieldDefinitionsPage::getUrl())
        ->assertForbidden();

    Livewire::actingAs($user)
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->assertForbidden();
});

it('crée une définition depuis l’administration avec un code généré', function (): void {
    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->callAction('createDefinition', data: customFieldAdminPayload([
            'sort_order' => 4,
            'is_required' => true,
        ]))
        ->assertHasNoActionErrors()
        ->assertNotified('Champ personnalisé créé');

    $definition = ClientCustomFieldDefinition::query()->sole();

    expect($definition->code)->toBe('numero_de_contrat')
        ->and($definition->label)->toBe('Numéro de contrat')
        ->and($definition->description)->toBe('Référence interne du contrat')
        ->and($definition->is_required)->toBeTrue()
        ->and($definition->sort_order)->toBe(4);
});

it('affiche un avertissement avant de rendre un champ existant obligatoire', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => 'champ_a_regulariser',
        'label' => 'Champ à régulariser',
        'is_required' => false,
    ]);

    $complete = Client::factory()->create(['type' => 'company']);
    Client::factory()->create(['type' => 'company']);
    Client::factory()->create(['type' => 'individual']);

    ClientCustomFieldValue::factory()->forClient($complete)->forDefinition($definition)->create([
        'value_text' => 'Valeur présente',
    ]);

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->mountAction(TestAction::make('editDefinition')->table($definition))
        ->assertActionDataSet(['is_required' => false])
        ->assertMountedActionModalDontSee('2 clients de ce périmètre')
        ->setActionData(['is_required' => true])
        ->assertMountedActionModalSee('2 clients de ce périmètre')
        ->assertMountedActionModalSee('modification ou leur fusion');
});

it('n’affiche pas d’avertissement lors de la création d’un champ facultatif', function (): void {
    Client::factory()->create(['type' => 'company']);
    Client::factory()->create(['type' => 'individual']);

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->mountAction('createDefinition')
        ->assertActionDataSet(['is_required' => false])
        ->assertMountedActionModalDontSee('Activation du caractère obligatoire');
});

it('affiche un avertissement lors de la création d’un champ obligatoire', function (): void {
    Client::factory()->count(2)->create(['type' => 'company']);
    Client::factory()->create(['type' => 'individual']);

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->mountAction('createDefinition')
        ->assertMountedActionModalDontSee('3 clients de ce périmètre')
        ->fillForm(['is_required' => true])
        ->assertMountedActionModalSee('3 clients de ce périmètre')
        ->assertMountedActionModalSee('n’ont pas de valeur valide pour ce champ')
        ->assertMountedActionModalSee('leur modification ou leur fusion');
});

it('recalcule le nombre de clients concernés quand le périmètre change à la création', function (): void {
    Client::factory()->count(2)->create(['type' => 'company']);
    Client::factory()->count(3)->create(['type' => 'individual']);

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->mountAction('createDefinition')
        ->fillForm(['is_required' => true])
        ->assertMountedActionModalSee('5 clients de ce périmètre')
        ->fillForm(['scope' => 'company'])
        ->assertMountedActionModalSee('2 clients de ce périmètre')
        ->assertMountedActionModalDontSee('5 clients de ce périmètre')
        ->fillForm(['scope' => 'individual'])
        ->assertMountedActionModalSee('3 clients de ce périmètre');
});

it('recalcule le nombre de clients concernés quand le périmètre change à la modification', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->text()->create([
        'is_required' => false,
    ]);

    Client::factory()->count(2)->create(['type' => 'company']);
    Client::factory()->count(3)->create(['type' => 'individual']);

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->mountAction(TestAction::make('editDefinition')->table($definition))
        ->fillForm(['is_required' => true])
        ->assertMountedActionModalSee('5 clients de ce périmètre')
        ->fillForm(['scope' => 'company'])
        ->assertMountedActionModalSee('2 clients de ce périmètre');
});

it('modifie une définition sans changer son code technique', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->create([
        'code' => 'numero_de_contrat',
        'label' => 'Ancien libellé',
    ]);

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->callAction(TestAction::make('editDefinition')->table($definition), data: [
            'label' => 'Nouveau libellé',
            'description' => 'Nouvelle description',
            'type' => 'text',
            'scope' => 'company',
            'is_required' => true,
            'is_active' => false,
            'sort_order' => 8,
            'options' => [],
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Champ personnalisé modifié');

    $definition->refresh();

    expect($definition->code)->toBe('numero_de_contrat')
        ->and($definition->label)->toBe('Nouveau libellé')
        ->and($definition->description)->toBe('Nouvelle description')
        ->and($definition->scope->value)->toBe('company')
        ->and($definition->is_required)->toBeTrue()
        ->and($definition->is_active)->toBeFalse()
        ->and($definition->sort_order)->toBe(8);
});

it('gère les options d’une liste de choix depuis l’administration', function (): void {
    $payload = customFieldAdminPayload([
        'label' => 'Secteur',
        'type' => 'select',
        'options' => [
            ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
            ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => true],
        ],
    ]);

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->callAction('createDefinition', data: $payload)
        ->assertHasNoActionErrors();

    $definition = ClientCustomFieldDefinition::query()->sole();

    expect($definition->options)->toBe([
        ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => true],
    ]);

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->callAction(TestAction::make('editDefinition')->table($definition), data: [
            'label' => 'Secteur',
            'description' => null,
            'type' => 'select',
            'scope' => 'all',
            'is_required' => false,
            'is_active' => true,
            'sort_order' => 0,
            'options' => [
                ['value' => 'btp', 'label' => 'BTP rénové', 'is_active' => false, 'original_value' => 'btp'],
                ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => true, 'original_value' => 'industrie'],
                ['value' => 'services', 'label' => 'Services', 'is_active' => true, 'original_value' => null],
            ],
        ])
        ->assertHasNoActionErrors();

    expect($definition->fresh()->options)->toBe([
        ['value' => 'btp', 'label' => 'BTP rénové', 'is_active' => false],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => true],
        ['value' => 'services', 'label' => 'Services', 'is_active' => true],
    ]);
});

it('supprime une définition sans valeur depuis l’administration', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->create();

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->assertActionVisible(TestAction::make('deleteDefinition')->table($definition))
        ->callAction(TestAction::make('deleteDefinition')->table($definition))
        ->assertNotified('Champ personnalisé supprimé');

    expect(ClientCustomFieldDefinition::query()->whereKey($definition->getKey())->exists())->toBeFalse();
});

it('masque la suppression d’une définition utilisée et la refuse côté serveur', function (): void {
    $definition = ClientCustomFieldDefinition::factory()->create();
    ClientCustomFieldValue::factory()->forDefinition($definition)->create();

    Livewire::actingAs(customFieldAdminUser())
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->assertActionHidden(TestAction::make('deleteDefinition')->table($definition));

    expect(ClientCustomFieldDefinition::query()->whereKey($definition->getKey())->exists())->toBeTrue();
});

it('refuse une action d’administration si la permission est révoquée après le montage', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo('clients.champs_personnalises.manage');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    $component = Livewire::actingAs($user)
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->mountAction('createDefinition');

    $user->revokePermissionTo('clients.champs_personnalises.manage');

    $component->callMountedAction()->assertForbidden();

    expect(ClientCustomFieldDefinition::query()->count())->toBe(0);
});
