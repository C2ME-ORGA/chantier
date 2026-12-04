<?php

use App\Domains\Clients\Actions\AddClientNote;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function noteManagementUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

it('ajoute une note avec l’auteur authentifié et la date courante par défaut', function (): void {
    $client = Client::factory()->create();
    $actor = noteManagementUser();

    $note = app(AddClientNote::class)->handle($actor, $client, [
        'content' => '  Note de suivi commercial.  ',
        'user_id' => 999999,
    ]);

    expect($note->client_id)->toBe($client->id)
        ->and($note->user_id)->toBe($actor->id)
        ->and($note->content)->toBe('Note de suivi commercial.')
        ->and($note->noted_at)->not->toBeNull();
});

it('accepte une date de note explicite', function (): void {
    $client = Client::factory()->create();

    $note = app(AddClientNote::class)->handle(noteManagementUser(), $client, [
        'content' => 'Note datée.',
        'noted_at' => '2026-01-15 09:30:00',
    ]);

    expect($note->noted_at->format('Y-m-d H:i'))->toBe('2026-01-15 09:30');
});

it('refuse une date de note invalide', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(AddClientNote::class)->handle(noteManagementUser(), $client, [
        'content' => 'Note avec date invalide.',
        'noted_at' => 'pas-une-date',
    ]))->toThrow(ValidationException::class, 'La date de la note est invalide.');

    expect(ClientNote::query()->count())->toBe(0);
});

it('refuse une note sans contenu', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(AddClientNote::class)->handle(noteManagementUser(), $client, [
        'content' => '   ',
    ]))->toThrow(ValidationException::class);

    expect(ClientNote::query()->count())->toBe(0);
});

it('refuse l’ajout d’une note sur un client archivé', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(fn () => app(AddClientNote::class)->handle(noteManagementUser(), $client, [
        'content' => 'Note interdite.',
    ]))->toThrow(ValidationException::class);
});

it('refuse l’ajout d’une note sans autorisation', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(AddClientNote::class)->handle(User::factory()->create(), $client, [
        'content' => 'Note non autorisée.',
    ]))->toThrow(AuthorizationException::class);
});
