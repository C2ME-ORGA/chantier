<?php

use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function associatedArchivesDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function associatedArchivesAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function associatedArchivesViewer(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(['identity.admin_panel.access', 'clients.clients.view']);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function associatedArchivesContactViewer(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo([
        'identity.admin_panel.access',
        'clients.clients.view',
        'clients.archives.view',
    ]);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function associatedArchivesRestoreWithoutArchiveAccess(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo([
        'identity.admin_panel.access',
        'clients.clients.view',
        'clients.clients.restore',
    ]);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function associatedArchivesCompany(string $legalName = 'Client Associated CHAN-52'): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

function associatedArchivesEstablishment(Client $client, string $name, bool $archived = false): ClientEstablishment
{
    $establishment = ClientEstablishment::factory()->for($client)->create(['name' => $name]);

    if ($archived) {
        $establishment->archive();
    }

    return $establishment;
}

function associatedArchivesContact(Client $client, string $lastName, bool $archived = false): ClientContact
{
    $contact = ClientContact::factory()->for($client)->create(['last_name' => $lastName]);

    if ($archived) {
        $contact->archive();
    }

    return $contact;
}

function associatedArchivesAddress(Client $client, string $line1, bool $archived = false): ClientAddress
{
    $address = ClientAddress::factory()->create([
        'client_id' => $client->id,
        'line_1' => $line1,
    ]);

    if ($archived) {
        $address->archive();
    }

    return $address;
}

it('affiche par défaut uniquement les enfants actifs', function (): void {
    $client = associatedArchivesCompany();
    $activeEstablishment = associatedArchivesEstablishment($client, 'Établissement actif');
    $archivedEstablishment = associatedArchivesEstablishment($client, 'Établissement archivé', archived: true);
    $activeContact = associatedArchivesContact($client, 'ContactActif');
    $archivedContact = associatedArchivesContact($client, 'ContactArchive', archived: true);
    $activeAddress = associatedArchivesAddress($client, '1 rue Active');
    $archivedAddress = associatedArchivesAddress($client, '1 rue Archive', archived: true);

    $component = Livewire::actingAs(associatedArchivesDirector())
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'establishments')
        ->assertSee($activeEstablishment->name)
        ->assertDontSee($archivedEstablishment->name);

    $component
        ->set('activeTab', 'contacts')
        ->assertSee($activeContact->last_name)
        ->assertDontSee($archivedContact->last_name);

    $component
        ->set('activeTab', 'addresses')
        ->assertSee($activeAddress->line_1)
        ->assertDontSee($archivedAddress->line_1);
});

it('filtre indépendamment les établissements, contacts et adresses', function (): void {
    $client = associatedArchivesCompany();
    associatedArchivesEstablishment($client, 'Établissement actif');
    $archivedEstablishment = associatedArchivesEstablishment($client, 'Établissement archivé', archived: true);
    associatedArchivesContact($client, 'ContactActif');
    $archivedContact = associatedArchivesContact($client, 'ContactArchive', archived: true);
    associatedArchivesAddress($client, '1 rue Active');
    $archivedAddress = associatedArchivesAddress($client, '1 rue Archive', archived: true);

    $component = Livewire::actingAs(associatedArchivesDirector())
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('establishmentsState', 'archived')
        ->set('contactsState', 'all')
        ->set('addressesState', 'active')
        ->assertSet('establishmentsState', 'archived')
        ->assertSet('contactsState', 'all')
        ->assertSet('addressesState', 'active');

    $component
        ->set('activeTab', 'establishments')
        ->assertSee($archivedEstablishment->name);

    $component
        ->set('activeTab', 'contacts')
        ->assertSee($archivedContact->last_name);

    $component
        ->set('activeTab', 'addresses')
        ->assertDontSee($archivedAddress->line_1);
});

it('conserve le filtre dans l’URL', function (): void {
    $client = associatedArchivesCompany();
    $archivedEstablishment = associatedArchivesEstablishment($client, 'Établissement URL archivé', archived: true);

    $this->actingAs(associatedArchivesDirector())
        ->get(ViewClientPage::getUrl(['client' => $client->id]).'?tab=establishments&establishments_state=archived')
        ->assertOk()
        ->assertSee($archivedEstablishment->name);
});

it('refuse le forçage des filtres archivés sans archives.view', function (): void {
    $client = associatedArchivesCompany();
    $archivedEstablishment = associatedArchivesEstablishment($client, 'Établissement protégé', archived: true);
    $viewer = associatedArchivesViewer();

    $component = Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'establishments')
        ->set('establishmentsState', 'archived');

    $component->assertDontSee($archivedEstablishment->name);

    $this->actingAs($viewer)
        ->get(ViewClientPage::getUrl(['client' => $client->id]).'?tab=establishments&establishments_state=archived')
        ->assertForbidden();

    expect(ClientEstablishment::withArchived()->findOrFail($archivedEstablishment->id)->archived_at)->not->toBeNull();
});

it('archive un établissement depuis la fiche sans archiver ses enfants', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $establishment = associatedArchivesEstablishment($client, 'Établissement à archiver');
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create(['last_name' => 'ContactEnfant']);
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create(['line_1' => '2 rue Enfant']);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'establishments')
        ->mountAction('archiveEstablishment', ['establishment' => $establishment->id])
        ->assertActionMounted('archiveEstablishment')
        ->assertMountedActionModalSee('Archiver cet établissement ?')
        ->callMountedAction();

    expect(ClientEstablishment::withArchived()->findOrFail($establishment->id)->archived_at)->not->toBeNull()
        ->and(ClientContact::withArchived()->findOrFail($contact->id)->archived_at)->toBeNull()
        ->and(ClientAddress::withArchived()->findOrFail($address->id)->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()
            ->where('action', 'archived')
            ->where('subject_type', ClientEstablishment::class)
            ->where('subject_id', $establishment->id)
            ->count())->toBe(1);
});

it('restaure un établissement archivé depuis la fiche', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $establishment = associatedArchivesEstablishment($client, 'Établissement à restaurer', archived: true);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'establishments')
        ->set('establishmentsState', 'archived')
        ->mountAction('restoreEstablishment', ['establishment' => $establishment->id])
        ->assertActionMounted('restoreEstablishment')
        ->assertMountedActionModalSee('Restaurer cet établissement ?')
        ->callMountedAction();

    expect(ClientEstablishment::withArchived()->findOrFail($establishment->id)->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()
            ->where('action', 'restored')
            ->where('subject_type', ClientEstablishment::class)
            ->where('subject_id', $establishment->id)
            ->count())->toBe(1);
});

it('archive et restaure un contact archivé depuis la fiche', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $contact = associatedArchivesContact($client, 'ContactCycle');

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'contacts')
        ->mountAction('archiveContact', ['contact' => $contact->id])
        ->assertMountedActionModalSee('Archiver ce contact ?')
        ->callMountedAction();

    expect(ClientContact::withArchived()->findOrFail($contact->id)->archived_at)->not->toBeNull();

    $component
        ->set('contactsState', 'archived')
        ->mountAction('restoreContact', ['contact' => $contact->id])
        ->assertMountedActionModalSee('Restaurer ce contact ?')
        ->callMountedAction();

    expect(ClientContact::withArchived()->findOrFail($contact->id)->archived_at)->toBeNull();
});

it('archive et restaure une adresse archivée depuis la fiche', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $address = associatedArchivesAddress($client, '3 rue Cycle');

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'addresses')
        ->mountAction('archiveAddress', ['address' => $address->id])
        ->assertMountedActionModalSee('Archiver cette adresse ?')
        ->callMountedAction();

    expect(ClientAddress::withArchived()->findOrFail($address->id)->archived_at)->not->toBeNull();

    $component
        ->set('addressesState', 'archived')
        ->mountAction('restoreAddress', ['address' => $address->id])
        ->assertMountedActionModalSee('Restaurer cette adresse ?')
        ->callMountedAction();

    expect(ClientAddress::withArchived()->findOrFail($address->id)->archived_at)->toBeNull();
});

it('masque les actions de cycle de vie pour ADM', function (): void {
    $actor = associatedArchivesAdmin();
    $client = associatedArchivesCompany();
    $activeEstablishment = associatedArchivesEstablishment($client, 'Établissement ADM actif');
    $archivedEstablishment = associatedArchivesEstablishment($client, 'Établissement ADM archivé', archived: true);
    $archivedContact = associatedArchivesContact($client, 'ContactADMArchive', archived: true);
    $archivedAddress = associatedArchivesAddress($client, '4 rue ADM', archived: true);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'establishments')
        ->assertActionHidden('archiveEstablishment', ['establishment' => $activeEstablishment->id])
        ->assertActionHidden('restoreEstablishment', ['establishment' => $archivedEstablishment->id]);

    $component
        ->set('contactsState', 'archived')
        ->set('activeTab', 'contacts')
        ->assertActionHidden('restoreContact', ['contact' => $archivedContact->id]);

    $component
        ->set('addressesState', 'archived')
        ->set('activeTab', 'addresses')
        ->assertActionHidden('restoreAddress', ['address' => $archivedAddress->id]);
});

it('masque la modification des enfants archivés', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $establishment = associatedArchivesEstablishment($client, 'Établissement archivé non modifiable', archived: true);
    $contact = associatedArchivesContact($client, 'ContactArchiveNonModifiable', archived: true);
    $address = associatedArchivesAddress($client, '8 rue ArchiveNonModifiable', archived: true);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'establishments')
        ->set('establishmentsState', 'archived')
        ->assertActionHidden('editEstablishment', ['establishment' => $establishment->id]);

    $component
        ->set('activeTab', 'contacts')
        ->set('contactsState', 'archived')
        ->assertActionHidden('editContact', ['contact' => $contact->id]);

    $component
        ->set('activeTab', 'addresses')
        ->set('addressesState', 'archived')
        ->assertActionHidden('editAddress', ['address' => $address->id]);
});

it('ramène une valeur de filtre inconnue à un état sûr', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $archivedEstablishment = associatedArchivesEstablishment($client, 'Établissement filtre invalide', archived: true);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'establishments')
        ->set('establishmentsState', 'invalid')
        ->assertDontSee($archivedEstablishment->name);
});

it('masque les actions si le client parent est archivé', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $establishment = associatedArchivesEstablishment($client, 'Établissement parent archivé');
    $contact = associatedArchivesContact($client, 'Contact parent archivé');
    $address = associatedArchivesAddress($client, '5 rue parent archivé');
    $client->archive();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'establishments')
        ->assertSee($establishment->name)
        ->assertActionHidden('archiveEstablishment', ['establishment' => $establishment->id])
        ->assertActionHidden('editEstablishment', ['establishment' => $establishment->id]);

    $component
        ->set('activeTab', 'contacts')
        ->assertSee($contact->last_name)
        ->assertActionHidden('archiveContact', ['contact' => $contact->id])
        ->assertActionHidden('editContact', ['contact' => $contact->id]);

    $component
        ->set('activeTab', 'addresses')
        ->assertSee($address->line_1)
        ->assertActionHidden('archiveAddress', ['address' => $address->id])
        ->assertActionHidden('editAddress', ['address' => $address->id]);
});

it('masque les actions si le client parent est fusionné', function (): void {
    $actor = associatedArchivesDirector();
    $target = associatedArchivesCompany('Client cible associé');
    $client = associatedArchivesCompany('Client fusionné associé');
    $establishment = associatedArchivesEstablishment($client, 'Établissement fusionné');
    $client->forceFill([
        'merged_into_client_id' => $target->id,
        'merged_at' => now(),
    ])->save();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'establishments')
        ->assertActionHidden('archiveEstablishment', ['establishment' => $establishment->id])
        ->assertActionHidden('editEstablishment', ['establishment' => $establishment->id]);
});

it('masque les actions des enfants d’un établissement archivé', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $establishment = associatedArchivesEstablishment($client, 'Établissement parent archivé');
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create(['last_name' => 'ContactEnfantArchive']);
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create(['line_1' => '6 rue EnfantArchive']);
    $establishment->archive();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->set('activeTab', 'contacts')
        ->assertActionHidden('archiveContact', ['contact' => $contact->id])
        ->assertActionHidden('editContact', ['contact' => $contact->id]);

    $component
        ->set('activeTab', 'addresses')
        ->assertActionHidden('archiveAddress', ['address' => $address->id])
        ->assertActionHidden('editAddress', ['address' => $address->id]);
});

it('n’expose pas les établissements archivés dans les formulaires de rattachement', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $active = associatedArchivesEstablishment($client, 'Établissement proposé');
    $archived = associatedArchivesEstablishment($client, 'Établissement non proposé', archived: true);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->mountAction('createContact')
        ->assertMountedActionModalSee($active->name)
        ->assertMountedActionModalDontSee($archived->name)
        ->call('unmountAction')
        ->mountAction('createAddress')
        ->assertMountedActionModalSee($active->name)
        ->assertMountedActionModalDontSee($archived->name);
});

// Ces tests couvrent la visibilité et le montage des actions côté Filament.
// Les règles métier correspondantes sont démontrées par les tests des Actions
// du domaine Clients (ClientContactActionsTest, ClientAddressActionsTest,
// ClientRestoreActionsTest) : une action masquée ne doit jamais être
// considérée comme la preuve d'un contrôle métier.

it('ne monte pas l’action de modification d’un contact sous établissement archivé', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $establishment = associatedArchivesEstablishment($client, 'Établissement contact archivé');
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create([
        'last_name' => 'ContactInitial',
    ]);
    $establishment->archive();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->assertActionHidden('editContact', ['contact' => $contact->id])
        ->mountAction('editContact', ['contact' => $contact->id])
        ->assertActionNotMounted()
        ->callMountedAction();

    expect($contact->fresh()->last_name)->toBe('ContactInitial')
        ->and($contact->fresh()->client_establishment_id)->toBe($establishment->id);
});

it('ne monte pas l’action de modification d’une adresse sous établissement archivé', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $establishment = associatedArchivesEstablishment($client, 'Établissement adresse archivé');
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create([
        'line_1' => 'AdresseInitiale',
    ]);
    $establishment->archive();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->assertActionHidden('editAddress', ['address' => $address->id])
        ->mountAction('editAddress', ['address' => $address->id])
        ->assertActionNotMounted()
        ->callMountedAction();

    expect($address->fresh()->line_1)->toBe('AdresseInitiale')
        ->and($address->fresh()->client_establishment_id)->toBe($establishment->id);
});

it('ne monte pas l’action de restauration sans permission de consultation des archives', function (): void {
    $actor = associatedArchivesRestoreWithoutArchiveAccess();
    $client = associatedArchivesCompany();
    $establishment = associatedArchivesEstablishment($client, 'Établissement restauration protégée');
    $establishment->archive();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->assertActionHidden('restoreEstablishment', ['establishment' => $establishment->id])
        ->mountAction('restoreEstablishment', ['establishment' => $establishment->id])
        ->assertActionNotMounted()
        ->callMountedAction();

    expect(ClientEstablishment::withArchived()->findOrFail($establishment->id)->archived_at)->not->toBeNull();
});

it('ne monte pas l’action d’archivage visant un établissement d’un autre client', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany('Client A injection');
    $otherClient = associatedArchivesCompany('Client B injection');
    $otherEstablishment = associatedArchivesEstablishment($otherClient, 'Établissement autre client');

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->assertActionHidden('archiveEstablishment', ['establishment' => $otherEstablishment->id])
        ->mountAction('archiveEstablishment', ['establishment' => $otherEstablishment->id])
        ->assertActionNotMounted()
        ->callMountedAction();

    expect(ClientEstablishment::withArchived()->findOrFail($otherEstablishment->id)->archived_at)->toBeNull();
});

it('présente le conflit de contact principal lors d’une restauration', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $archivedPrimary = associatedArchivesContact($client, 'PrincipalArchive');
    $archivedPrimary->forceFill(['is_primary' => true])->save();
    $archivedPrimary->archive();
    $activePrimary = associatedArchivesContact($client, 'PrincipalActif');
    $activePrimary->forceFill(['is_primary' => true])->save();

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'contacts')
        ->set('contactsState', 'archived')
        ->mountAction('restoreContact', ['contact' => $archivedPrimary->id])
        ->callMountedAction()
        ->assertNotified('Restauration impossible');

    expect(ClientContact::withArchived()->findOrFail($archivedPrimary->id)->archived_at)->not->toBeNull();
});

it('présente le conflit d’adresse principale lors d’une restauration', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany();
    $type = ClientAddressType::factory()->create();
    $archivedPrimary = associatedArchivesAddress($client, '9 rue PrincipaleArchive');
    $archivedPrimary->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);
    $archivedPrimary->archive();
    $activePrimary = associatedArchivesAddress($client, '10 rue PrincipaleActive');
    $activePrimary->typeAssignments()->create([
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'addresses')
        ->set('addressesState', 'archived')
        ->mountAction('restoreAddress', ['address' => $archivedPrimary->id])
        ->callMountedAction()
        ->assertNotified('Restauration impossible');

    expect(ClientAddress::withArchived()->findOrFail($archivedPrimary->id)->archived_at)->not->toBeNull();
});

it('affiche les noms et catégories des événements enfants dans l’historique', function (): void {
    $actor = associatedArchivesDirector();
    $client = associatedArchivesCompany('Client historique associé');
    $establishment = associatedArchivesEstablishment($client, 'Établissement historique', archived: true);
    $contact = associatedArchivesContact($client, 'ContactHistorique', archived: true);
    $address = associatedArchivesAddress($client, '7 rue Historique');
    $address->update(['label' => 'AdresseHistorique']);
    $address->archive();
    $other = associatedArchivesCompany('Autre client associé');
    $candidate = ClientDuplicateCandidate::create([
        'client_id' => min($client->id, $other->id),
        'candidate_client_id' => max($client->id, $other->id),
        'level' => 'probable',
        'score' => 80,
        'reasons' => [],
        'status' => ClientDuplicateCandidateStatus::Open,
        'detected_at' => now(),
    ]);

    ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now()->subMinutes(4),
        'context' => ['client_id' => $client->id],
    ]);
    ClientActivityLog::create([
        'subject_type' => $establishment->getMorphClass(),
        'subject_id' => $establishment->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now()->subMinutes(3),
        'context' => ['client_id' => $client->id],
    ]);
    ClientActivityLog::create([
        'subject_type' => $contact->getMorphClass(),
        'subject_id' => $contact->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now()->subMinutes(2),
        'context' => ['client_id' => $client->id],
    ]);
    ClientActivityLog::create([
        'subject_type' => $address->getMorphClass(),
        'subject_id' => $address->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now()->subMinute(),
        'context' => ['client_id' => $client->id],
    ]);
    ClientActivityLog::create([
        'subject_type' => $other->getMorphClass(),
        'subject_id' => $other->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now(),
        'context' => ['client_id' => $other->id, 'marker' => 'other-client-event'],
    ]);
    ClientActivityLog::create([
        'subject_type' => $candidate->getMorphClass(),
        'subject_id' => $candidate->id,
        'action' => 'duplicate_candidate.created',
        'actor_user_id' => $actor->id,
        'occurred_at' => now(),
        'context' => ['client_id' => $client->id, 'marker' => 'candidate-event'],
    ]);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Client')
        ->assertSee('Établissement')
        ->assertSee('Contact')
        ->assertSee('Adresse')
        ->assertSee('Établissement historique')
        ->assertSee('ContactHistorique')
        ->assertSee('AdresseHistorique')
        ->assertDontSee('other-client-event')
        ->assertDontSee('candidate-event');

    expect($component->html())->toContain('Adresse');
});

it('exclut les événements contacts de l’historique sans contacts.view', function (): void {
    $actor = associatedArchivesContactViewer();
    $client = associatedArchivesCompany('Client historique contacts protégés');
    $contact = associatedArchivesContact($client, 'ContactMasque');
    $establishment = associatedArchivesEstablishment($client, 'Établissement visible');

    $contactLog = ClientActivityLog::create([
        'subject_type' => $contact->getMorphClass(),
        'subject_id' => $contact->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now(),
        'context' => ['client_id' => $client->id],
    ]);
    ClientActivityLog::create([
        'subject_type' => $establishment->getMorphClass(),
        'subject_id' => $establishment->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now(),
        'context' => ['client_id' => $client->id],
    ]);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Établissement visible')
        ->assertSee('Établissement archivé')
        ->assertDontSee('ContactMasque')
        ->assertDontSee('Contact archivé')
        ->assertDontSee('client-history-log-'.$contactLog->getKey(), false);

    preg_match('/<select[^>]*id="history-category".*?<\/select>/s', $component->html(), $categorySelect);
    $categorySelectHtml = $categorySelect[0] ?? '';

    expect($categorySelectHtml)
        ->toContain('Toutes les catégories')
        ->toContain('value="contact"')
        ->not->toContain('ContactMasque')
        ->not->toContain('Établissement visible')
        ->and($component->instance()->getViewData()['historyPaginator']?->total())->toBe(1);
});
