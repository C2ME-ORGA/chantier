<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientInteractionInterfaceUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientInteractionInterfaceClient(string $legalName = 'Client Interactions'): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

it('affiche les interactions en lecture seule avec clients.interactions.view', function (): void {
    $actor = User::factory()->create(['name' => 'Auteur Interaction']);
    $client = clientInteractionInterfaceClient();
    ClientInteraction::factory()->for($client)->create([
        'category' => ClientInteraction::CATEGORY_CALL,
        'title' => 'Appel de suivi',
        'description' => 'Compte rendu de l’appel.',
        'occurred_at' => '2026-03-12 09:30:00',
        'actor_user_id' => $actor->id,
    ]);

    Livewire::actingAs(clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.interactions.view',
    ))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Appel téléphonique')
        ->assertSee('Appel de suivi')
        ->assertSee('Compte rendu de l’appel.')
        ->assertSee('Auteur Interaction')
        ->assertSee('12/03/2026 09:30')
        ->assertActionHidden('createInteraction')
        ->assertDontSee('Ajouter une interaction');
});

it('masque les interactions sans clients.interactions.view', function (): void {
    $client = clientInteractionInterfaceClient('Client Interactions Masquées');
    ClientInteraction::factory()->for($client)->create([
        'title' => 'Interaction confidentielle',
        'description' => 'Contenu non autorisé.',
    ]);

    Livewire::actingAs(clientInteractionInterfaceUser('clients.clients.view'))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertDontSee('Interaction confidentielle')
        ->assertDontSee('Contenu non autorisé.')
        ->assertActionHidden('createInteraction');
});

it('affiche l’action de création avec les deux permissions', function (): void {
    $client = clientInteractionInterfaceClient('Client Interactions Création');

    Livewire::actingAs(clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.interactions.view',
        'clients.interactions.create',
    ))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertActionVisible('createInteraction')
        ->assertSee('Ajouter une interaction')
        ->mountAction('createInteraction')
        ->assertActionMounted('createInteraction')
        ->assertMountedActionModalSee('Ajouter une interaction commerciale');
});

it('masque l’action de création sans clients.interactions.create', function (): void {
    $client = clientInteractionInterfaceClient('Client Interactions Lecture');

    Livewire::actingAs(clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.interactions.view',
    ))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertActionHidden('createInteraction')
        ->mountAction('createInteraction')
        ->assertActionNotMounted('createInteraction');
});

it('crée une interaction depuis l’onglet Historique et l’affiche immédiatement', function (): void {
    $user = clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.interactions.view',
        'clients.interactions.create',
    );
    $client = clientInteractionInterfaceClient('Client Interaction Créée');

    $component = Livewire::actingAs($user)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->callAction('createInteraction', data: [
            'category' => ClientInteraction::CATEGORY_EMAIL,
            'title' => 'E-mail de relance',
            'description' => 'Relance envoyée au client.',
            'occurred_at' => '2026-05-20 11:15:00',
        ])
        ->assertHasNoActionErrors();

    $interaction = ClientInteraction::query()->sole();

    expect($interaction->client_id)->toBe($client->id)
        ->and($interaction->category)->toBe(ClientInteraction::CATEGORY_EMAIL)
        ->and($interaction->title)->toBe('E-mail de relance')
        ->and($interaction->description)->toBe('Relance envoyée au client.')
        ->and($interaction->actor_user_id)->toBe($user->id);

    $component
        ->assertSee('E-mail')
        ->assertSee('E-mail de relance')
        ->assertSee('Relance envoyée au client.')
        ->assertSee('20/05/2026 11:15');
});

it('propose uniquement les contacts actifs et les contacts des établissements actifs', function (): void {
    $client = clientInteractionInterfaceClient('Client Contacts Interactions');
    $activeContact = ClientContact::factory()->for($client)->create(['last_name' => 'Contact Actif']);
    $archivedContact = ClientContact::factory()->for($client)->create(['last_name' => 'Contact Archivé']);
    $archivedContact->archive();

    $activeEstablishment = ClientEstablishment::factory()->for($client)->create();
    $establishmentContact = ClientContact::factory()->forEstablishment($activeEstablishment->id)->create([
        'last_name' => 'Contact Établissement Actif',
    ]);

    $archivedEstablishment = ClientEstablishment::factory()->for($client)->create();
    $archivedEstablishmentContact = ClientContact::factory()->forEstablishment($archivedEstablishment->id)->create([
        'last_name' => 'Contact Établissement Archivé',
    ]);
    $archivedEstablishment->archive();

    Livewire::actingAs(clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.interactions.view',
        'clients.interactions.create',
    ))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->mountAction('createInteraction')
        ->assertMountedActionModalSee($activeContact->last_name)
        ->assertMountedActionModalSee($establishmentContact->last_name)
        ->assertMountedActionModalDontSee($archivedContact->last_name)
        ->assertMountedActionModalDontSee($archivedEstablishmentContact->last_name);
});

it('affiche les interactions d’un client archivé avec les permissions existantes', function (): void {
    $client = clientInteractionInterfaceClient('Client Interactions Archivées');
    ClientInteraction::factory()->for($client)->create([
        'title' => 'Interaction archivée',
        'description' => 'Description archivée conservée.',
        'occurred_at' => '2026-03-12 09:30:00',
    ]);
    $client->archive();

    Livewire::actingAs(clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.archives.view',
        'clients.interactions.view',
    ))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Interaction archivée')
        ->assertSee('Description archivée conservée.')
        ->assertActionHidden('createInteraction');
});

it('ne divulgue pas le contact associé sans clients.contacts.view', function (): void {
    $client = clientInteractionInterfaceClient('Client Contacts Masqués');
    $contact = ClientContact::factory()->for($client)->create(['last_name' => 'Contact Confidentiel']);
    ClientInteraction::factory()->for($client)->create([
        'title' => 'Interaction avec contact',
        'description' => 'Description visible.',
        'contact_id' => $contact->id,
    ]);

    $component = Livewire::actingAs(clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.interactions.view',
        'clients.interactions.create',
    ))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Interaction avec contact')
        ->assertSee('Description visible.')
        ->assertDontSee('Contact Confidentiel')
        ->assertActionVisible('createInteraction')
        ->mountAction('createInteraction')
        ->assertMountedActionModalDontSee('Contact Confidentiel');

    $component
        ->call('createInteraction', [
            'category' => ClientInteraction::CATEGORY_CALL,
            'title' => 'Tentative avec contact',
            'occurred_at' => '2026-05-20 11:15:00',
            'contact_id' => $contact->id,
        ])
        ->assertForbidden();

    expect(ClientInteraction::query()->where('title', 'Tentative avec contact')->exists())->toBeFalse();
});

it('refuse un appel Livewire direct sans clients.interactions.create', function (): void {
    $client = clientInteractionInterfaceClient('Client Interaction Protégée');

    Livewire::actingAs(clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.interactions.view',
    ))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->call('createInteraction', [
            'category' => ClientInteraction::CATEGORY_CALL,
            'title' => 'Tentative directe',
            'occurred_at' => '2026-05-20 11:15:00',
        ])
        ->assertForbidden();

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('refuse la création sur un client archivé même avec les permissions', function (): void {
    $client = clientInteractionInterfaceClient('Client Interaction Archivé');
    $client->archive();

    Livewire::actingAs(clientInteractionInterfaceUser(
        'clients.clients.view',
        'clients.archives.view',
        'clients.interactions.view',
        'clients.interactions.create',
    ))
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertActionHidden('createInteraction')
        ->call('createInteraction', [
            'category' => ClientInteraction::CATEGORY_CALL,
            'title' => 'Tentative archivée',
            'occurred_at' => '2026-05-20 11:15:00',
        ])
        ->assertForbidden();

    expect(ClientInteraction::query()->count())->toBe(0);
});
