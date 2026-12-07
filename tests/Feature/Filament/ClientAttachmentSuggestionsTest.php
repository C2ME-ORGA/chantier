<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Filament\Pages\CreateClientPage;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function attachmentSuggestionsAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function attachmentSuggestionsLimitedUser(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(['identity.admin_panel.access', 'clients.clients.create']);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function attachmentSuggestionsClientViewer(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo([
        'identity.admin_panel.access',
        'clients.clients.view',
        'clients.clients.create',
    ]);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function attachmentSuggestionsCompany(string $legalName, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
    ], $overrides));

    return $client;
}

it('affiche les entreprises correspondantes et attend un choix explicite à la création', function (): void {
    $existing = attachmentSuggestionsCompany('Entreprise Existante Formulaire', [
        'siren' => '123456782',
        'trade_name' => 'Nom Commercial Existant',
    ]);
    $existing->establishments()->create(['siret' => '12345678200010']);
    ClientAddress::factory()->create([
        'client_id' => $existing->getKey(),
        'line_1' => '1 rue de la Proposition',
        'postal_code' => '44000',
        'city' => 'Nantes',
        'country' => 'France',
    ]);

    Livewire::actingAs(attachmentSuggestionsAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Existante Formulaire',
            'siren' => '123 456 782',
        ])
        ->call('create')
        ->assertSet('showAttachmentSuggestions', true)
        ->assertSee('Entreprise Existante Formulaire')
        ->assertSee('Nom Commercial Existant')
        ->assertSee('123456782')
        ->assertSee('12345678200010')
        ->assertSee('1 rue de la Proposition')
        ->assertSee('SIREN identique')
        ->assertSee('Motif du rapprochement')
        ->assertSee(ViewClientPage::getUrl(['client' => $existing->getKey()]), false);

    expect(Client::query()->count())->toBe(1)
        ->and(DB::table('client_duplicate_candidates')->count())->toBe(0);

    $fresh = $existing->fresh();

    expect($fresh->merged_into_client_id)->toBeNull()
        ->and($fresh->merged_at)->toBeNull()
        ->and($fresh->archived_at)->toBeNull()
        ->and($fresh->companyDetails->legal_name)->toBe('Entreprise Existante Formulaire');
});

it('expose le score et le niveau aux utilisateurs autorisés aux doublons', function (): void {
    attachmentSuggestionsCompany('Entreprise Score Autorisé', [
        'siren' => '123456782',
    ]);

    $component = Livewire::actingAs(attachmentSuggestionsAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Score Autorisé',
            'siren' => '123456782',
        ])
        ->call('create')
        ->assertSet('showAttachmentSuggestions', true);

    $suggestions = $component->get('attachmentSuggestions');

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0])->toHaveKeys(['score', 'level'])
        ->and($suggestions[0]['score'])->toBeInt()
        ->and($suggestions[0]['level'])->toBeString();

    $component->assertSee('Score :');
});

it('ne transmet ni n’affiche le score et le niveau sans permission doublons', function (): void {
    $existing = attachmentSuggestionsCompany('Entreprise Sans Score', [
        'siren' => '123456782',
        'trade_name' => 'Nom Commercial Sans Score',
    ]);

    $component = Livewire::actingAs(attachmentSuggestionsClientViewer())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Sans Score',
            'siren' => '123456782',
        ])
        ->call('create')
        ->assertSet('showAttachmentSuggestions', true);

    $suggestions = $component->get('attachmentSuggestions');

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0])->not->toHaveKey('score')
        ->and($suggestions[0])->not->toHaveKey('level')
        ->and($suggestions[0]['client_id'])->toBe((int) $existing->getKey())
        ->and($suggestions[0]['legal_name'])->toBe('Entreprise Sans Score')
        ->and($suggestions[0]['trade_name'])->toBe('Nom Commercial Sans Score')
        ->and($suggestions[0]['siren'])->toBe('123456782')
        ->and($suggestions[0]['url'])->not->toBeEmpty();

    $component
        ->assertSee('Utiliser cette fiche')
        ->assertDontSee('Score :');
});

it('retire le score et le niveau si la permission doublons est révoquée après chargement', function (): void {
    $actor = attachmentSuggestionsClientViewer();
    $actor->givePermissionTo('clients.doublons.view');

    attachmentSuggestionsCompany('Entreprise Révocation Score', [
        'siren' => '123456782',
    ]);

    $component = Livewire::actingAs($actor)
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Révocation Score',
            'siren' => '123456782',
        ])
        ->call('create')
        ->assertSet('showAttachmentSuggestions', true);

    expect($component->get('attachmentSuggestions')[0])->toHaveKeys(['score', 'level']);

    $actor->revokePermissionTo('clients.doublons.view');

    $component->call('$refresh');

    $suggestions = $component->get('attachmentSuggestions');

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0])->not->toHaveKey('score')
        ->and($suggestions[0])->not->toHaveKey('level');

    $component->assertDontSee('Score :');
});

it('permet de poursuivre volontairement la création malgré une proposition', function (): void {
    attachmentSuggestionsCompany('Entreprise Doublon Volontaire SARL');

    Livewire::actingAs(attachmentSuggestionsAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Doublon Volontaire SAS',
        ])
        ->call('create')
        ->assertSet('showAttachmentSuggestions', true)
        ->call('createDespiteSuggestions')
        ->assertHasNoFormErrors();

    expect(Client::query()->count())->toBe(2)
        ->and(Client::query()->whereHas('companyDetails', fn ($query) => $query->where('legal_name', 'Entreprise Doublon Volontaire SAS'))->exists())->toBeTrue();
});

it('permet d’utiliser une fiche existante sans créer ni modifier de client', function (): void {
    $existing = attachmentSuggestionsCompany('Entreprise Réutilisation', [
        'siren' => '123456782',
    ]);

    Livewire::actingAs(attachmentSuggestionsAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Réutilisation',
            'siren' => '123456782',
        ])
        ->call('create')
        ->call('useExistingClient', $existing->getKey())
        ->assertRedirect(ViewClientPage::getUrl(['client' => $existing->getKey()]));

    expect(Client::query()->count())->toBe(1)
        ->and(DB::table('client_duplicate_candidates')->count())->toBe(0);

    $fresh = $existing->fresh();

    expect($fresh->merged_into_client_id)->toBeNull()
        ->and($fresh->merged_at)->toBeNull()
        ->and($fresh->companyDetails->legal_name)->toBe('Entreprise Réutilisation');
});

it('ne recherche ni n’expose les fiches existantes sans permission de consultation', function (): void {
    $existing = attachmentSuggestionsCompany('Entreprise Non Autorisée');

    Livewire::actingAs(attachmentSuggestionsLimitedUser())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Non Autorisée',
        ])
        ->assertSet('showAttachmentSuggestions', false)
        ->call('create')
        ->assertSet('showAttachmentSuggestions', false);

    expect(Client::query()->count())->toBe(2);

    Livewire::actingAs(attachmentSuggestionsLimitedUser())
        ->test(CreateClientPage::class)
        ->call('useExistingClient', $existing->getKey())
        ->assertForbidden();
});

it('ne propose pas les clients archivés ou fusionnés lors de la création', function (): void {
    $archived = attachmentSuggestionsCompany('Entreprise Archivée Formulaire');
    $archived->archive();

    $target = attachmentSuggestionsCompany('Entreprise Cible Formulaire');
    $merged = attachmentSuggestionsCompany('Entreprise Archivée Formulaire');
    $merged->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();

    Livewire::actingAs(attachmentSuggestionsAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Archivée Formulaire',
        ])
        ->call('create')
        ->assertSet('showAttachmentSuggestions', false)
        ->assertHasNoFormErrors();

    expect(Client::withArchived()->count())->toBe(4)
        ->and(Client::withArchived()->whereHas('companyDetails', fn ($query) => $query->where('legal_name', 'Entreprise Archivée Formulaire'))->count())->toBe(3);
});
