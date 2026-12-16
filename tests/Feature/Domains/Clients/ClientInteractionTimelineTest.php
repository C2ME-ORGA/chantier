<?php

use App\Domains\Clients\Actions\AddClientNote;
use App\Domains\Clients\Actions\CreateClientInteraction;
use App\Domains\Clients\Data\ClientActivityTimelineEntry;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Services\ClientActivityTimelineReader;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientInteractionTimelineActor(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

/**
 * @return Collection<int, ClientActivityTimelineEntry>
 */
function clientInteractionTimelineEntries(Client $client, User $actor): Collection
{
    return collect(app(ClientActivityTimelineReader::class)
        ->read($actor, $client, perPage: 100)
        ->items());
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function clientInteractionTimelinePayload(array $overrides = []): array
{
    return array_merge([
        'category' => ClientInteraction::CATEGORY_CALL,
        'title' => 'Appel de suivi',
        'description' => 'Compte rendu de l’appel.',
        'occurred_at' => '2026-03-12 09:30:00',
    ], $overrides);
}

it('ajoute une interaction avec son contenu, sa catégorie, son auteur et sa date métier', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();

    $interaction = app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload([
        'category' => ClientInteraction::CATEGORY_MEETING,
        'contact_id' => $contact->id,
    ]));

    $entry = clientInteractionTimelineEntries($client, $actor)->sole();

    expect($entry->category)->toBe('Interaction')
        ->and($entry->log)->toBeNull()
        ->and($entry->note)->toBeNull()
        ->and($entry->interaction?->is($interaction))->toBeTrue()
        ->and($entry->interaction?->category)->toBe(ClientInteraction::CATEGORY_MEETING)
        ->and($entry->interaction?->title)->toBe('Appel de suivi')
        ->and($entry->interaction?->description)->toBe('Compte rendu de l’appel.')
        ->and($entry->interaction?->occurred_at?->format('Y-m-d H:i'))->toBe('2026-03-12 09:30')
        ->and($entry->interaction?->actor?->is($actor))->toBeTrue()
        ->and($entry->interaction?->relationLoaded('actor'))->toBeTrue()
        ->and($entry->interaction?->contact?->is($contact))->toBeTrue();
});

it('n’affiche que les interactions du client demandé', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();

    $ownInteraction = app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload());
    app(CreateClientInteraction::class)->handle($actor, $otherClient, clientInteractionTimelinePayload([
        'title' => 'Interaction de l’autre client',
    ]));

    $entries = clientInteractionTimelineEntries($client, $actor);

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->interaction?->is($ownInteraction))->toBeTrue();
});

it('trie les interactions, notes et événements par date décroissante', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();

    $earlyInteraction = app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload([
        'occurred_at' => '2026-01-10 09:00:00',
    ]));
    $lateInteraction = app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload([
        'title' => 'Interaction récente',
        'occurred_at' => '2026-01-20 09:00:00',
    ]));
    $note = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note intermédiaire.',
        'noted_at' => '2026-01-15 09:00:00',
    ]);
    $log = ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => 'client.updated',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-01-17 09:00:00',
        'context' => [],
    ]);

    $entries = clientInteractionTimelineEntries($client, $actor);

    expect($entries)->toHaveCount(4)
        ->and($entries[0]->interaction?->is($lateInteraction))->toBeTrue()
        ->and($entries[1]->log?->is($log))->toBeTrue()
        ->and($entries[2]->note?->is($note))->toBeTrue()
        ->and($entries[3]->interaction?->is($earlyInteraction))->toBeTrue();
});

it('conserve un ordre déterministe lorsque plusieurs entrées ont la même date', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();

    $firstInteraction = app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload([
        'title' => 'Première interaction',
    ]));
    $secondInteraction = app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload([
        'title' => 'Seconde interaction',
    ]));
    $note = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note à la même date.',
        'noted_at' => '2026-03-12 09:30:00',
    ]);
    $log = ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => 'client.updated',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-03-12 09:30:00',
        'context' => [],
    ]);

    $entries = clientInteractionTimelineEntries($client, $actor);

    expect($entries)->toHaveCount(4)
        ->and($entries[0]->log?->is($log))->toBeTrue()
        ->and($entries[1]->note?->is($note))->toBeTrue()
        ->and($entries[2]->interaction?->is($secondInteraction))->toBeTrue()
        ->and($entries[3]->interaction?->is($firstInteraction))->toBeTrue();
});

it('ne crée aucun événement technique et ne duplique pas l’interaction', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();
    app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload());

    $entries = clientInteractionTimelineEntries($client, $actor);

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($entries)->toHaveCount(1)
        ->and($entries->first()->category)->toBe('Interaction');
});

it('ne retourne pas les interactions sans permission dédiée', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();
    app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload());
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('clients.clients.view');

    $entries = clientInteractionTimelineEntries($client, $viewer);

    expect($entries)->toBeEmpty();
});

it('conserve les interactions après l’archivage du client', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();
    $interaction = app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload());
    $client->archive();

    $entries = clientInteractionTimelineEntries($client, $actor);

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->interaction?->is($interaction))->toBeTrue()
        ->and($entries->first()->interaction?->title)->toBe('Appel de suivi');
});

it('ne charge pas le contact associé sans autorisation de contacts', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();

    app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload([
        'contact_id' => $contact->id,
    ]));
    $viewer = User::factory()->create();
    $viewer->givePermissionTo([
        'clients.clients.view',
        'clients.interactions.view',
    ]);

    $entry = clientInteractionTimelineEntries($client, $viewer)->sole();

    expect($entry->interaction?->relationLoaded('contact'))->toBeFalse();
});

it('ne génère pas de requêtes supplémentaires lorsque le nombre d’interactions augmente', function (): void {
    $actor = clientInteractionTimelineActor();
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionTimelinePayload([
        'contact_id' => $contact->id,
    ]));

    DB::enableQueryLog();
    clientInteractionTimelineEntries($client, $actor);
    $initialQueries = count(DB::getQueryLog());
    DB::flushQueryLog();

    ClientInteraction::factory()->for($client)->count(3)->create([
        'actor_user_id' => $actor->getKey(),
        'contact_id' => $contact->id,
    ]);
    DB::flushQueryLog();

    clientInteractionTimelineEntries($client, $actor);
    $queriesWithMoreInteractions = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    expect($queriesWithMoreInteractions)->toBe($initialQueries);
});
