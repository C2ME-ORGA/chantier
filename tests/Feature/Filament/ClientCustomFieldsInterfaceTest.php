<?php

use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Filament\Pages\ClientCustomFieldDefinitionsPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function customFieldsInterfaceUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

it('affiche l’en-tête, l’action de création et l’état vide C2ME des champs personnalisés', function (): void {
    $actor = customFieldsInterfaceUser();

    $this->actingAs($actor)
        ->get(ClientCustomFieldDefinitionsPage::getUrl())
        ->assertOk()
        ->assertSee('Référentiel clients · Administration')
        ->assertSee('Champs personnalisés des clients')
        ->assertSee('Nouveau champ personnalisé')
        ->assertSee('c2me-page-header', escape: false)
        ->assertSee('c2me-client-custom-fields', escape: false)
        ->assertSee('c2me-empty-state', escape: false)
        ->assertSee('Aucun champ personnalisé')
        ->assertDontSee('No results')
        ->assertDontSee('client custom field definitions');
});

it('conserve les actions et libellés de la table des champs personnalisés', function (): void {
    $actor = customFieldsInterfaceUser();
    $definition = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => 'numero_contrat',
        'label' => 'Numéro de contrat',
        'is_required' => true,
        'is_active' => true,
        'sort_order' => 2,
    ]);

    Livewire::actingAs($actor)
        ->test(ClientCustomFieldDefinitionsPage::class)
        ->assertSee('Numéro de contrat')
        ->assertSee('Code technique')
        ->assertSee('Valeurs associées')
        ->assertActionVisible(TestAction::make('editDefinition')->table($definition))
        ->assertActionVisible(TestAction::make('deleteDefinition')->table($definition));
});
