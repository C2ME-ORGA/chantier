<?php

use App\Domains\Clients\Actions\SuggestClientAttachmentCandidates;
use App\Domains\Clients\Models\Client;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function attachmentSuggestionUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_values($permissions));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function attachmentSuggestionCompany(string $legalName, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
    ], $overrides));

    return $client;
}

it('propose une entreprise existante avec un SIREN identique quel que soit son formatage', function (): void {
    $existing = attachmentSuggestionCompany('Entreprise SIREN Existante', [
        'siren' => '123456782',
    ]);

    $suggestions = app(SuggestClientAttachmentCandidates::class)->handle(
        attachmentSuggestionUser('identity.admin_panel.access', 'clients.clients.view'),
        [
            'type' => 'company',
            'legal_name' => 'Saisie en cours',
            'siren' => '123 456 782',
        ],
    );

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0]->clientId)->toBe((int) $existing->getKey())
        ->and($suggestions[0]->sirenMatch)->toBeTrue()
        ->and($suggestions[0]->reasons)->toContain('SIREN identique après normalisation.');
});

it('propose une entreprise par similitude de dénomination sans SIREN identique', function (): void {
    $existing = attachmentSuggestionCompany('Dupont SARL');

    $suggestions = app(SuggestClientAttachmentCandidates::class)->handle(
        attachmentSuggestionUser('identity.admin_panel.access', 'clients.clients.view'),
        [
            'type' => 'company',
            'legal_name' => 'Dupont SAS',
        ],
    );

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0]->clientId)->toBe((int) $existing->getKey())
        ->and($suggestions[0]->sirenMatch)->toBeFalse()
        ->and($suggestions[0]->reasons)->toContain('Les deux sociétés ont la même dénomination sans forme juridique.');
});

it('ne propose aucune entreprise lorsqu’aucune correspondance n’existe', function (): void {
    attachmentSuggestionCompany('Alpha Construction');

    $suggestions = app(SuggestClientAttachmentCandidates::class)->handle(
        attachmentSuggestionUser('identity.admin_panel.access', 'clients.clients.view'),
        [
            'type' => 'company',
            'legal_name' => 'Bêta Menuiserie',
            'siren' => '987654321',
        ],
    );

    expect($suggestions)->toBe([]);
});

it('exclut les clients archivés des propositions', function (): void {
    $archived = attachmentSuggestionCompany('Entreprise Archivée Proposition', [
        'siren' => '123456782',
    ]);
    $archived->archive();

    $suggestions = app(SuggestClientAttachmentCandidates::class)->handle(
        attachmentSuggestionUser('identity.admin_panel.access', 'clients.clients.view'),
        [
            'type' => 'company',
            'legal_name' => 'Entreprise Archivée Proposition',
            'siren' => '123456782',
        ],
    );

    expect($suggestions)->toBe([]);
});

it('exclut les clients fusionnés des propositions', function (): void {
    $target = attachmentSuggestionCompany('Entreprise Cible Fusion');
    $merged = attachmentSuggestionCompany('Entreprise Fusionnée Proposition', [
        'siren' => '123456782',
    ]);
    $merged->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();

    $suggestions = app(SuggestClientAttachmentCandidates::class)->handle(
        attachmentSuggestionUser('identity.admin_panel.access', 'clients.clients.view'),
        [
            'type' => 'company',
            'legal_name' => 'Entreprise Fusionnée Proposition',
            'siren' => '123456782',
        ],
    );

    expect($suggestions)->toBe([]);
});

it('refuse la recherche à un utilisateur sans permission de consultation des clients', function (): void {
    attachmentSuggestionCompany('Entreprise Permissions Source', [
        'siren' => '123456782',
    ]);

    $user = attachmentSuggestionUser('identity.admin_panel.access', 'clients.clients.create');

    expect(fn () => app(SuggestClientAttachmentCandidates::class)->handle($user, [
        'type' => 'company',
        'legal_name' => 'Entreprise Permissions Source',
        'siren' => '123456782',
    ]))->toThrow(AuthorizationException::class);
});

it('ne crée aucune fiche, aucun candidat et ne fusionne rien lors d’une proposition', function (): void {
    $existing = attachmentSuggestionCompany('Entreprise Sans Effet', [
        'siren' => '123456782',
    ]);
    $clientCount = Client::query()->count();

    $suggestions = app(SuggestClientAttachmentCandidates::class)->handle(
        attachmentSuggestionUser('identity.admin_panel.access', 'clients.clients.view'),
        [
            'type' => 'company',
            'legal_name' => 'Entreprise Sans Effet',
            'siren' => '123 456 782',
        ],
    );

    $fresh = $existing->fresh();

    expect($suggestions)->not->toBe([])
        ->and(Client::query()->count())->toBe($clientCount)
        ->and(DB::table('client_duplicate_candidates')->count())->toBe(0)
        ->and($fresh)->not->toBeNull()
        ->and($fresh->merged_into_client_id)->toBeNull()
        ->and($fresh->merged_at)->toBeNull()
        ->and($fresh->archived_at)->toBeNull()
        ->and($fresh->companyDetails->legal_name)->toBe('Entreprise Sans Effet');
});
