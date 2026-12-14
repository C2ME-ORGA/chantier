<?php

use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Filament\Pages\ClientsPage;
use App\Filament\Pages\EditClientPage;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientArchivesDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientArchivesAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientArchivesViewer(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(['identity.admin_panel.access', 'clients.clients.view']);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientArchivesArchivistWithoutArchiveAccess(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo([
        'identity.admin_panel.access',
        'clients.clients.view',
        'clients.clients.archive',
    ]);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientArchivesCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

function clientArchivesArchivedCompany(string $legalName): Client
{
    $client = clientArchivesCompany($legalName);
    $client->archive();

    return $client;
}

it('affiche les clients actifs et exclut les archivés par défaut', function (): void {
    $active = clientArchivesCompany('Client actif par défaut');
    $archived = clientArchivesCompany('Client archivé par défaut');
    $archived->archive();

    Livewire::actingAs(clientArchivesDirector())
        ->test(ClientsPage::class)
        ->assertCanSeeTableRecords([$active])
        ->assertCanNotSeeTableRecords([$archived]);
});

it('permet au DIR de consulter les clients archivés et tous', function (): void {
    $active = clientArchivesCompany('Client actif filtre DIR');
    $archived = clientArchivesCompany('Client archivé filtre DIR');
    $archived->archive();

    Livewire::actingAs(clientArchivesDirector())
        ->test(ClientsPage::class)
        ->filterTable('archive_state', 'archived')
        ->assertCanSeeTableRecords([$archived])
        ->assertCanNotSeeTableRecords([$active]);

    Livewire::actingAs(clientArchivesDirector())
        ->test(ClientsPage::class)
        ->filterTable('archive_state', 'all')
        ->assertCanSeeTableRecords([$active, $archived]);
});

it('permet à un ADM disposant de archives.view de consulter les clients archivés', function (): void {
    $archived = clientArchivesCompany('Client archivé filtre ADM');
    $archived->archive();

    Livewire::actingAs(clientArchivesAdmin())
        ->test(ClientsPage::class)
        ->filterTable('archive_state', 'archived')
        ->assertCanSeeTableRecords([$archived]);

    $this->actingAs(clientArchivesAdmin())
        ->get(ViewClientPage::getUrl(['client' => $archived->getKey()]))
        ->assertOk()
        ->assertSee('Archivé');
});

it('ne propose pas les archives et refuse le forçage sans archives.view', function (): void {
    $viewer = clientArchivesViewer();
    $archived = clientArchivesCompany('Client archivé protégé');
    $archived->archive();

    Livewire::actingAs($viewer)
        ->test(ClientsPage::class)
        ->assertTableFilterExists(
            'archive_state',
            fn (SelectFilter $filter): bool => array_keys($filter->getOptions()) === ['active'],
        )
        ->assertCanNotSeeTableRecords([$archived]);

    $component = Livewire::actingAs($viewer)->test(ClientsPage::class);
    $filter = $component->instance()->getTable()->getFilter('archive_state');

    expect($filter)->toBeInstanceOf(SelectFilter::class);

    expect(fn () => $filter->apply(Client::query(), ['value' => 'archived']))
        ->toThrow(AuthorizationException::class, 'Vous n’êtes pas autorisé à consulter les archives clients.');
});

it('permet à un utilisateur autorisé de consulter un client actif', function (): void {
    $client = clientArchivesCompany('Client actif consultable');

    $this->actingAs(clientArchivesDirector())
        ->get(ViewClientPage::getUrl(['client' => $client->getKey()]))
        ->assertOk()
        ->assertSee($client->reference)
        ->assertSee('Client actif consultable')
        ->assertDontSee('Archivé');
});

it('permet de consulter un client archivé en lecture seule', function (): void {
    $client = clientArchivesCompany('Client archivé consultable');
    $client->archive();

    $this->actingAs(clientArchivesDirector())
        ->get(ViewClientPage::getUrl(['client' => $client->getKey()]))
        ->assertOk()
        ->assertSee('Archivé')
        ->assertSee('Restaurer')
        ->assertDontSee('Modifier')
        ->assertDontSee('Ajouter un établissement')
        ->assertDontSee('Ajouter un contact')
        ->assertDontSee('Ajouter une adresse')
        ->assertDontSee('Ajouter une note');
});

it('refuse la consultation directe d’un client archivé sans archives.view', function (): void {
    $client = clientArchivesCompany('Client archivé inaccessible');
    $client->archive();

    $this->actingAs(clientArchivesViewer())
        ->get(ViewClientPage::getUrl(['client' => $client->getKey()]))
        ->assertForbidden();
});

it('refuse toujours la modification directe d’un client archivé', function (): void {
    $client = clientArchivesCompany('Client archivé non modifiable');
    $client->archive();

    $this->actingAs(clientArchivesDirector())
        ->get(EditClientPage::getUrl(['client' => $client->getKey()]))
        ->assertNotFound();
});

it('archive un client depuis la liste avec confirmation sans archiver ses enfants', function (): void {
    $actor = clientArchivesDirector();
    $client = clientArchivesCompany('Client à archiver depuis la liste');
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->for($client)->create();
    $address = ClientAddress::factory()->create(['client_id' => $client->id]);

    $component = Livewire::actingAs($actor)->test(ClientsPage::class);

    $component
        ->mountAction(TestAction::make('archive')->table($client))
        ->assertActionMounted(TestAction::make('archive')->table($client))
        ->assertMountedActionModalSee('Archiver ce client ?')
        ->callMountedAction();

    expect(Client::withArchived()->findOrFail($client->id)->archived_at)->not->toBeNull()
        ->and(ClientEstablishment::withArchived()->findOrFail($establishment->id)->archived_at)->toBeNull()
        ->and(ClientContact::withArchived()->findOrFail($contact->id)->archived_at)->toBeNull()
        ->and(ClientAddress::withArchived()->findOrFail($address->id)->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()
            ->where('action', 'archived')
            ->where('subject_type', Client::class)
            ->where('subject_id', $client->id)
            ->count())->toBe(1);
});

it('archive un client depuis la fiche et bascule en lecture seule', function (): void {
    $actor = clientArchivesDirector();
    $client = clientArchivesCompany('Client à archiver depuis la fiche');

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->mountAction('archiveClient')
        ->assertActionMounted('archiveClient')
        ->assertMountedActionModalSee('Archiver ce client ?')
        ->callMountedAction()
        ->assertSee('Archivé')
        ->assertSee('Restaurer')
        ->assertDontSee('Modifier');

    expect(Client::withArchived()->findOrFail($client->id)->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()
            ->where('action', 'archived')
            ->where('subject_type', Client::class)
            ->where('subject_id', $client->id)
            ->count())->toBe(1);
});

it('redirige après archivage sans archives.view pour ne pas exposer la fiche archivée', function (): void {
    $actor = clientArchivesArchivistWithoutArchiveAccess();
    $client = clientArchivesCompany('Client archivé sans accès archives');

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->mountAction('archiveClient')
        ->assertMountedActionModalSee('Archiver ce client ?')
        ->callMountedAction()
        ->assertRedirect(ClientsPage::getUrl());

    expect(Client::withArchived()->findOrFail($client->id)->archived_at)->not->toBeNull();
});

it('masque l’archivage sans la permission dédiée', function (): void {
    $actor = clientArchivesAdmin();
    $client = clientArchivesCompany('Client non archivable par ADM');

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertActionHidden('archiveClient');

    Livewire::actingAs($actor)
        ->test(ClientsPage::class)
        ->assertActionHidden(TestAction::make('archive')->table($client));
});

it('masque l’archivage d’un client déjà archivé', function (): void {
    $actor = clientArchivesDirector();
    $client = clientArchivesCompany('Client déjà archivé');
    $client->archive();

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertActionHidden('archiveClient');
});

it('conserve les protections des clients fusionnés', function (): void {
    $actor = clientArchivesDirector();
    $target = clientArchivesCompany('Client cible fusion');
    $source = clientArchivesCompany('Client source fusion');

    $source->forceFill([
        'merged_into_client_id' => $target->id,
        'merged_at' => now(),
    ])->save();

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $source->id])
        ->assertActionHidden('archiveClient')
        ->assertActionHidden('restoreClient');

    Livewire::actingAs($actor)
        ->test(ClientsPage::class)
        ->assertActionHidden(TestAction::make('archive')->table($source));
});

it('restaure un client depuis la fiche avec confirmation', function (): void {
    $actor = clientArchivesDirector();
    $client = clientArchivesCompany('Client à restaurer');
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $establishment->archive();
    $client->archive();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component
        ->mountAction('restoreClient')
        ->assertActionMounted('restoreClient')
        ->assertMountedActionModalSee('Restaurer ce client ?')
        ->callMountedAction()
        ->assertDontSee('Archivé')
        ->assertSee('Modifier')
        ->assertSee('Archiver');

    expect(Client::withArchived()->findOrFail($client->id)->archived_at)->toBeNull()
        ->and(ClientEstablishment::withArchived()->findOrFail($establishment->id)->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()
            ->where('action', 'restored')
            ->where('subject_type', Client::class)
            ->where('subject_id', $client->id)
            ->count())->toBe(1);
});

it('masque la restauration sans la permission dédiée', function (): void {
    $actor = clientArchivesAdmin();
    $client = clientArchivesCompany('Client non restaurable par ADM');
    $client->archive();

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertActionHidden('restoreClient');
});

it('affiche l’historique du client et de ses enfants dans l’ordre chronologique', function (): void {
    $actor = clientArchivesDirector();
    $client = clientArchivesCompany('Client avec historique');
    $other = clientArchivesCompany('Autre client historique');
    $establishment = ClientEstablishment::factory()->for($client)->create();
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
        'occurred_at' => now()->subMinutes(5),
        'context' => ['client_id' => $client->id],
    ]);
    ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->id,
        'action' => 'restored',
        'actor_user_id' => $actor->id,
        'occurred_at' => now(),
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
        'subject_type' => $establishment->getMorphClass(),
        'subject_id' => $establishment->id,
        'action' => 'archived',
        'actor_user_id' => $actor->id,
        'occurred_at' => now()->subMinutes(10),
        'context' => ['client_id' => $client->id, 'marker' => 'child-event'],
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
        ->assertSee('Archivage')
        ->assertSee('Restauration')
        ->assertSee($actor->name)
        ->assertSee('Établissement')
        ->assertDontSee('other-client-event')
        ->assertDontSee('child-event')
        ->assertDontSee('candidate-event');

    $html = $component->html();

    expect(strpos($html, 'Restauration'))->toBeLessThan(strpos($html, 'Archivage'));
});

it('affiche un auteur neutre lorsque l’utilisateur du journal a été supprimé', function (): void {
    $actor = clientArchivesDirector();
    $client = clientArchivesCompany('Client avec auteur supprimé');

    ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->id,
        'action' => 'archived',
        'actor_user_id' => null,
        'occurred_at' => now(),
        'context' => ['client_id' => $client->id],
    ]);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Archivage')
        ->assertSee('Utilisateur inconnu');
});

it('refuse une nouvelle requête si clients.clients.view est révoquée après le montage', function (): void {
    $actor = clientArchivesViewer();
    $client = clientArchivesCompany('Client révocation consultation');

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $actor->revokePermissionTo('clients.clients.view');

    $component->call('$refresh')->assertForbidden();
});

it('refuse une nouvelle requête sur un client archivé si clients.archives.view est révoquée après le montage', function (): void {
    $actor = clientArchivesViewer();
    $actor->givePermissionTo('clients.archives.view');
    $client = clientArchivesCompany('Client archivé révocation archives');
    $client->archive();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $actor->revokePermissionTo('clients.archives.view');

    $component->call('$refresh')->assertForbidden();
});

it('refuse une action d’archivage si clients.clients.view est révoquée après le montage', function (): void {
    $actor = clientArchivesViewer();
    $actor->givePermissionTo('clients.clients.archive');
    $client = clientArchivesCompany('Client action révocation consultation');

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component->mountAction('archiveClient');

    $actor->revokePermissionTo('clients.clients.view');

    $component->callMountedAction()->assertForbidden();

    expect(Client::withArchived()->find($client->id)->archived_at)->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'archived')->count())->toBe(0);
});

it('refuse une action de restauration si clients.archives.view est révoquée après le montage', function (): void {
    $actor = clientArchivesViewer();
    $actor->givePermissionTo(['clients.archives.view', 'clients.clients.restore']);
    $client = clientArchivesCompany('Client action révocation archives');
    $client->archive();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    $component->mountAction('restoreClient');

    $actor->revokePermissionTo('clients.archives.view');

    $component->callMountedAction()->assertForbidden();

    expect(Client::withArchived()->find($client->id)->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'restored')->count())->toBe(0);
});
