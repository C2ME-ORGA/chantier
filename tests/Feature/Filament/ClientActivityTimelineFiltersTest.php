<?php

use App\Domains\Clients\Data\ClientActivityTimelineCategory;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientTimelineFilterPageUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientTimelineFilterPageActor(): User
{
    return clientTimelineFilterPageUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.interactions.view',
        'clients.conditions_commerciales.view',
        'documents.documents.view',
        'documents.versions.view',
    );
}

function clientTimelineFilterPageLog(
    Client $client,
    User $actor,
    string $occurredAt,
    string $action = ClientActivityRecorder::ACTION_CLIENT_UPDATED,
): ClientActivityLog {
    return ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => $action,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => $occurredAt,
        'context' => [],
    ]);
}

it('affiche les contrôles de filtre dans l’onglet historique', function (): void {
    $actor = clientTimelineFilterPageActor();
    $client = Client::factory()->create();

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Catégorie')
        ->assertSee('Date de début')
        ->assertSee('Date de fin')
        ->assertSee('Réinitialiser les filtres')
        ->assertSee('Toutes les catégories')
        ->assertSee('Interactions commerciales (toutes)')
        ->assertSee('Interaction — Appel téléphonique');
});

it('filtre l’historique par catégorie puis réinitialise les filtres', function (): void {
    $actor = clientTimelineFilterPageActor();
    $client = Client::factory()->create();
    clientTimelineFilterPageLog($client, $actor, '2026-03-01 09:00:00', ClientActivityRecorder::ACTION_CLIENT_CREATED);
    clientTimelineFilterPageLog($client, $actor, '2026-03-06 09:00:00', ClientActivityRecorder::ACTION_DOCUMENT_CREATED);
    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'content' => 'Note timeline filtrée.',
        'noted_at' => '2026-03-07 09:00:00',
    ]);
    ClientInteraction::factory()->for($client)->create([
        'category' => ClientInteraction::CATEGORY_CALL,
        'title' => 'Appel timeline filtré.',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-08 09:00:00',
    ]);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Création du client')
        ->assertSee('Note timeline filtrée.')
        ->assertSee('Appel timeline filtré.')
        ->set('historyCategory', ClientActivityTimelineCategory::NOTE)
        ->assertSet('historyCategory', ClientActivityTimelineCategory::NOTE)
        ->assertSee('Note timeline filtrée.')
        ->assertDontSee('Appel timeline filtré.')
        ->assertDontSee('Création du client');

    expect($component->instance()->getViewData()['historyPaginator']->total())->toBe(1);

    $component
        ->set('historyCategory', ClientInteraction::CATEGORY_CALL)
        ->assertSee('Appel timeline filtré.')
        ->assertDontSee('Note timeline filtrée.')
        ->set('historyCategory', ClientActivityTimelineCategory::DOCUMENT)
        ->assertSee('Document ajouté')
        ->assertDontSee('Appel timeline filtré.')
        ->call('resetHistoryFilters')
        ->assertSet('historyCategory', ClientActivityTimelineCategory::ALL)
        ->assertSee('Création du client')
        ->assertSee('Note timeline filtrée.')
        ->assertSee('Appel timeline filtré.');
});

it('filtre l’historique par période avec bornes inclusives', function (): void {
    $actor = clientTimelineFilterPageActor();
    $client = Client::factory()->create();
    clientTimelineFilterPageLog($client, $actor, '2026-03-01 00:00:00', ClientActivityRecorder::ACTION_CLIENT_CREATED);
    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'content' => 'Note fin de journée incluse.',
        'noted_at' => '2026-03-12 23:59:59',
    ]);
    ClientInteraction::factory()->for($client)->create([
        'category' => ClientInteraction::CATEGORY_EMAIL,
        'title' => 'Interaction lendemain exclue.',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-13 00:00:00',
    ]);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->set('historyFrom', '2026-03-12')
        ->assertSee('Note fin de journée incluse.')
        ->assertSee('Interaction lendemain exclue.')
        ->assertDontSee('Création du client')
        ->set('historyFrom', '')
        ->set('historyTo', '2026-03-12')
        ->assertSee('Création du client')
        ->assertSee('Note fin de journée incluse.')
        ->assertDontSee('Interaction lendemain exclue.')
        ->set('historyFrom', '2026-03-12')
        ->set('historyTo', '2026-03-12')
        ->assertSee('Note fin de journée incluse.')
        ->assertDontSee('Création du client')
        ->assertDontSee('Interaction lendemain exclue.')
        ->set('historyCategory', ClientActivityTimelineCategory::NOTE)
        ->assertSee('Note fin de journée incluse.')
        ->assertDontSee('Création du client')
        ->call('resetHistoryFilters')
        ->assertSet('historyCategory', ClientActivityTimelineCategory::ALL)
        ->assertSet('historyFrom', '')
        ->assertSet('historyTo', '')
        ->assertSee('Création du client')
        ->assertSee('Note fin de journée incluse.')
        ->assertSee('Interaction lendemain exclue.');
});

it('affiche un état vide explicite lorsqu’aucun événement ne correspond aux filtres', function (): void {
    $actor = clientTimelineFilterPageActor();
    $client = Client::factory()->create();
    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'content' => 'Note existante.',
        'noted_at' => '2026-03-07 09:00:00',
    ]);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->set('historyCategory', ClientInteraction::CATEGORY_EXCHANGE)
        ->assertSee('Aucun événement')
        ->assertSee('Aucun événement ne correspond aux filtres sélectionnés.')
        ->assertDontSee('Aucun événement enregistré.')
        ->assertDontSee('Note existante.')
        ->assertDontSee('Affichage de');
});

it('signale une période invalide ou inversée sans afficher de résultat obsolète', function (string $from, string $to): void {
    $actor = clientTimelineFilterPageActor();
    $client = Client::factory()->create();
    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'content' => 'Note masquée par période invalide.',
        'noted_at' => '2026-03-12 09:00:00',
    ]);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Note masquée par période invalide.')
        ->set('historyFrom', $from)
        ->set('historyTo', $to)
        ->assertSee('Filtres invalides')
        ->assertDontSee('Note masquée par période invalide.')
        ->assertDontSee('Affichage de');
})->with([
    'période inversée' => ['2026-03-13', '2026-03-12'],
    'format invalide' => ['12/03/2026', '2026-03-12'],
]);

it('réinitialise la page à la première page lors d’un changement de filtre et conserve les filtres en paginant', function (): void {
    $actor = clientTimelineFilterPageActor();
    $client = Client::factory()->create();

    foreach (range(1, 30) as $day) {
        ClientNote::factory()->for($client)->create([
            'user_id' => $actor->getKey(),
            'content' => sprintf('Note filtre page %02d', $day),
            'noted_at' => sprintf('2026-04-%02d 09:00:00', $day),
        ]);
        clientTimelineFilterPageLog($client, $actor, sprintf('2026-04-%02d 09:00:00', $day));
    }

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->call('gotoPage', 2, 'page')
        ->assertSet('paginators.page', 2)
        ->set('historyCategory', ClientActivityTimelineCategory::NOTE)
        ->assertSet('paginators.page', 1)
        ->assertSee('Affichage de 1 à 25 sur 30 résultats')
        ->assertSee('Note filtre page 30')
        ->assertDontSee('Note filtre page 05')
        ->set('historyFrom', '2026-04-03')
        ->assertSet('paginators.page', 1)
        ->assertSee('Affichage de 1 à 25 sur 28 résultats')
        ->assertSee('Note filtre page 30')
        ->assertDontSee('Note filtre page 02');

    $component
        ->call('gotoPage', 2, 'page')
        ->assertSet('paginators.page', 2)
        ->assertSet('historyCategory', ClientActivityTimelineCategory::NOTE)
        ->assertSet('historyFrom', '2026-04-03')
        ->assertSee('Note filtre page 03')
        ->assertDontSee('Note filtre page 02');

    $component
        ->set('historyCategory', ClientActivityTimelineCategory::INTERACTION)
        ->assertSet('paginators.page', 1)
        ->assertSee('Aucun événement ne correspond aux filtres sélectionnés.')
        ->set('historyCategory', ClientActivityTimelineCategory::NOTE)
        ->set('historyTo', '2026-04-20')
        ->assertSet('paginators.page', 1)
        ->assertSee('Note filtre page 20')
        ->assertSee('Note filtre page 03')
        ->assertDontSee('Note filtre page 21')
        ->assertDontSee('Note filtre page 02');

    expect($component->instance()->getViewData()['historyPaginator']->total())->toBe(18);
});

it('ne révèle pas les catégories interdites par les filtres de l’interface', function (): void {
    $actor = clientTimelineFilterPageActor();
    $restrictedActor = clientTimelineFilterPageUser('clients.clients.view');
    $client = Client::factory()->create();
    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'content' => 'Note confidentielle filtre.',
        'noted_at' => '2026-03-07 09:00:00',
    ]);
    ClientInteraction::factory()->for($client)->create([
        'category' => ClientInteraction::CATEGORY_CALL,
        'title' => 'Interaction confidentielle filtre.',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-08 09:00:00',
    ]);

    $component = Livewire::actingAs($restrictedActor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->set('historyCategory', ClientActivityTimelineCategory::NOTE)
        ->assertSee('Aucun événement ne correspond aux filtres sélectionnés.')
        ->assertDontSee('Note confidentielle filtre.')
        ->assertDontSee('Affichage de')
        ->set('historyCategory', ClientActivityTimelineCategory::INTERACTION)
        ->assertSee('Aucun événement ne correspond aux filtres sélectionnés.')
        ->assertDontSee('Interaction confidentielle filtre.')
        ->assertDontSee('Affichage de');

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->set('historyCategory', ClientActivityTimelineCategory::NOTE)
        ->assertSee('Note confidentielle filtre.');
});

it('conserve les filtres dans l’URL de l’historique', function (): void {
    $actor = clientTimelineFilterPageActor();
    $client = Client::factory()->create();
    ClientNote::factory()->for($client)->create([
        'user_id' => $actor->getKey(),
        'content' => 'Note URL filtre.',
        'noted_at' => '2026-03-07 09:00:00',
    ]);
    ClientInteraction::factory()->for($client)->create([
        'category' => ClientInteraction::CATEGORY_CALL,
        'title' => 'Interaction URL exclue.',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-08 09:00:00',
    ]);

    $this->actingAs($actor)
        ->get(ViewClientPage::getUrl(['client' => $client->id]).'?tab=history&history_category=note&history_from=2026-03-07&history_to=2026-03-07')
        ->assertOk()
        ->assertSee('Note URL filtre.')
        ->assertDontSee('Interaction URL exclue.');
});
