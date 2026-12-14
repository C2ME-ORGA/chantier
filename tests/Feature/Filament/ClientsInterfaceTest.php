<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientsInterfaceUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientsInterfaceCompany(string $legalName = 'Entreprise Interface Client'): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

it('rend la liste clients avec l’en-tête C2ME et l’action de création', function (): void {
    $client = clientsInterfaceCompany('Entreprise Liste C2ME');
    $user = clientsInterfaceUser(
        'clients.clients.view',
        'clients.clients.create',
    );

    $this->actingAs($user)
        ->get('/admin/clients')
        ->assertOk()
        ->assertSee('Référentiel clients')
        ->assertSee('Clients')
        ->assertSee('Nouveau client')
        ->assertSee('c2me-page-header', escape: false)
        ->assertSee('c2me-clients-list', escape: false)
        ->assertSee($client->reference)
        ->assertSee('Entreprise Liste C2ME');
});

it('rend la fiche client avec l’en-tête et les onglets C2ME', function (): void {
    $client = clientsInterfaceCompany('Entreprise Fiche C2ME');
    $user = clientsInterfaceUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.conditions_commerciales.view',
    );

    $this->actingAs($user)
        ->get(ViewClientPage::getUrl(['client' => $client->getKey()]))
        ->assertOk()
        ->assertSee('c2me-page-header', escape: false)
        ->assertSee('c2me-page-tabs', escape: false)
        ->assertSee('c2me-info-card', escape: false)
        ->assertSee('c2me-info-grid', escape: false)
        ->assertSee('c2me-status-badge', escape: false)
        ->assertSee('Général')
        ->assertSee('Établissements')
        ->assertSee('Contacts')
        ->assertSee('Adresses')
        ->assertSee('Champs personnalisés')
        ->assertSee('Notes')
        ->assertSee('Conditions commerciales')
        ->assertSee('Historique');
});

it('traduit les codes techniques de mode de paiement dans la consultation', function (): void {
    $client = clientsInterfaceCompany('Entreprise Paiement Lisible');
    ClientCommercialCondition::factory()->forClient($client)->create([
        'payment_term_days' => 30,
        'payment_method' => 'bank_transfer',
        'currency' => 'EUR',
    ]);
    $user = clientsInterfaceUser(
        'clients.clients.view',
        'clients.conditions_commerciales.view',
    );

    Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Virement')
        ->assertDontSee('bank_transfer');
});

it('présente des états vides lisibles sur chaque onglet sans données', function (): void {
    $client = clientsInterfaceCompany('Entreprise Onglets Vides');
    $user = clientsInterfaceUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.conditions_commerciales.view',
    );

    $component = Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'establishments')
        ->assertSee('Aucun établissement');

    $component
        ->set('activeTab', 'contacts')
        ->assertSee('Aucun contact');

    $component
        ->set('activeTab', 'addresses')
        ->assertSee('Aucune adresse');

    $component
        ->set('activeTab', 'custom_fields')
        ->assertSee('Aucun champ personnalisé');

    $component
        ->set('activeTab', 'notes')
        ->assertSee('Aucune note');

    $component
        ->set('activeTab', 'commercial_conditions')
        ->assertSee('Aucune condition commerciale');

    $component
        ->set('activeTab', 'history')
        ->assertSee('Aucun événement');
});
