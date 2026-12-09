<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientsPermissionsUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientsPermissionsCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

it('affiche les contacts en lecture seule avec clients.contacts.view sans droits d’écriture', function (): void {
    $client = clientsPermissionsCompany('Client Contacts Lecture Seule');
    $contact = ClientContact::factory()->for($client)->create([
        'last_name' => 'Contact Lecture Seule',
    ]);

    $component = Livewire::actingAs(clientsPermissionsUser(
        'clients.clients.view',
        'clients.contacts.view',
    ))->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'contacts')
        ->assertSee('Contact Lecture Seule')
        ->assertActionHidden('createContact')
        ->assertActionHidden('editContact', ['contact' => $contact->id])
        ->assertActionHidden('addNote')
        ->mountAction('createContact')
        ->assertActionNotMounted('createContact');

    expect(ClientContact::query()->where('client_id', $client->id)->count())->toBe(1);
});

it('autorise la création de contact avec clients.contacts.create sans autoriser sa modification', function (): void {
    $client = clientsPermissionsCompany('Client Contacts Création');
    $user = clientsPermissionsUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.contacts.create',
    );

    $component = Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->callAction('createContact', data: [
            'last_name' => 'Contact Créé',
            'methods' => [],
        ])
        ->assertHasNoActionErrors();

    $contact = ClientContact::query()->where('client_id', $client->id)->sole();

    $component
        ->assertActionHidden('editContact', ['contact' => $contact->id])
        ->mountAction('editContact', ['contact' => $contact->id])
        ->assertActionNotMounted('editContact');

    expect($contact->fresh()->last_name)->toBe('Contact Créé');
});

it('autorise la modification de contact avec clients.contacts.update sans autoriser sa création', function (): void {
    $client = clientsPermissionsCompany('Client Contacts Modification');
    $contact = ClientContact::factory()->for($client)->create([
        'last_name' => 'Contact Initial',
    ]);
    $user = clientsPermissionsUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.contacts.update',
    );

    $component = Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertActionHidden('createContact')
        ->mountAction('editContact', ['contact' => $contact->id])
        ->fillForm(['last_name' => 'Contact Modifié'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $component
        ->mountAction('createContact')
        ->assertActionNotMounted('createContact');

    expect($contact->fresh()->last_name)->toBe('Contact Modifié')
        ->and(ClientContact::query()->where('client_id', $client->id)->count())->toBe(1);
});

it('réserve les établissements et adresses à clients.clients.update sans ouvrir contacts ni notes', function (): void {
    $client = clientsPermissionsCompany('Client Gestion Sans Accès');
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Établissement Gestion',
    ]);
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'line_1' => '1 rue de la Gestion',
    ]);
    $contact = ClientContact::factory()->for($client)->create([
        'last_name' => 'Contact Confidentiel',
    ]);

    $component = Livewire::actingAs(clientsPermissionsUser(
        'clients.clients.view',
        'clients.clients.update',
    ))->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->assertActionVisible('createEstablishment')
        ->assertActionVisible('editEstablishment', ['establishment' => $establishment->id])
        ->assertActionVisible('createAddress')
        ->assertActionVisible('editAddress', ['address' => $address->id])
        ->assertActionHidden('createContact')
        ->assertActionHidden('editContact', ['contact' => $contact->id])
        ->assertActionHidden('addNote')
        ->assertDontSee('Contacts')
        ->assertDontSee('Notes')
        ->assertDontSee('Contact Confidentiel')
        ->callAction('createEstablishment', data: [
            'name' => 'Établissement Créé',
            'siret' => null,
            'is_head_office' => false,
        ])
        ->assertHasNoActionErrors()
        ->callAction('createAddress', data: [
            'line_1' => '2 rue de la Création',
            'postal_code' => '85000',
            'city' => 'La Roche-sur-Yon',
            'country_code' => 'FR',
            'country' => 'France',
            'types' => [],
        ])
        ->assertHasNoActionErrors();

    expect(ClientEstablishment::query()
        ->where('client_id', $client->id)
        ->where('name', 'Établissement Créé')
        ->exists())->toBeTrue()
        ->and(ClientAddress::query()
            ->where('client_id', $client->id)
            ->where('line_1', '2 rue de la Création')
            ->exists())->toBeTrue()
        ->and(ClientEstablishment::query()->where('client_id', $client->id)->count())->toBe(2)
        ->and(ClientAddress::query()->where('client_id', $client->id)->count())->toBe(2)
        ->and(ClientContact::query()->where('client_id', $client->id)->count())->toBe(1);
});
