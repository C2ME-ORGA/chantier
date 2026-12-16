<?php

use App\Domains\Clients\Actions\AddClientNote;
use App\Domains\Clients\Data\ClientActivityTimelineEntry;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Services\ClientActivityTimelineReader;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Collection;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientNoteTimelineActor(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

/**
 * @return Collection<int, ClientActivityTimelineEntry>
 */
function clientNoteTimelineEntries(Client $client, User $actor): Collection
{
    return collect(app(ClientActivityTimelineReader::class)
        ->read($actor, $client, perPage: 100)
        ->items());
}

it('ajoute une note dans la chronologie avec son contenu, son auteur et sa date métier', function (): void {
    $actor = clientNoteTimelineActor();
    $client = Client::factory()->create();
    $note = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note de suivi commercial.',
        'noted_at' => '2026-02-01 10:00:00',
    ]);

    $entry = clientNoteTimelineEntries($client, $actor)->sole();

    expect($entry->category)->toBe('Note')
        ->and($entry->log)->toBeNull()
        ->and($entry->note?->is($note))->toBeTrue()
        ->and($entry->note?->content)->toBe('Note de suivi commercial.')
        ->and($entry->note?->user?->is($actor))->toBeTrue()
        ->and($entry->note?->noted_at?->format('Y-m-d H:i'))->toBe('2026-02-01 10:00')
        ->and($entry->subjectLabel)->toBe($client->reference);
});

it('n’affiche que les notes du client demandé', function (): void {
    $actor = clientNoteTimelineActor();
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $ownNote = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note du client demandé.',
    ]);
    app(AddClientNote::class)->handle($actor, $otherClient, [
        'content' => 'Note de l’autre client.',
    ]);

    $entries = clientNoteTimelineEntries($client, $actor);

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->note?->is($ownNote))->toBeTrue()
        ->and($entries->first()->note?->content)->toBe('Note du client demandé.');
});

it('trie les notes et les événements par date métier décroissante', function (): void {
    $actor = clientNoteTimelineActor();
    $client = Client::factory()->create();
    $earlyNote = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note ancienne.',
        'noted_at' => '2026-01-10 09:00:00',
    ]);
    $lateNote = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note récente.',
        'noted_at' => '2026-01-20 09:00:00',
    ]);

    ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => 'client.updated',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-01-15 09:00:00',
        'context' => [],
    ]);

    $entries = clientNoteTimelineEntries($client, $actor);

    expect($entries)->toHaveCount(3)
        ->and($entries[0]->note?->is($lateNote))->toBeTrue()
        ->and($entries[1]->log?->occurred_at?->format('Y-m-d H:i'))->toBe('2026-01-15 09:00')
        ->and($entries[2]->note?->is($earlyNote))->toBeTrue();
});

it('conserve un ordre déterministe lorsque plusieurs entrées ont la même date', function (): void {
    $actor = clientNoteTimelineActor();
    $client = Client::factory()->create();
    $firstNote = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Première note.',
        'noted_at' => '2026-02-01 10:00:00',
    ]);
    $secondNote = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Seconde note.',
        'noted_at' => '2026-02-01 10:00:00',
    ]);
    $log = ClientActivityLog::create([
        'subject_type' => $client->getMorphClass(),
        'subject_id' => $client->getKey(),
        'action' => 'client.updated',
        'actor_user_id' => $actor->getKey(),
        'occurred_at' => '2026-02-01 10:00:00',
        'context' => [],
    ]);

    $entries = clientNoteTimelineEntries($client, $actor);

    expect($entries)->toHaveCount(3)
        ->and($entries[0]->log?->is($log))->toBeTrue()
        ->and($entries[1]->note?->is($secondNote))->toBeTrue()
        ->and($entries[2]->note?->is($firstNote))->toBeTrue();
});

it('ne crée aucun événement d’activité et ne duplique pas la note', function (): void {
    $actor = clientNoteTimelineActor();
    $client = Client::factory()->create();
    app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Note unique.',
    ]);

    $entries = clientNoteTimelineEntries($client, $actor);

    expect(ClientActivityLog::query()->count())->toBe(0)
        ->and($entries)->toHaveCount(1)
        ->and($entries->first()->category)->toBe('Note')
        ->and($entries->first()->note?->content)->toBe('Note unique.');
});

it('conserve une seule entrée lorsqu’une note existante est mise à jour', function (): void {
    $actor = clientNoteTimelineActor();
    $client = Client::factory()->create();
    $note = app(AddClientNote::class)->handle($actor, $client, [
        'content' => 'Contenu initial.',
    ]);

    $note->update(['content' => 'Contenu actualisé.']);

    $entries = clientNoteTimelineEntries($client, $actor);

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->note?->content)->toBe('Contenu actualisé.')
        ->and(ClientActivityLog::query()->count())->toBe(0);
});
