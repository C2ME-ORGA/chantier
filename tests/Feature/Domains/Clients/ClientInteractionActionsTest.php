<?php

use App\Domains\Clients\Actions\CreateClientInteraction;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientInteractionActor(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function clientInteractionPayload(array $overrides = []): array
{
    return array_merge([
        'category' => ClientInteraction::CATEGORY_CALL,
        'title' => 'Appel de suivi',
        'description' => 'Point sur le projet en cours.',
        'occurred_at' => '2026-03-12 09:30:00',
    ], $overrides);
}

it('crée une interaction pour chaque catégorie autorisée', function (string $category): void {
    $client = Client::factory()->create();

    $interaction = app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['category' => $category]),
    );

    expect($interaction->category)->toBe($category)
        ->and($interaction->client_id)->toBe($client->id);
})->with([
    'appel' => [ClientInteraction::CATEGORY_CALL],
    'e-mail' => [ClientInteraction::CATEGORY_EMAIL],
    'rendez-vous' => [ClientInteraction::CATEGORY_MEETING],
    'échange' => [ClientInteraction::CATEGORY_EXCHANGE],
]);

it('affecte l’auteur authentifié et ignore l’auteur fourni dans les données', function (): void {
    $actor = clientInteractionActor();
    $forgedActor = User::factory()->create();
    $client = Client::factory()->create();

    $interaction = app(CreateClientInteraction::class)->handle($actor, $client, clientInteractionPayload([
        'actor_user_id' => $forgedActor->id,
    ]));

    expect($interaction->actor_user_id)->toBe($actor->id)
        ->and($interaction->actor_user_id)->not->toBe($forgedActor->id);
});

it('enregistre la date de réalisation et une description facultative', function (): void {
    $client = Client::factory()->create();

    $withDescription = app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload([
            'description' => '  Échange détaillé avec le client.  ',
            'occurred_at' => '2026-04-12 16:45:00',
        ]),
    );

    $withoutDescription = app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload([
            'category' => ClientInteraction::CATEGORY_EMAIL,
            'title' => 'E-mail sans description',
            'description' => '   ',
        ]),
    );

    expect($withDescription->occurred_at->format('Y-m-d H:i'))->toBe('2026-04-12 16:45')
        ->and($withDescription->description)->toBe('Échange détaillé avec le client.')
        ->and($withoutDescription->description)->toBeNull();
});

it('refuse une interaction sans titre', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['title' => '   ']),
    ))->toThrow(ValidationException::class, 'Le titre de l’interaction est obligatoire.');

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('refuse une catégorie inconnue', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['category' => 'visit']),
    ))->toThrow(ValidationException::class, 'Le type d’interaction sélectionné est invalide.');

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('refuse une date de réalisation invalide', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['occurred_at' => 'pas-une-date']),
    ))->toThrow(ValidationException::class, 'La date de l’interaction est invalide.');

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('refuse une date de réalisation absente', function (): void {
    $client = Client::factory()->create();
    $payload = clientInteractionPayload();
    unset($payload['occurred_at']);

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        $payload,
    ))->toThrow(ValidationException::class, 'La date de l’interaction est obligatoire.');

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('refuse une interaction sur un client archivé', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(),
    ))->toThrow(ValidationException::class);

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('refuse une interaction sans la permission dédiée', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        User::factory()->create(),
        $client,
        clientInteractionPayload(),
    ))->toThrow(AuthorizationException::class);

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('refuse un contact appartenant à un autre client', function (): void {
    $client = Client::factory()->create();
    $otherClient = Client::factory()->create();
    $otherContact = ClientContact::factory()->for($otherClient)->create();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['contact_id' => $otherContact->id]),
    ))->toThrow(ValidationException::class, 'Le contact est introuvable, archivé ou n’appartient pas à ce client.');

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('refuse un contact archivé', function (): void {
    $client = Client::factory()->create();
    $contact = ClientContact::factory()->for($client)->create();
    $contact->archive();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['contact_id' => $contact->id]),
    ))->toThrow(ValidationException::class, 'Le contact sélectionné est archivé.');

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('accepte un contact rattaché à un établissement actif du client', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();

    $interaction = app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['contact_id' => $contact->id]),
    );

    expect($interaction->contact_id)->toBe($contact->id);
});

it('refuse un contact rattaché à un établissement archivé', function (): void {
    $client = Client::factory()->create(['type' => 'company']);
    $establishment = ClientEstablishment::factory()->for($client)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $establishment->archive();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['contact_id' => $contact->id]),
    ))->toThrow(ValidationException::class, 'L’établissement du contact sélectionné est archivé.');

    expect(ClientInteraction::query()->count())->toBe(0);
});

it('protège le modèle contre toute création sous un client archivé', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expect(fn () => ClientInteraction::factory()->for($client)->create())
        ->toThrow(ValidationException::class, 'Le client parent est archivé : aucune modification n’est autorisée.');
});

it('refuse un identifiant de contact mal formé', function (): void {
    $client = Client::factory()->create();

    expect(fn () => app(CreateClientInteraction::class)->handle(
        clientInteractionActor(),
        $client,
        clientInteractionPayload(['contact_id' => 'invalide']),
    ))->toThrow(ValidationException::class, 'L’identifiant du contact est invalide.');

    expect(ClientInteraction::query()->count())->toBe(0);
});
