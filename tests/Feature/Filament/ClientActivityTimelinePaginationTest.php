<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Domains\Clients\Services\ClientCommercialConditionActivityRecorder;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientTimelinePaginationUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientTimelinePaginationNote(
    Client $client,
    User $user,
    string $content,
    string $notedAt,
): ClientNote {
    return ClientNote::factory()->for($client)->create([
        'user_id' => $user->getKey(),
        'content' => $content,
        'noted_at' => $notedAt,
    ]);
}

it('affiche l’historique paginé avec vingt-cinq entrées puis la page suivante', function (): void {
    $actor = clientTimelinePaginationUser('clients.clients.view', 'clients.contacts.view');
    $client = Client::factory()->create();

    foreach (range(1, 30) as $day) {
        clientTimelinePaginationNote(
            $client,
            $actor,
            sprintf('Note chronologique %02d', $day),
            sprintf('2026-03-%02d 09:00:00', $day),
        );
    }

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSet('paginators.page', 1)
        ->assertSee('Affichage de 1 à 25 sur 30 résultats')
        ->assertSee('Suivant')
        ->assertDontSee('Précédent')
        ->assertSee('Note chronologique 30')
        ->assertSee('Note chronologique 06')
        ->assertDontSee('Note chronologique 05');

    $component
        ->call('nextPage', 'page')
        ->assertSet('paginators.page', 2)
        ->assertSee('Affichage de 26 à 30 sur 30 résultats')
        ->assertSee('Précédent')
        ->assertDontSee('Suivant')
        ->assertSee('Note chronologique 05')
        ->assertSee('Note chronologique 01')
        ->assertDontSee('Note chronologique 30')
        ->call('previousPage', 'page')
        ->assertSet('paginators.page', 1)
        ->assertSee('Note chronologique 30')
        ->assertDontSee('Note chronologique 01');
});

it('n’affiche pas la pagination lorsque l’historique tient sur une seule page', function (): void {
    $actor = clientTimelinePaginationUser('clients.clients.view', 'clients.contacts.view');
    $client = Client::factory()->create();

    foreach (range(1, 25) as $day) {
        clientTimelinePaginationNote(
            $client,
            $actor,
            sprintf('Note page unique %02d', $day),
            sprintf('2026-03-%02d 09:00:00', $day),
        );
    }

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Note page unique 25')
        ->assertSee('Note page unique 01')
        ->assertDontSee('Navigation par pagination')
        ->assertDontSee('Suivant');
});

it('distingue un historique vide d’une page hors limites', function (): void {
    $actor = clientTimelinePaginationUser('clients.clients.view', 'clients.contacts.view');
    $emptyClient = Client::factory()->create();

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $emptyClient->id])
        ->set('activeTab', 'history')
        ->assertSee('Aucun événement')
        ->assertSee('Aucun événement enregistré.')
        ->assertDontSee('Page indisponible')
        ->assertDontSee('Navigation par pagination');

    $client = Client::factory()->create();

    foreach (range(1, 30) as $day) {
        clientTimelinePaginationNote(
            $client,
            $actor,
            sprintf('Note hors limites %02d', $day),
            sprintf('2026-03-%02d 09:00:00', $day),
        );
    }

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->call('gotoPage', 99, 'page')
        ->assertSet('paginators.page', 99)
        ->assertSee('Page indisponible')
        ->assertSee('Cette page de l’historique ne contient aucun événement.')
        ->assertSee('Revenir à la dernière page')
        ->assertSeeHtml('gotoPage(2,')
        ->assertDontSee('Aucun événement enregistré.');

    $component
        ->call('gotoPage', 2, 'page')
        ->assertSet('paginators.page', 2)
        ->assertSee('Note hors limites 05')
        ->assertSee('Note hors limites 01')
        ->assertDontSee('Page indisponible');
});

it('répartit un même groupe de date entre deux pages sans doublon ni perte', function (): void {
    $actor = clientTimelinePaginationUser('clients.clients.view', 'clients.contacts.view');
    $client = Client::factory()->create();

    foreach (range(1, 30) as $index) {
        clientTimelinePaginationNote(
            $client,
            $actor,
            sprintf('Note même journée %02d', $index),
            '2026-03-12 09:00:00',
        );
    }

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Jeudi 12 mars 2026');

    $firstPageGroups = $component->instance()->getViewData()['historyGroups'];
    $firstPageIds = collect($firstPageGroups)
        ->flatMap(fn (array $group): array => array_column($group['entries'], 'id'))
        ->all();

    $component
        ->call('nextPage', 'page')
        ->assertSee('Jeudi 12 mars 2026');

    $secondPageGroups = $component->instance()->getViewData()['historyGroups'];
    $secondPageIds = collect($secondPageGroups)
        ->flatMap(fn (array $group): array => array_column($group['entries'], 'id'))
        ->all();
    $allIds = [...$firstPageIds, ...$secondPageIds];

    expect($firstPageGroups)->toHaveCount(1)
        ->and($secondPageGroups)->toHaveCount(1)
        ->and($firstPageIds)->toHaveCount(25)
        ->and($secondPageIds)->toHaveCount(5)
        ->and(array_unique($allIds))->toHaveCount(30)
        ->and($allIds[0])->toBe('note-30')
        ->and($allIds[29])->toBe('note-1');
});

it('ne charge pas la timeline lorsque l’onglet historique n’est pas actif', function (): void {
    $actor = clientTimelinePaginationUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.interactions.view',
    );
    $client = Client::factory()->create();
    clientTimelinePaginationNote($client, $actor, 'Note hors historique', '2026-03-12 09:00:00');
    ClientInteraction::factory()->for($client)->create([
        'title' => 'Interaction hors historique',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
    ]);
    ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => ClientActivityRecorder::ACTION_CLIENT_UPDATED,
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:00:00',
        'context' => [],
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $component = Livewire::actingAs($actor)
            ->test(ViewClientPage::class, ['client' => $client->id]);
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $component
        ->assertSet('activeTab', 'general')
        ->assertDontSee('Note hors historique')
        ->assertDontSee('Interaction hors historique');

    expect(strtolower($sql))
        ->not->toContain('client_activity_logs')
        ->not->toContain('client_interactions')
        ->not->toContain('union');
});

it('réinitialise la pagination lors d’un changement d’onglet', function (): void {
    $actor = clientTimelinePaginationUser('clients.clients.view', 'clients.contacts.view');
    $client = Client::factory()->create();

    foreach (range(1, 30) as $day) {
        clientTimelinePaginationNote(
            $client,
            $actor,
            sprintf('Note de changement d’onglet %02d', $day),
            sprintf('2026-03-%02d 09:00:00', $day),
        );
    }

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->call('gotoPage', 2, 'page')
        ->assertSet('paginators.page', 2)
        ->assertSee('Note de changement d’onglet 01')
        ->set('activeTab', 'general')
        ->assertSet('paginators.page', 1)
        ->set('activeTab', 'history')
        ->assertSet('paginators.page', 1)
        ->assertSee('Note de changement d’onglet 30')
        ->assertDontSee('Note de changement d’onglet 01');
});

it('réinitialise la pagination lors d’un changement de client', function (): void {
    $actor = clientTimelinePaginationUser('clients.clients.view', 'clients.contacts.view');
    $firstClient = Client::factory()->create();
    $secondClient = Client::factory()->create();

    foreach (range(1, 30) as $day) {
        clientTimelinePaginationNote(
            $firstClient,
            $actor,
            sprintf('Note premier client %02d', $day),
            sprintf('2026-03-%02d 09:00:00', $day),
        );
    }

    clientTimelinePaginationNote($secondClient, $actor, 'Note second client', '2026-03-12 09:00:00');

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $firstClient->id])
        ->set('activeTab', 'history')
        ->call('gotoPage', 2, 'page')
        ->assertSet('paginators.page', 2)
        ->assertDontSee('Note premier client 30');

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $secondClient->id])
        ->set('activeTab', 'history')
        ->assertSet('paginators.page', 1)
        ->assertSee('Note second client')
        ->assertDontSee('Note premier client 30');
});

it('applique les permissions avant le comptage et la pagination de la timeline', function (): void {
    $actor = clientTimelinePaginationUser('clients.clients.view');
    $client = Client::factory()->create();

    foreach (range(1, 30) as $day) {
        clientTimelinePaginationNote(
            $client,
            $actor,
            sprintf('Note confidentielle %02d', $day),
            sprintf('2026-03-%02d 09:00:00', $day),
        );
        ClientInteraction::factory()->for($client)->create([
            'title' => sprintf('Interaction confidentielle %02d', $day),
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => sprintf('2026-03-%02d 09:00:00', $day),
        ]);
    }

    foreach (['Premier événement autorisé', 'Second événement autorisé'] as $index => $label) {
        ClientActivityLog::create([
            'subject_type' => $client->getMorphClass(),
            'subject_id' => $client->getKey(),
            'action' => ClientActivityRecorder::ACTION_CLIENT_CREATED,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => sprintf('2026-02-0%d 09:00:00', $index + 1),
            'context' => ['legal_name' => $label],
        ]);
    }

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $component
            ->set('activeTab', 'history')
            ->assertSee('Premier événement autorisé')
            ->assertSee('Second événement autorisé')
            ->assertDontSee('Note confidentielle 30')
            ->assertDontSee('Interaction confidentielle 30');
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect(strtolower($sql))
        ->not->toContain('client_notes')
        ->not->toContain('client_interactions');
});

it('résout uniquement les établissements référencés par les événements de la page', function (): void {
    $actor = clientTimelinePaginationUser('clients.clients.view');
    $archivesActor = clientTimelinePaginationUser('clients.clients.view', 'clients.archives.view');
    $client = Client::factory()->create();
    $activeEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Agence active']);
    $archivedEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Agence archivée']);
    $archivedEstablishment->archive();

    foreach ([$activeEstablishment, $archivedEstablishment] as $establishment) {
        ClientActivityLog::create([
            'subject_type' => $client->getMorphClass(),
            'subject_id' => $client->getKey(),
            'action' => ClientActivityRecorder::ACTION_ADDRESS_CREATED,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => '2026-03-12 09:00:00',
            'context' => [
                'line_1' => '1 rue du test '.$establishment->getKey(),
                'client_establishment_id' => $establishment->getKey(),
            ],
        ]);
    }

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Agence active')
        ->assertSee('Établissement archivé ou indisponible')
        ->assertDontSee('Agence archivée');

    Livewire::actingAs($archivesActor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->assertSee('Agence active')
        ->assertSee('Agence archivée');
});

it('conserve la devise commerciale sans requête non autorisée pendant la navigation', function (): void {
    $withoutCommercialActor = clientTimelinePaginationUser('clients.clients.view', 'clients.contacts.view');
    $commercialActor = clientTimelinePaginationUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.conditions_commerciales.view',
    );
    $client = Client::factory()->create();
    ClientCommercialCondition::factory()->forClient($client)->create(['currency' => 'USD']);

    foreach (range(1, 30) as $day) {
        clientTimelinePaginationNote(
            $client,
            $withoutCommercialActor,
            sprintf('Note devise %02d', $day),
            sprintf('2026-03-%02d 09:00:00', $day),
        );
    }

    ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => ClientCommercialConditionActivityRecorder::ACTION_CREATED,
        'actor_user_id' => $commercialActor->getKey(),
        'occurred_at' => '2026-02-01 09:00:00',
        'context' => ['recovery_fee_amount' => 40],
    ]);

    $withoutCommercialComponent = Livewire::actingAs($withoutCommercialActor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history');

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $withoutCommercialComponent
            ->call('gotoPage', 2, 'page')
            ->assertDontSee('40,00 USD');
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect(strtolower($sql))
        ->not->toContain('client_commercial_conditions');

    Livewire::actingAs($commercialActor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->set('activeTab', 'history')
        ->call('gotoPage', 2, 'page')
        ->assertSee('40,00 USD');
});

it('conserve les autres onglets et la création d’interaction depuis l’historique', function (): void {
    $actor = clientTimelinePaginationUser(
        'clients.clients.view',
        'clients.contacts.view',
        'clients.interactions.view',
        'clients.interactions.create',
    );
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => 'Client pagination']);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->assertSee('Client pagination')
        ->set('activeTab', 'notes')
        ->assertSee('Aucune note')
        ->set('activeTab', 'history')
        ->callAction('createInteraction', data: [
            'category' => ClientInteraction::CATEGORY_EMAIL,
            'title' => 'E-mail après pagination',
            'description' => 'Interaction créée depuis l’historique.',
            'occurred_at' => '2026-05-20 11:15:00',
        ])
        ->assertHasNoActionErrors()
        ->assertSet('paginators.page', 1)
        ->assertSee('E-mail après pagination')
        ->assertSee('Interaction créée depuis l’historique.');
});
