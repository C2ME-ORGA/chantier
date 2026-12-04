<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Filament\Pages\ClientsPage;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientConsultationUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

it('affiche la liste des clients actifs avec les informations de synthèse', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create([
        'legal_name' => 'Entreprise Exemple SARL',
        'trade_name' => 'Exemple',
        'siren' => '123456782',
    ]);

    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Siège social',
        'siret' => '12345678200010',
        'is_head_office' => true,
    ]);

    ClientAddress::factory()->create([
        'client_id' => $client->id,
        'city' => 'Montaigu-Vendée',
    ]);

    $contact = ClientContact::factory()->create([
        'client_id' => $client->id,
        'is_primary' => true,
    ]);

    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 'contact@example.test',
        'is_primary' => true,
    ]);

    $archivedClient = Client::factory()->create();
    $archivedClient->companyDetails()->create(['legal_name' => 'Client archivé']);
    $archivedClient->archive();

    $this->actingAs(clientConsultationUser())
        ->get('/admin/clients')
        ->assertOk()
        ->assertSee($client->reference)
        ->assertSee('Entreprise Exemple SARL')
        ->assertSee('123456782')
        ->assertSee('Montaigu-Vendée')
        ->assertSee('contact@example.test')
        ->assertDontSee('Client archivé');

    expect($establishment->siret)->toBe('12345678200010');
});

it('affiche un client sans établissement sans provoquer d’erreur sur le SIRET', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Client sans établissement',
    ]);

    $component = Livewire::actingAs(clientConsultationUser())
        ->test(ClientsPage::class)
        ->assertCanSeeTableRecords([$client]);

    expect($component->html())
        ->toContain($client->reference)
        ->toContain('Client sans établissement');
});

it('masque les coordonnées et l’onglet contacts sans la permission dédiée', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => 'Client sans accès contacts']);

    $contact = ClientContact::factory()->for($client)->create([
        'first_name' => 'Contact',
        'last_name' => 'Confidentiel',
    ]);

    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 'secret@example.test',
        'is_primary' => true,
    ]);

    $user = User::factory()->create();
    $user->saveAppAuthenticationSecret('test-totp-secret');
    $user->givePermissionTo(['identity.admin_panel.access', 'clients.clients.view']);

    $this->actingAs($user)
        ->get('/admin/clients')
        ->assertOk()
        ->assertDontSee('secret@example.test');

    $this->actingAs($user)
        ->get(ViewClientPage::getUrl(['client' => $client->getKey()]))
        ->assertOk()
        ->assertDontSee('Contacts')
        ->assertDontSee('Confidentiel')
        ->assertDontSee('secret@example.test');
});

it('utilise la référence comme titre si un particulier ne possède aucune fiche individuelle', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);

    $component = Livewire::actingAs(clientConsultationUser())
        ->test(ViewClientPage::class, ['client' => $client->getKey()]);

    expect($component->instance()->getTitle())->toBe($client->reference);
});

it('n’autorise que les URL HTTP et HTTPS pour le site internet du client', function (): void {
    $safeClient = Client::factory()->create(['type' => 'company']);
    $safeClient->companyDetails()->create([
        'legal_name' => 'Client avec site sécurisé',
        'website' => 'https://example.test',
    ]);

    $unsafeClient = Client::factory()->create(['type' => 'company']);
    $unsafeClient->companyDetails()->create([
        'legal_name' => 'Client avec URL non sûre',
        'website' => 'javascript:alert(1)',
    ]);

    $this->actingAs(clientConsultationUser())
        ->get(ViewClientPage::getUrl(['client' => $safeClient->getKey()]))
        ->assertOk()
        ->assertSee('href="https://example.test"', escape: false);

    $this->actingAs(clientConsultationUser())
        ->get(ViewClientPage::getUrl(['client' => $unsafeClient->getKey()]))
        ->assertOk()
        ->assertSee('javascript:alert(1)')
        ->assertDontSee('href="javascript:alert(1)"', escape: false);
});

it('affiche la fiche client avec ses onglets et ses actions de gestion', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create([
        'legal_name' => 'Société Fiche Client',
        'siren' => '987654324',
    ]);

    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Établissement principal',
        'is_head_office' => true,
    ]);

    ClientAddress::factory()->create([
        'client_id' => $client->id,
        'line_1' => 'Adresse secondaire',
        'postal_code' => '85000',
        'city' => 'La Roche-sur-Yon',
    ]);

    $primaryAddress = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'line_1' => 'Adresse principale',
        'postal_code' => '85600',
        'city' => 'Montaigu-Vendée',
    ]);
    $addressType = ClientAddressType::factory()->create();
    $primaryAddress->types()->attach($addressType->getKey(), ['is_primary' => true]);

    ClientAddress::factory()->forEstablishment($establishment->id)->create([
        'line_1' => '10 rue des Ateliers',
        'postal_code' => '85600',
        'city' => 'Montaigu-Vendée',
    ]);

    expect(Route::has(ViewClientPage::getRouteName()))->toBeTrue();
    expect(Client::query()->find($client->getKey()))->not->toBeNull();

    $this->actingAs(clientConsultationUser())
        ->get(ViewClientPage::getUrl(['client' => $client->getKey()]))
        ->assertOk()
        ->assertSee('Société Fiche Client')
        ->assertSee($client->reference)
        ->assertSee('Général')
        ->assertSee('Établissements')
        ->assertSee('Contacts')
        ->assertSee('Adresses')
        ->assertSee('Notes')
        ->assertSee('Adresse principale')
        ->assertSee('85600 Montaigu-Vendée')
        ->assertDontSee('Adresse secondaire')
        ->assertSee('Modifier')
        ->assertDontSee('Archiver');
});

it('recherche les clients et filtre la liste par type', function (): void {
    $company = Client::factory()->create(['type' => 'company']);
    $company->companyDetails()->create(['legal_name' => 'Société Recherche C2ME']);

    $individual = Client::factory()->create(['type' => 'individual']);
    $individual->individualDetails()->create([
        'first_name' => 'Jean',
        'last_name' => 'Particulier',
    ]);

    $this->actingAs(clientConsultationUser());

    Livewire::test(ClientsPage::class)
        ->searchTable('Société Recherche C2ME')
        ->assertCanSeeTableRecords([$company])
        ->assertCanNotSeeTableRecords([$individual]);

    Livewire::test(ClientsPage::class)
        ->filterTable('type', 'individual')
        ->assertCanSeeTableRecords([$individual])
        ->assertCanNotSeeTableRecords([$company]);
});

it('refuse la liste et la fiche sans permission de consultation client', function (): void {
    $client = Client::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('identity.admin_panel.access');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    $this->actingAs($user)
        ->get(ClientsPage::getUrl())
        ->assertForbidden();

    $this->actingAs($user)
        ->get(ViewClientPage::getUrl(['client' => $client->getKey()]))
        ->assertForbidden();
});

it('recherche les clients par référence, SIREN, SIRET, téléphone et e-mail', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Société Multi Recherche',
        'siren' => '123456782',
    ]);

    ClientEstablishment::factory()->for($client)->create([
        'siret' => '12345678200010',
        'is_head_office' => true,
    ]);

    $contact = ClientContact::factory()->for($client)->create();
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'value' => '0123456789',
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 'recherche.c2me@example.test',
    ]);

    $otherClient = Client::factory()->create();
    $otherClient->companyDetails()->create(['legal_name' => 'Société Sans Correspondance']);

    $this->actingAs(clientConsultationUser());

    foreach ([
        'référence' => $client->reference,
        'SIREN' => '123456782',
        'SIREN formaté' => '123 456 782',
        'SIRET' => '12345678200010',
        'SIRET formaté' => '123-456-782-00010',
        'téléphone' => '0123456789',
        'e-mail' => 'recherche.c2me@example.test',
    ] as $field => $term) {
        $component = Livewire::test(ClientsPage::class)
            ->searchTable($term);

        expect($component->html(), "La recherche par {$field} doit retourner le client correspondant.")
            ->toContain($client->reference);

        expect($component->html(), "La recherche par {$field} ne doit pas retourner un autre client.")
            ->not->toContain($otherClient->reference);
    }
});

it('ne retourne pas tous les clients lors d’une recherche téléphonique composée uniquement de séparateurs', function (): void {
    $clientWithPhone = Client::factory()->create(['type' => 'company']);
    $clientWithPhone->companyDetails()->create(['legal_name' => 'Client avec téléphone']);
    $contact = ClientContact::factory()->for($clientWithPhone)->create();
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'value' => '0123456789',
    ]);

    $clientWithoutPhone = Client::factory()->create(['type' => 'company']);
    $clientWithoutPhone->companyDetails()->create(['legal_name' => 'Client sans téléphone']);

    $component = Livewire::actingAs(clientConsultationUser())
        ->test(ClientsPage::class)
        ->searchTable('---');

    expect($component->html())
        ->not->toContain($clientWithPhone->reference)
        ->not->toContain($clientWithoutPhone->reference);
});

it('applique la pagination et le tri côté serveur sur la liste des clients', function (): void {
    $firstClient = Client::factory()->create();
    $secondClient = Client::factory()->create();

    $orderedClients = Client::query()->orderBy('reference')->get();

    $this->actingAs(clientConsultationUser());

    Livewire::test(ClientsPage::class)
        ->set('tableRecordsPerPage', '1')
        ->assertSee($orderedClients[0]->reference, escape: false)
        ->assertDontSee($orderedClients[1]->reference, escape: false)
        ->set('paginators.page', 2)
        ->assertSee($orderedClients[1]->reference, escape: false)
        ->assertDontSee($orderedClients[0]->reference, escape: false);

    $descendingClients = $orderedClients->reverse()->values();

    Livewire::test(ClientsPage::class)
        ->sortTable('reference', 'desc')
        ->assertSee($descendingClients[0]->reference, escape: false)
        ->assertSee($descendingClients[1]->reference, escape: false);
});

it('utilise la référence comme titre si un particulier ne possède aucun nom', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);
    $client->individualDetails()->create([
        'first_name' => '',
        'last_name' => '',
    ]);

    $component = Livewire::actingAs(clientConsultationUser())
        ->test(ViewClientPage::class, ['client' => $client->getKey()]);

    expect($component->instance()->getTitle())->toBe($client->reference);
});

it('change les onglets de consultation sans rechargement complet', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => 'Client Onglets Livewire']);

    Livewire::actingAs(clientConsultationUser())
        ->test(ViewClientPage::class, ['client' => $client->getKey()])
        ->assertSet('activeTab', 'general')
        ->set('activeTab', 'establishments')
        ->assertSet('activeTab', 'establishments')
        ->set('activeTab', 'notes')
        ->assertSet('activeTab', 'notes');
});
