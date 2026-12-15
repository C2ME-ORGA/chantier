<?php

use App\Domains\Clients\Actions\AddClientNote;
use App\Domains\Clients\Actions\CreateClient;
use App\Domains\Clients\Actions\CreateClientAddress;
use App\Domains\Clients\Actions\CreateClientContact;
use App\Domains\Clients\Actions\CreateClientEstablishment;
use App\Domains\Clients\Actions\UpdateClient;
use App\Domains\Clients\Actions\UpdateClientAddress;
use App\Domains\Clients\Actions\UpdateClientContact;
use App\Domains\Clients\Actions\UpdateClientEstablishment;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientActivityTimelineActor(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientActivityTimelineViewer(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

it('affiche les libellés compréhensibles des événements de création et de modification', function (): void {
    $actor = clientActivityTimelineActor();

    $client = app(CreateClient::class)->handle($actor, [
        'type' => 'company',
        'legal_name' => 'Société Timeline',
    ]);

    app(UpdateClient::class)->handle($actor, $client->fresh(), [
        'type' => 'company',
        'legal_name' => 'Société Timeline Modifiée',
    ]);

    $establishment = app(CreateClientEstablishment::class)->handle($actor, $client->fresh(), [
        'name' => 'Agence',
        'is_head_office' => false,
    ]);

    app(UpdateClientEstablishment::class)->handle($actor, $client->fresh(), $establishment->getKey(), [
        'name' => 'Agence modifiée',
        'is_head_office' => false,
    ]);

    $contact = app(CreateClientContact::class)->handle($actor, $client->fresh(), [
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    app(UpdateClientContact::class)->handle($actor, $client->fresh(), $contact->getKey(), [
        'first_name' => 'Camille',
        'last_name' => 'Durand',
    ]);

    $address = app(CreateClientAddress::class)->handle($actor, $client->fresh(), [
        'line_1' => '1 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    app(UpdateClientAddress::class)->handle($actor, $client->fresh(), $address->getKey(), [
        'line_1' => '2 rue de la Paix',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Création du client')
        ->assertSee('Modification du client')
        ->assertSee('Création d’un établissement')
        ->assertSee('Modification d’un établissement')
        ->assertSee('Création d’un contact')
        ->assertSee('Modification d’un contact')
        ->assertSee('Création d’une adresse')
        ->assertSee('Modification d’une adresse');
});

it('affiche les événements de contact avec clients.contacts.view', function (): void {
    $actor = clientActivityTimelineActor();

    $client = app(CreateClient::class)->handle($actor, [
        'type' => 'company',
        'legal_name' => 'Société Contacts Autorisés',
    ]);

    $contact = app(CreateClientContact::class)->handle($actor, $client->fresh(), [
        'first_name' => 'Camille',
        'last_name' => 'Martin',
    ]);

    app(UpdateClientContact::class)->handle($actor, $client->fresh(), $contact->getKey(), [
        'first_name' => 'Camille',
        'last_name' => 'Durand',
    ]);

    $viewer = clientActivityTimelineViewer(
        'clients.clients.view',
        'clients.contacts.view',
    );

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Création d’un contact')
        ->assertSee('Modification d’un contact')
        ->assertSee('Nom')
        ->assertSee('Martin')
        ->assertSee('Durand')
        ->assertDontSee('previous_last_name')
        ->assertDontSee('client_contact.created')
        ->assertDontSee('client_contact.updated');
});

it('masque les événements et le contexte des contacts sans clients.contacts.view même par modification directe de l’onglet', function (): void {
    $actor = clientActivityTimelineActor();

    $client = app(CreateClient::class)->handle($actor, [
        'type' => 'company',
        'legal_name' => 'Société Contacts Masqués',
    ]);

    $contact = app(CreateClientContact::class)->handle($actor, $client->fresh(), [
        'first_name' => 'Secret',
        'last_name' => 'Confidentiel',
    ]);

    app(UpdateClientContact::class)->handle($actor, $client->fresh(), $contact->getKey(), [
        'first_name' => 'Secret',
        'last_name' => 'Toujours Confidentiel',
    ]);

    app(CreateClientAddress::class)->handle($actor, $client->fresh(), [
        'line_1' => '1 rue Visible',
        'postal_code' => '75001',
        'city' => 'Paris',
    ]);

    $viewer = clientActivityTimelineViewer('clients.clients.view');

    $component = Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    // Direct Livewire state manipulation must not bypass the server filtering.
    $component
        ->set('activeTab', 'history')
        ->assertSee('Création du client')
        ->assertSee('Création d’une adresse')
        ->assertDontSee('Création d’un contact')
        ->assertDontSee('Modification d’un contact')
        ->assertDontSee('Confidentiel')
        ->assertDontSee('client_contact')
        ->assertDontSee('previous_last_name');

    $component
        ->set('activeTab', 'contacts')
        ->assertSet('activeTab', 'general')
        ->assertDontSee('Confidentiel');
});

it('affiche les notes dans l’historique avec clients.contacts.view', function (): void {
    $actor = clientActivityTimelineActor();
    $client = app(CreateClient::class)->handle($actor, [
        'type' => 'company',
        'legal_name' => 'Société Notes Timeline',
    ]);
    app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note visible dans l’historique.',
        'noted_at' => '2026-02-01 10:00:00',
    ]);

    $viewer = clientActivityTimelineViewer(
        'clients.clients.view',
        'clients.contacts.view',
    );

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Note')
        ->assertSee('Note ajoutée')
        ->assertSee('Note visible dans l’historique.')
        ->assertSee($actor->name)
        ->assertSee('01/02/2026 10:00')
        ->assertSee('Création du client');
});

it('masque les notes de l’historique sans clients.contacts.view', function (): void {
    $actor = clientActivityTimelineActor();
    $client = app(CreateClient::class)->handle($actor, [
        'type' => 'company',
        'legal_name' => 'Société Timeline Masquée',
    ]);
    app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Contenu confidentiel.',
    ]);

    $viewer = clientActivityTimelineViewer('clients.clients.view');

    $component = Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'history')
        ->assertSee('Création du client')
        ->assertDontSee('Contenu confidentiel.')
        ->assertDontSee('Note ajoutée');

    $component
        ->set('activeTab', 'notes')
        ->assertSet('activeTab', 'general')
        ->assertDontSee('Contenu confidentiel.');
});

it('affiche les notes d’un client archivé avec les permissions existantes', function (): void {
    $actor = clientActivityTimelineActor();
    $client = app(CreateClient::class)->handle($actor, [
        'type' => 'company',
        'legal_name' => 'Société Archivée Notes',
    ]);
    app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note avant archivage.',
        'noted_at' => '2026-02-01 10:00:00',
    ]);
    $client->archive();

    $viewer = clientActivityTimelineViewer(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.archives.view',
    );

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Note avant archivage.')
        ->assertSee('Note ajoutée');
});
