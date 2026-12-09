<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Filament\Pages\ClientsPage;
use App\Filament\Pages\CreateClientPage;
use App\Filament\Pages\EditClientPage;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientsManagementUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

it('crée un client entreprise depuis la page de création', function (): void {
    $user = clientsManagementUser();

    Livewire::actingAs($user)
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Société Formulaire',
            'trade_name' => 'Formulaire',
            'siren' => '123456782',
            'vat_number' => 'FR11123456782',
            'legal_form' => 'SARL',
            'share_capital' => 12000,
            'ape_code' => '4120A',
            'incorporation_date' => '2021-04-01',
            'website' => 'https://example.test',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $client = Client::query()->whereHas('companyDetails', fn ($query) => $query->where('legal_name', 'Société Formulaire'))->firstOrFail();

    expect($client->reference)->toMatch('/^CLI-\d{6,}$/')
        ->and($client->companyDetails->siren)->toBe('123456782');

    $this->actingAs($user)
        ->get(CreateClientPage::getUrl())
        ->assertOk()
        ->assertSee('Nouveau client');
});

it('crée un client particulier depuis la page de création', function (): void {
    Livewire::actingAs(clientsManagementUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'individual',
            'title' => 'Mme',
            'first_name' => 'Camille',
            'last_name' => 'Martin',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $client = Client::query()->where('type', 'individual')->firstOrFail();

    expect($client->individualDetails->first_name)->toBe('Camille')
        ->and($client->individualDetails->last_name)->toBe('Martin');
});

it('crée une entreprise avec uniquement les champs obligatoires', function (): void {
    Livewire::actingAs(clientsManagementUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Minimale',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Client::query()->whereHas('companyDetails', fn ($query) => $query->where('legal_name', 'Entreprise Minimale'))->exists())->toBeTrue();
});

it('n’expose pas la référence client comme champ modifiable', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Référence']);

    Livewire::actingAs(clientsManagementUser())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->assertSchemaComponentExists('reference_display')
        ->assertSchemaComponentDoesNotExist('reference');
});

it('précharge et met à jour un client existant', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Ancienne Raison Sociale',
        'siren' => '123456782',
    ]);

    Livewire::actingAs(clientsManagementUser())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'Ancienne Raison Sociale',
            'siren' => '123456782',
        ])
        ->fillForm([
            'legal_name' => 'Nouvelle Raison Sociale',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($client->fresh()->companyDetails->legal_name)->toBe('Nouvelle Raison Sociale');
});

it('refuse la conversion de type depuis la page de modification', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Entreprise Avec Établissement']);
    ClientEstablishment::factory()->for($client)->create();

    Livewire::actingAs(clientsManagementUser())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->fillForm([
            'type' => 'individual',
            'first_name' => 'Camille',
            'last_name' => 'Martin',
        ])
        ->call('save')
        ->assertHasFormErrors(['type']);

    expect($client->fresh()->type)->toBe('company');
});

it('ajoute un établissement depuis la fiche client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Établissement', 'siren' => '123456782']);

    $component = Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->callAction('createEstablishment', data: [
            'name' => 'Nouveau siège',
            'siret' => '12345678200002',
            'is_head_office' => true,
        ])
        ->assertHasNoActionErrors();

    $component->set('activeTab', 'establishments')->assertSee('Nouveau siège');

    expect($client->fresh()->establishments)->toHaveCount(1)
        ->and($client->fresh()->establishments->first()->siret)->toBe('12345678200002');
});

it('modifie un établissement depuis la fiche client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Établissement']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Ancien nom']);

    Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->fillForm(['name' => 'Nouveau nom'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($establishment->fresh()->name)->toBe('Nouveau nom');
});

it('retourne l’erreur SIRET dans la modale de modification d’un établissement', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => 'Client Établissement SIRET Invalide',
        'siren' => '732829320',
    ]);
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Siège conservé',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);

    Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->fillForm([
            'name' => 'Siège interdit',
            'siret' => '73282932000075',
            'is_head_office' => true,
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['siret']);

    $fresh = $establishment->fresh();

    expect($fresh->name)->toBe('Siège conservé')
        ->and($fresh->siret)->toBe('73282932000074')
        ->and($fresh->is_head_office)->toBeFalse();
});

it('ajoute un contact depuis la fiche client', function (): void {
    $client = Client::factory()->create();

    Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->callAction('createContact', data: [
            'last_name' => 'Nouveau contact',
            'methods' => [
                ['channel' => 'email', 'type' => 'professional', 'value' => 'nouveau@example.test', 'is_primary' => false],
            ],
        ])
        ->assertHasNoActionErrors();

    $contact = $client->fresh()->allContacts->firstOrFail();

    expect($contact->last_name)->toBe('Nouveau contact')
        ->and($contact->methods)->toHaveCount(1);
});

it('retourne les erreurs métier dans la modale contact', function (): void {
    $client = Client::factory()->create();

    Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->callAction('createContact', data: [
            'last_name' => 'Contact Invalide',
            'methods' => [
                ['channel' => 'email', 'type' => 'professional', 'value' => 'adresse-invalide', 'is_primary' => false],
            ],
        ])
        ->assertHasActionErrors(['methods']);

    expect($client->fresh()->allContacts)->toHaveCount(0);
});

it('précharge et modifie un contact depuis la fiche client', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create([
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    $component = Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editContact', ['contact' => $contact->id])
        ->assertSchemaStateSet([
            'first_name' => 'Camille',
            'last_name' => 'Martin',
        ]);

    $component
        ->fillForm(['last_name' => 'Durand'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($contact->fresh()->last_name)->toBe('Durand');
});

it('ajoute une adresse avec ses types depuis la fiche client', function (): void {
    $client = Client::factory()->create();
    $type = ClientAddressType::factory()->create(['name' => 'Facturation']);

    Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->callAction('createAddress', data: [
            'line_1' => '12 rue du Formulaire',
            'postal_code' => '85000',
            'city' => 'La Roche-sur-Yon',
            'country_code' => 'FR',
            'country' => 'France',
            'types' => [
                ['client_address_type_id' => $type->id, 'is_primary' => true],
            ],
        ])
        ->assertHasNoActionErrors();

    $address = ClientAddress::query()->where('line_1', '12 rue du Formulaire')->firstOrFail();

    expect($address->client_id)->toBe($client->id)
        ->and($address->typeAssignments)->toHaveCount(1)
        ->and($address->typeAssignments->first()->is_primary)->toBeTrue();
});

it('modifie une adresse depuis la fiche client', function (): void {
    $client = Client::factory()->create();
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'line_1' => 'Ancienne ligne',
    ]);

    Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editAddress', ['address' => $address->id])
        ->fillForm(['line_1' => 'Nouvelle ligne'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($address->fresh()->line_1)->toBe('Nouvelle ligne');
});

it('ajoute une note avec l’utilisateur authentifié depuis la fiche client', function (): void {
    $client = Client::factory()->create();
    $user = clientsManagementUser();

    $component = Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->callAction('addNote', data: [
            'content' => 'Note ajoutée depuis la fiche.',
            'noted_at' => '2026-02-01 10:00:00',
        ])
        ->assertHasNoActionErrors();

    $component->set('activeTab', 'notes')->assertSee('Note ajoutée depuis la fiche.');

    $note = ClientNote::query()->firstOrFail();

    expect($note->client_id)->toBe($client->id)
        ->and($note->user_id)->toBe($user->id)
        ->and($note->content)->toBe('Note ajoutée depuis la fiche.');
});

it('ne propose ni modification ni suppression d’une note existante', function (): void {
    $client = Client::factory()->create();
    $user = clientsManagementUser();
    $client->notes()->create([
        'user_id' => $user->id,
        'content' => 'Note en lecture seule.',
        'noted_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'notes')
        ->assertSee('Note en lecture seule.')
        ->assertDontSee('Supprimer')
        ->assertActionDoesNotExist('editNote')
        ->assertActionDoesNotExist('deleteNote');
});

it('monte et ouvre la modale de chaque action secondaire', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Actions']);
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Siège']);
    $contact = ClientContact::factory()->for($client)->create(['last_name' => 'Martin']);
    $address = ClientAddress::factory()->create(['client_id' => $client->id, 'line_1' => '1 rue des Tests']);
    $user = clientsManagementUser();

    $page = fn () => Livewire::actingAs($user)->test(ViewClientPage::class, ['client' => $client->id]);

    $page()
        ->mountAction('createEstablishment')
        ->assertActionMounted('createEstablishment')
        ->assertMountedActionModalSee('Ajouter un établissement');

    $page()
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->assertActionMounted('editEstablishment')
        ->assertSchemaStateSet(['name' => 'Siège'])
        ->assertMountedActionModalSee('Modifier l’établissement');

    $page()
        ->mountAction('createContact')
        ->assertActionMounted('createContact')
        ->assertMountedActionModalSee('Ajouter un contact');

    $page()
        ->mountAction('editContact', ['contact' => $contact->id])
        ->assertActionMounted('editContact')
        ->assertSchemaStateSet(['last_name' => 'Martin'])
        ->assertMountedActionModalSee('Modifier le contact');

    $page()
        ->mountAction('createAddress')
        ->assertActionMounted('createAddress')
        ->assertMountedActionModalSee('Ajouter une adresse');

    $page()
        ->mountAction('editAddress', ['address' => $address->id])
        ->assertActionMounted('editAddress')
        ->assertSchemaStateSet(['line_1' => '1 rue des Tests'])
        ->assertMountedActionModalSee('Modifier l’adresse');

    $page()
        ->mountAction('addNote')
        ->assertActionMounted('addNote')
        ->assertMountedActionModalSee('Ajouter une note');
});

it('ne propose que les types d’adresse actifs dans le formulaire d’adresse', function (): void {
    $client = Client::factory()->create();
    $activeType = ClientAddressType::factory()->create(['name' => 'Type Actif', 'is_active' => true]);
    $inactiveType = ClientAddressType::factory()->create(['name' => 'Type Inactif', 'is_active' => false]);
    $archivedType = ClientAddressType::factory()->create(['name' => 'Type Archivé', 'is_active' => true]);
    $archivedType->archive();

    Livewire::actingAs(clientsManagementUser())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createAddress')
        ->fillForm([
            'types' => [
                ['client_address_type_id' => null, 'is_primary' => false],
            ],
        ])
        ->assertMountedActionModalSee($activeType->name)
        ->assertMountedActionModalDontSee($inactiveType->name)
        ->assertMountedActionModalDontSee($archivedType->name);
});

it('refuse le montage des actions secondaires sans permission', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Permissions']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    $user = User::factory()->create();
    $user->givePermissionTo(['identity.admin_panel.access', 'clients.clients.view']);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    $attempts = [
        ['createEstablishment', []],
        ['editEstablishment', ['establishment' => $establishment->id]],
        ['createContact', []],
        ['editContact', ['contact' => $contact->id]],
        ['createAddress', []],
        ['editAddress', ['address' => $address->id]],
        ['addNote', []],
    ];

    foreach ($attempts as [$action, $arguments]) {
        $component = Livewire::actingAs($user)
            ->test(ViewClientPage::class, ['client' => $client->id]);

        $component
            ->mountAction($action, $arguments)
            ->assertActionHidden($action, $arguments)
            ->assertActionNotMounted($action);
    }

    expect($client->fresh()->establishments)->toHaveCount(1)
        ->and($client->fresh()->allContacts)->toHaveCount(1)
        ->and($client->fresh()->allAddresses)->toHaveCount(1)
        ->and($client->fresh()->notes)->toHaveCount(0);
});

it('masque les actions de gestion sans les permissions correspondantes', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Lecture Seule']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    $user = User::factory()->create();
    $user->givePermissionTo(['identity.admin_panel.access', 'clients.clients.view']);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertDontSee('Modifier')
        ->assertActionHidden('createEstablishment')
        ->assertActionHidden('editEstablishment', ['establishment' => $establishment->id])
        ->assertActionHidden('createContact')
        ->assertActionHidden('editContact', ['contact' => $contact->id])
        ->assertActionHidden('createAddress')
        ->assertActionHidden('editAddress', ['address' => $address->id])
        ->assertActionHidden('addNote');
});

it('protège les pages de création et de modification sans permission', function (): void {
    $client = Client::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo(['identity.admin_panel.access', 'clients.clients.view']);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    $this->actingAs($user)
        ->get(CreateClientPage::getUrl())
        ->assertForbidden();

    $this->actingAs($user)
        ->get(EditClientPage::getUrl(['client' => $client->id]))
        ->assertForbidden();
});

it('n’expose pas la modification d’un client archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client Archivé']);
    $client->archive();

    $this->actingAs(clientsManagementUser())
        ->get(EditClientPage::getUrl(['client' => $client->id]))
        ->assertNotFound();
});

it('affiche l’action de création depuis la liste des clients', function (): void {
    Livewire::actingAs(clientsManagementUser())
        ->test(ClientsPage::class)
        ->assertActionVisible('create');
});
