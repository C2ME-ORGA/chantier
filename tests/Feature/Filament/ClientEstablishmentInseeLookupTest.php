<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Http::preventStrayRequests();

    config([
        'services.insee.sirene_base_url' => 'https://api.insee.fr/api-sirene/3.11',
        'services.insee.sirene_api_key' => 'test-api-key',
        'services.insee.connect_timeout' => 1,
        'services.insee.timeout' => 2,
    ]);
});

function establishmentInseeAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function establishmentInseeUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function establishmentInseeCompany(string $legalName = 'SARL C2ME', ?string $siren = '732829320'): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => $legalName,
        'siren' => $siren,
    ]);

    return $client;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function establishmentInseeLegalUnitPayload(array $overrides = []): array
{
    return array_merge([
        'siren' => '732829320',
        'denominationUniteLegale' => 'SARL C2ME',
        'denominationUsuelle1UniteLegale' => 'C2ME',
        'categorieJuridiqueUniteLegale' => '5499',
        'activitePrincipaleUniteLegale' => '43.91B',
        'etatAdministratifUniteLegale' => 'A',
        'dateCreationUniteLegale' => '2023-03-01',
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function establishmentInseeSireneResponse(array $overrides = []): array
{
    return [
        'header' => ['statut' => 200],
        'etablissement' => array_merge([
            'siret' => '73282932000074',
            'siren' => '732829320',
            'etablissementSiege' => true,
            'etatAdministratifEtablissement' => 'A',
            'activitePrincipaleEtablissement' => '43.91C',
            'denominationUsuelleEtablissement' => 'C2ME Montaigu',
            'uniteLegale' => establishmentInseeLegalUnitPayload(),
            'adresseEtablissement' => [
                'numeroVoieEtablissement' => '12',
                'typeVoieEtablissement' => 'RUE',
                'libelleVoieEtablissement' => 'DE LA GARE',
                'codePostalEtablissement' => '85600',
                'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
            ],
        ], $overrides),
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function establishmentInseeFakeHttp(array $overrides = []): void
{
    Http::fake(function ($request) use ($overrides) {
        $url = urldecode($request->url());

        if (str_contains($url, '/siret/73282932000074')) {
            return Http::response(establishmentInseeSireneResponse($overrides));
        }

        return Http::response(['header' => ['statut' => 404]], 404);
    });
}

it('recherche un SIRET depuis la modale de création, affiche la proposition et l’adresse séparée sans modifier le formulaire ni la base', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm([
            'name' => 'Nom saisi manuellement',
            'siret' => '732 829 320 00074',
            'is_head_office' => false,
        ])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'found')
        ->assertSet('inseeEstablishmentLookupSiret', '73282932000074')
        ->assertSet('inseeEstablishmentLookupMessage', null)
        ->assertMountedActionModalSee('Établissement proposé par l’INSEE')
        ->assertMountedActionModalSee('C2ME Montaigu')
        ->assertMountedActionModalSee('73282932000074')
        ->assertMountedActionModalSee('Adresse proposée par l’INSEE — non appliquée')
        ->assertMountedActionModalSee('12 RUE DE LA GARE')
        ->assertMountedActionModalSee('85600')
        ->assertMountedActionModalSee('MONTAIGU-VENDEE')
        ->assertSchemaStateSet([
            'name' => 'Nom saisi manuellement',
            'siret' => '732 829 320 00074',
            'is_head_office' => false,
        ]);

    expect($component->get('inseeEstablishmentSuggestion')['name'])->toBe('C2ME Montaigu')
        ->and($component->get('inseeEstablishmentSuggestion')['address']['city'])->toBe('MONTAIGU-VENDEE')
        ->and($component->get('inseeEstablishmentFieldDecisions'))->toBe([
            'name' => 'keep',
            'is_head_office' => 'keep',
        ])
        ->and(ClientEstablishment::query()->count())->toBe(0)
        ->and(ClientAddress::query()->count())->toBe(0);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.insee.fr/api-sirene/3.11/siret/73282932000074'
        && $request->hasHeader('X-INSEE-Api-Key-Integration', 'test-api-key'));
});

it('recherche un SIRET depuis la modale de modification sans écraser les valeurs existantes', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);

    Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->assertSchemaStateSet([
            'name' => 'Ancien nom',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'found')
        ->assertSet('inseeEstablishmentFieldDecisions', [
            'name' => 'keep',
            'is_head_office' => 'keep',
        ])
        ->assertMountedActionModalSee('Ancien nom')
        ->assertMountedActionModalSee('C2ME Montaigu')
        ->assertMountedActionModalSee('Adresse proposée par l’INSEE — non appliquée')
        ->assertSchemaStateSet([
            'name' => 'Ancien nom',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    expect($establishment->fresh()->name)->toBe('Ancien nom')
        ->and($establishment->fresh()->is_head_office)->toBeFalse()
        ->and(ClientAddress::query()->count())->toBe(0);
});

it('transmet le SIREN du client et refuse localement un SIRET cohérent avec un autre SIREN', function (): void {
    Http::fake();

    $client = establishmentInseeCompany();
    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm([
            'name' => 'Nom conservé',
            'siret' => '12345678200002',
            'is_head_office' => false,
        ])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'invalid')
        ->assertSet('inseeEstablishmentLookupSiret', null)
        ->assertSet('inseeEstablishmentSuggestion', null)
        ->assertMountedActionModalSee('incohérent avec le SIREN du client')
        ->assertSchemaStateSet([
            'name' => 'Nom conservé',
            'siret' => '12345678200002',
            'is_head_office' => false,
        ]);

    expect($component->get('inseeEstablishmentFieldDecisions'))->toBe([]);

    Http::assertNothingSent();
});

it('refuse la recherche lorsque le SIREN du client est manquant sans appeler l’API', function (): void {
    Http::fake();

    $client = establishmentInseeCompany('Client sans SIREN', null);
    Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm(['siret' => '73282932000074'])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'invalid')
        ->assertMountedActionModalSee('SIREN du client est manquant ou invalide')
        ->assertSet('inseeEstablishmentSuggestion', null);

    Http::assertNothingSent();
});

it('n’appelle pas l’API pour un SIRET vide et conserve la saisie', function (): void {
    Http::fake();

    $client = establishmentInseeCompany();
    Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm([
            'name' => 'Nom conservé',
            'siret' => '',
            'is_head_office' => true,
        ])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'invalid')
        ->assertMountedActionModalSee('Saisissez un SIRET')
        ->assertSchemaStateSet([
            'name' => 'Nom conservé',
            'siret' => '',
            'is_head_office' => true,
        ]);

    Http::assertNothingSent();
});

it('gère un SIRET introuvable, une API indisponible et une réponse partielle sans effacer les valeurs manuelles', function (): void {
    $client = establishmentInseeCompany();
    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm([
            'name' => 'Nom manuel',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    $responses = [
        [['header' => ['statut' => 404]], 404],
        [['message' => 'Erreur'], 500],
        [establishmentInseeSireneResponse([
            'etablissementSiege' => null,
            'denominationUsuelleEtablissement' => '   ',
            'uniteLegale' => [
                'siren' => '732829320',
            ],
        ]), 200],
    ];
    $responseIndex = 0;

    Http::fake(function () use (&$responseIndex, $responses) {
        $response = $responses[$responseIndex] ?? $responses[array_key_last($responses)];
        $responseIndex++;

        return Http::response($response[0], $response[1]);
    });

    $component
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'not_found')
        ->assertMountedActionModalSee('Aucun établissement trouvé')
        ->assertSchemaStateSet([
            'name' => 'Nom manuel',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    $component
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'unavailable')
        ->assertMountedActionModalSee('temporairement indisponible')
        ->assertSchemaStateSet([
            'name' => 'Nom manuel',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    config(['services.insee.sirene_api_key' => null]);

    $component
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'unavailable')
        ->assertSchemaStateSet([
            'name' => 'Nom manuel',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    expect($responseIndex)->toBe(2);

    config(['services.insee.sirene_api_key' => 'test-api-key']);

    $component
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'found')
        ->assertSet('inseeEstablishmentFieldDecisions', [
            'name' => 'keep',
            'is_head_office' => 'keep',
        ])
        ->assertMountedActionModalSee('Proposition absente — conservé')
        ->assertSchemaStateSet([
            'name' => 'Nom manuel',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    expect($responseIndex)->toBe(3)
        ->and($component->get('inseeEstablishmentSuggestion')['name'])->toBeNull()
        ->and($component->get('inseeEstablishmentSuggestion')['is_head_office'])->toBeNull();
});

it('complète un nom vide avec complete_if_empty sans présélectionner replace', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm([
            'name' => '',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentFieldDecisions', [
            'name' => 'complete_if_empty',
            'is_head_office' => 'keep',
        ])
        ->call('applyInseeEstablishmentSuggestion')
        ->assertSet('inseeEstablishmentPendingReplacements', [])
        ->assertDontSee('Confirmation des remplacements')
        ->assertSchemaStateSet([
            'name' => 'C2ME Montaigu',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    expect($component->get('inseeEstablishmentApplicationResult'))->toBe([
        'applied_fields' => ['name'],
        'kept_fields' => ['is_head_office'],
        'ignored_fields' => [],
    ]);

    expect($component->get('mountedActions.0.data'))->not->toHaveKeys([
        'line_1',
        'postal_code',
        'city',
        'country',
        'address',
    ]);

    $component
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($client->fresh()->establishments)->toHaveCount(1)
        ->and($client->fresh()->establishments->first()->name)->toBe('C2ME Montaigu')
        ->and(ClientAddress::query()->count())->toBe(0);
});

it('conserve une valeur existante avec keep et avec complete_if_empty sans confirmation', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Nom existant',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);

    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->call('searchInseeEstablishment')
        ->call('applyInseeEstablishmentSuggestion')
        ->assertSet('inseeEstablishmentPendingReplacements', [])
        ->assertDontSee('Confirmation des remplacements')
        ->assertSchemaStateSet([
            'name' => 'Nom existant',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    expect($component->get('inseeEstablishmentApplicationResult'))->toBe([
        'applied_fields' => [],
        'kept_fields' => ['name', 'is_head_office'],
        'ignored_fields' => [],
    ]);

    $component
        ->call('setInseeEstablishmentFieldDecision', 'name', 'complete_if_empty')
        ->call('applyInseeEstablishmentSuggestion')
        ->assertSet('inseeEstablishmentPendingReplacements', [])
        ->assertSchemaStateSet([
            'name' => 'Nom existant',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    expect($component->get('inseeEstablishmentApplicationResult'))->toBe([
        'applied_fields' => [],
        'kept_fields' => ['name', 'is_head_office'],
        'ignored_fields' => [],
    ]);
});

it('exige une confirmation explicite pour remplacer le nom et le siège social puis applique seulement les champs autorisés', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);

    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->call('searchInseeEstablishment')
        ->call('setInseeEstablishmentFieldDecision', 'name', 'replace')
        ->call('setInseeEstablishmentFieldDecision', 'is_head_office', 'replace')
        ->call('applyInseeEstablishmentSuggestion')
        ->assertSet('inseeEstablishmentApplicationResult', null)
        ->assertMountedActionModalSee('Confirmation des remplacements')
        ->assertMountedActionModalSee('Ancien nom')
        ->assertMountedActionModalSee('C2ME Montaigu')
        ->assertMountedActionModalSee('Non')
        ->assertMountedActionModalSee('Oui')
        ->assertSchemaStateSet([
            'name' => 'Ancien nom',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    expect(array_keys($component->get('inseeEstablishmentPendingReplacements')))->toBe(['name', 'is_head_office']);

    $component
        ->call('confirmInseeEstablishmentSuggestionApplication')
        ->assertSet('inseeEstablishmentPendingReplacements', [])
        ->assertSet('inseeEstablishmentPendingConfirmationFingerprint', null)
        ->assertSchemaStateSet([
            'name' => 'C2ME Montaigu',
            'siret' => '73282932000074',
            'is_head_office' => true,
        ]);

    expect($component->get('mountedActions.0.data'))->not->toHaveKeys([
        'line_1',
        'postal_code',
        'city',
        'country',
        'address',
        'legal_name',
        'ape_code',
        'source',
    ]);

    expect($component->get('inseeEstablishmentApplicationResult'))->toBe([
        'applied_fields' => ['name', 'is_head_office'],
        'kept_fields' => [],
        'ignored_fields' => [],
    ]);

    expect($establishment->fresh()->name)->toBe('Ancien nom')
        ->and($establishment->fresh()->is_head_office)->toBeFalse()
        ->and(ClientAddress::query()->count())->toBe(0);

    $component
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertSet('inseeEstablishmentLookupStatus', 'idle')
        ->assertSet('inseeEstablishmentSuggestion', null);

    expect($establishment->fresh()->name)->toBe('C2ME Montaigu')
        ->and($establishment->fresh()->is_head_office)->toBeTrue()
        ->and($establishment->fresh()->siret)->toBe('73282932000074')
        ->and(ClientAddress::query()->count())->toBe(0);
});

it('invalide une confirmation en attente après changement de décision', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => '73282932000074',
    ]);

    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->call('searchInseeEstablishment')
        ->call('setInseeEstablishmentFieldDecision', 'name', 'replace')
        ->call('applyInseeEstablishmentSuggestion')
        ->assertMountedActionModalSee('Confirmation des remplacements');

    $component
        ->call('setInseeEstablishmentFieldDecision', 'name', 'keep')
        ->assertSet('inseeEstablishmentPendingReplacements', [])
        ->assertSet('inseeEstablishmentPendingConfirmationFingerprint', null)
        ->call('confirmInseeEstablishmentSuggestionApplication')
        ->assertForbidden();

    expect($establishment->fresh()->name)->toBe('Ancien nom');
});

it('invalide une confirmation en attente après modification manuelle du nom ou du siège social', function (string $field, mixed $value): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);

    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->call('searchInseeEstablishment')
        ->call('setInseeEstablishmentFieldDecision', 'name', 'replace')
        ->call('setInseeEstablishmentFieldDecision', 'is_head_office', 'replace')
        ->call('applyInseeEstablishmentSuggestion')
        ->assertMountedActionModalSee('Confirmation des remplacements');

    $component
        ->fillForm([$field => $value])
        ->assertSet('inseeEstablishmentPendingReplacements', [])
        ->assertSet('inseeEstablishmentPendingConfirmationFingerprint', null)
        ->call('confirmInseeEstablishmentSuggestionApplication')
        ->assertForbidden();

    expect($establishment->fresh()->name)->toBe('Ancien nom');
})->with([
    'nom' => ['name', 'Nom modifié manuellement'],
    'siège social' => ['is_head_office', true],
]);

it('invalide la confirmation en attente lorsqu’une nouvelle recherche est lancée', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => '73282932000074',
    ]);

    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->call('searchInseeEstablishment')
        ->call('setInseeEstablishmentFieldDecision', 'name', 'replace')
        ->call('applyInseeEstablishmentSuggestion')
        ->assertMountedActionModalSee('Confirmation des remplacements');

    $component
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'found')
        ->assertSet('inseeEstablishmentPendingReplacements', [])
        ->assertSet('inseeEstablishmentPendingConfirmationFingerprint', null)
        ->assertSet('inseeEstablishmentApplicationResult', null)
        ->assertSchemaStateSet([
            'name' => 'Ancien nom',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ]);

    $component
        ->call('confirmInseeEstablishmentSuggestionApplication')
        ->assertForbidden();
});

it('invalide le résultat de recherche quand le SIRET change et refuse l’ancienne recherche', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm([
            'name' => 'Nom conservé',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'found');

    $component
        ->set('mountedActions.0.data.siret', '73282932000082')
        ->assertSet('inseeEstablishmentLookupStatus', 'idle')
        ->assertSet('inseeEstablishmentLookupMessage', null)
        ->assertSet('inseeEstablishmentLookupSiret', null)
        ->assertSet('inseeEstablishmentSuggestion', null)
        ->assertSet('inseeEstablishmentFieldDecisions', [])
        ->assertSet('inseeEstablishmentPendingReplacements', [])
        ->assertSet('inseeEstablishmentApplicationResult', null)
        ->assertSchemaStateSet([
            'name' => 'Nom conservé',
            'siret' => '73282932000082',
            'is_head_office' => false,
        ])
        ->call('applyInseeEstablishmentSuggestion')
        ->assertForbidden();

    expect($component->get('inseeEstablishmentLookupSiret'))->toBeNull();
});

it('réinitialise l’état INSEE lors d’une nouvelle ouverture de modale et lors de la fermeture', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm(['siret' => '73282932000074'])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'found');

    $component
        ->call('unmountAction')
        ->assertSet('inseeEstablishmentLookupStatus', 'idle')
        ->assertSet('inseeEstablishmentSuggestion', null)
        ->assertSet('inseeEstablishmentLookupSiret', null)
        ->assertSet('inseeEstablishmentFieldDecisions', [])
        ->assertSet('inseeEstablishmentApplicationResult', null);

    $component
        ->mountAction('createEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'idle')
        ->assertSet('inseeEstablishmentSuggestion', null)
        ->assertMountedActionModalDontSee('C2ME Montaigu');
});

it('refuse les champs et décisions inconnus ainsi que les champs hors liste blanche', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $openAndSearch = fn () => Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm(['siret' => '73282932000074'])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'found');

    $openAndSearch()
        ->call('setInseeEstablishmentFieldDecision', 'legal_name', 'replace')
        ->assertForbidden();

    $openAndSearch()
        ->call('setInseeEstablishmentFieldDecision', 'name', 'supprimer')
        ->assertForbidden();

    $openAndSearch()
        ->call('setInseeEstablishmentFieldDecision', 'siret', 'replace')
        ->assertForbidden();
});

it('refuse une suggestion ou un SIRET recherché injectés directement dans l’état Livewire verrouillé', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm(['siret' => '73282932000074'])
        ->call('searchInseeEstablishment')
        ->assertSet('inseeEstablishmentLookupStatus', 'found');

    expect(fn () => $component->set('inseeEstablishmentSuggestion', [
        'name' => 'Suggestion pirate',
        'siret' => '73282932000074',
        'siren' => '732829320',
        'is_head_office' => true,
    ]))->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => $component->set('inseeEstablishmentLookupSiret', '73282932000074'))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('refuse la recherche sans permission, sur client archivé ou fusionné, et sur établissement archivé ou d’un autre client', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Établissement actif',
        'siret' => '73282932000074',
    ]);
    $otherClient = establishmentInseeCompany('Autre client', null);
    $otherEstablishment = ClientEstablishment::factory()->for($otherClient)->create([
        'name' => 'Établissement autre client',
    ]);

    $admin = establishmentInseeUser('clients.clients.view', 'clients.clients.update');
    $component = Livewire::actingAs($admin)
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id]);

    $admin->revokePermissionTo('clients.clients.update');

    $component
        ->call('searchInseeEstablishment')
        ->assertForbidden();

    Http::assertNothingSent();

    $componentArchived = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm(['siret' => '73282932000074']);

    $client->archive();

    $componentArchived
        ->call('searchInseeEstablishment')
        ->assertForbidden();

    $mergedClient = establishmentInseeCompany('Client fusionné', null);
    $targetClient = establishmentInseeCompany('Client cible', null);
    $mergedClient->forceFill([
        'merged_into_client_id' => $targetClient->id,
        'merged_at' => now(),
    ])->saveQuietly();

    Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $mergedClient->id])
        ->mountAction('createEstablishment')
        ->fillForm(['siret' => '73282932000074'])
        ->call('searchInseeEstablishment')
        ->assertForbidden();

    $archivedEstablishmentClient = establishmentInseeCompany('Client établissement archivé', null);
    $archivedEstablishment = ClientEstablishment::factory()->for($archivedEstablishmentClient)->create([
        'name' => 'Établissement archivé',
    ]);
    $archivedComponent = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $archivedEstablishmentClient->id])
        ->mountAction('editEstablishment', ['establishment' => $archivedEstablishment->id]);

    $archivedEstablishment->archive();

    $archivedComponent
        ->call('searchInseeEstablishment')
        ->assertForbidden();

    $activeClient = establishmentInseeCompany('Client actif', null);
    $activeEstablishment = ClientEstablishment::factory()->for($activeClient)->create([
        'name' => 'Établissement actif du client',
        'siret' => '73282932000082',
    ]);

    Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $activeClient->id])
        ->mountAction('editEstablishment', ['establishment' => $otherEstablishment->id])
        ->assertActionNotMounted('editEstablishment');

    $tampered = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $activeClient->id])
        ->mountAction('editEstablishment', ['establishment' => $activeEstablishment->id]);

    $tampered
        ->set('mountedActions.0.arguments.establishment', $otherEstablishment->id)
        ->call('searchInseeEstablishment')
        ->assertForbidden();

    Http::assertNothingSent();
});

it('n’applique aucune adresse lors de la modification d’un établissement et préserve les adresses existantes', function (): void {
    establishmentInseeFakeHttp();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => '73282932000074',
    ]);
    $address = ClientAddress::factory()->create([
        'client_id' => null,
        'client_establishment_id' => $establishment->id,
        'line_1' => '1 rue existante',
        'postal_code' => '85000',
        'city' => 'La Roche-sur-Yon',
    ]);

    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->call('searchInseeEstablishment')
        ->call('setInseeEstablishmentFieldDecision', 'name', 'replace')
        ->call('applyInseeEstablishmentSuggestion')
        ->call('confirmInseeEstablishmentSuggestionApplication')
        ->assertMountedActionModalSee('Adresse proposée par l’INSEE — non appliquée')
        ->assertMountedActionModalDontSee('Appliquer l’adresse');

    expect($component->get('mountedActions.0.data'))->not->toHaveKeys([
        'line_1',
        'postal_code',
        'city',
        'country',
        'address',
    ])->and(ClientAddress::query()->count())->toBe(1)
        ->and($address->fresh()->line_1)->toBe('1 rue existante')
        ->and($address->fresh()->postal_code)->toBe('85000')
        ->and($address->fresh()->city)->toBe('La Roche-sur-Yon');

    $component
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(ClientAddress::query()->count())->toBe(1)
        ->and($address->fresh()->line_1)->toBe('1 rue existante')
        ->and($address->fresh()->client_id)->toBeNull()
        ->and($address->fresh()->client_establishment_id)->toBe($establishment->id)
        ->and($establishment->fresh()->name)->toBe('C2ME Montaigu');
});

it('conserve la création manuelle sans recherche avec nom seul ou SIRET seul', function (): void {
    Http::fake();

    $client = establishmentInseeCompany();
    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('createEstablishment')
        ->fillForm([
            'name' => 'Établissement sans SIRET',
            'siret' => null,
            'is_head_office' => false,
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $component
        ->mountAction('createEstablishment')
        ->fillForm([
            'name' => '',
            'siret' => '73282932000082',
            'is_head_office' => false,
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($client->fresh()->establishments)->toHaveCount(2)
        ->and($client->fresh()->establishments->pluck('siret')->all())->toContain('73282932000082')
        ->and(ClientAddress::query()->count())->toBe(0);

    Http::assertNothingSent();
});

it('conserve la modification manuelle et associe les erreurs SIRET au champ siret', function (): void {
    Http::fake();

    $client = establishmentInseeCompany();
    $establishment = ClientEstablishment::factory()->for($client)->create([
        'name' => 'Ancien nom',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);

    $component = Livewire::actingAs(establishmentInseeAdmin())
        ->test(ViewClientPage::class, ['client' => $client->id])
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->fillForm(['name' => 'Nouveau nom'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($establishment->fresh()->name)->toBe('Nouveau nom');

    $component
        ->mountAction('editEstablishment', ['establishment' => $establishment->id])
        ->fillForm([
            'name' => 'Nom interdit',
            'siret' => '12345678200002',
            'is_head_office' => true,
        ])
        ->callMountedAction()
        ->assertHasActionErrors(['siret']);

    expect($establishment->fresh()->name)->toBe('Nouveau nom')
        ->and($establishment->fresh()->siret)->toBe('73282932000074')
        ->and($establishment->fresh()->is_head_office)->toBeFalse();

    Http::assertNothingSent();
});
