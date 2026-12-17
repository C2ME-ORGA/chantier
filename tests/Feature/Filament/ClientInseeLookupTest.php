<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Filament\Pages\CreateClientPage;
use App\Filament\Pages\EditClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\Http;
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

function clientInseeLookupAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientInseeLookupUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function clientInseeLookupCompany(string $legalName, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
        'siren' => '732829320',
    ], $overrides));

    return $client;
}

/**
 * @return array<string, mixed>
 */
function clientInseeLookupLegalUnit(string $siren = '732829320', string $denomination = 'SARL C2ME'): array
{
    return [
        'siren' => $siren,
        'denominationUniteLegale' => $denomination,
        'denominationUsuelle1UniteLegale' => 'C2ME',
        'categorieJuridiqueUniteLegale' => '5499',
        'activitePrincipaleUniteLegale' => '43.91B',
        'etatAdministratifUniteLegale' => 'A',
        'dateCreationUniteLegale' => '2023-03-01',
        'donneeInterneBrute' => 'VALEUR_BRUTE_INSEE',
    ];
}

/**
 * @return array<string, mixed>
 */
function clientInseeLookupSirenResponse(string $siren = '732829320', string $denomination = 'SARL C2ME'): array
{
    return [
        'header' => ['statut' => 200],
        'uniteLegale' => clientInseeLookupLegalUnit($siren, $denomination),
    ];
}

/**
 * @return array<string, mixed>
 */
function clientInseeLookupEstablishmentsResponse(string $siren = '732829320'): array
{
    return [
        'header' => ['statut' => 200, 'total' => 2],
        'etablissements' => [
            [
                'siret' => $siren.'00074',
                'siren' => $siren,
                'etablissementSiege' => true,
                'etatAdministratifEtablissement' => 'A',
                'activitePrincipaleEtablissement' => '43.91C',
                'denominationUsuelleEtablissement' => 'C2ME Montaigu',
                'uniteLegale' => clientInseeLookupLegalUnit($siren),
                'adresseEtablissement' => [
                    'numeroVoieEtablissement' => '12',
                    'typeVoieEtablissement' => 'RUE',
                    'libelleVoieEtablissement' => 'DE LA GARE',
                    'codePostalEtablissement' => '85600',
                    'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
                ],
                'champBrutEtablissement' => 'BRUT_ETABLISSEMENT',
            ],
            [
                'siret' => $siren.'00082',
                'siren' => $siren,
                'etablissementSiege' => false,
                'etatAdministratifEtablissement' => 'F',
                'activitePrincipaleEtablissement' => '43.91B',
                'uniteLegale' => clientInseeLookupLegalUnit($siren),
                'adresseEtablissement' => [],
            ],
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function clientInseeLookupEstablishmentsResponseForLaPoste(): array
{
    return [
        'header' => ['statut' => 200, 'total' => 1],
        'etablissements' => [
            [
                'siret' => '35600000000048',
                'siren' => '356000000',
                'etablissementSiege' => true,
                'etatAdministratifEtablissement' => 'A',
                'activitePrincipaleEtablissement' => '53.10Z',
                'uniteLegale' => clientInseeLookupLegalUnit('356000000', 'LA POSTE'),
                'adresseEtablissement' => [],
            ],
        ],
    ];
}

function clientInseeLookupFakeHttp(): void
{
    Http::fake(function ($request) {
        $url = urldecode($request->url());

        if (str_contains($url, '/siren/732829320')) {
            return Http::response(clientInseeLookupSirenResponse());
        }

        if (str_contains($url, '/siren/356000000')) {
            return Http::response(clientInseeLookupSirenResponse('356000000', 'LA POSTE'));
        }

        if (str_contains($url, '/siret?') && str_contains($url, 'q=siren:732829320')) {
            return Http::response(clientInseeLookupEstablishmentsResponse());
        }

        if (str_contains($url, '/siret?') && str_contains($url, 'q=siren:356000000')) {
            return Http::response(clientInseeLookupEstablishmentsResponseForLaPoste());
        }

        return Http::response([], 404);
    });
}

it('recherche et affiche l’entreprise et ses établissements à la création sans modifier le formulaire', function (): void {
    clientInseeLookupFakeHttp();

    $component = Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Nom saisi manuellement',
            'siren' => '732 829 320',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found')
        ->assertSet('inseeLookupIdentifier', '732829320')
        ->assertSet('inseeSelectedEstablishmentSiret', null)
        ->assertSee('Entreprise proposée par l’INSEE')
        ->assertSee('SARL C2ME')
        ->assertSee('C2ME')
        ->assertSee('43.91B')
        ->assertSee('43.91C')
        ->assertSee('5499')
        ->assertSee('Actif (A)')
        ->assertSee('2023-03-01')
        ->assertSee('Établissements associés')
        ->assertSee('73282932000074')
        ->assertSee('73282932000082')
        ->assertSee('C2ME Montaigu')
        ->assertSee('Siège social')
        ->assertSee('Fermé (F)')
        ->assertSee('12 RUE DE LA GARE, 85600 MONTAIGU-VENDEE, France')
        ->assertDontSee('VALEUR_BRUTE_INSEE')
        ->assertDontSee('BRUT_ETABLISSEMENT')
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'Nom saisi manuellement',
            'siren' => '732 829 320',
        ]);

    $company = $component->get('inseeCompanySuggestion');
    $establishments = $component->get('inseeEstablishments');

    expect($company)->toHaveKeys([
        'legal_name',
        'trade_name',
        'siren',
        'ape_code',
        'legal_form_code',
        'legal_unit_administrative_status',
        'incorporation_date',
    ])
        ->and($company)->not->toHaveKey('donneeInterneBrute')
        ->and($company)->not->toHaveKey('denominationUniteLegale')
        ->and($establishments)->toHaveCount(2)
        ->and($establishments[0])->toHaveKeys([
            'siret',
            'name',
            'ape_code',
            'administrative_status',
            'is_head_office',
            'address',
        ])
        ->and($establishments[0])->not->toHaveKey('champBrutEtablissement')
        ->and($establishments[0])->not->toHaveKey('uniteLegale')
        ->and($establishments[0])->not->toHaveKey('etablissementSiege');

    expect(Client::query()->count())->toBe(0)
        ->and(ClientEstablishment::query()->count())->toBe(0)
        ->and(ClientAddress::query()->count())->toBe(0);

    Http::assertSentCount(2);
});

it('sélectionne un établissement temporairement à la création sans écrire en base', function (): void {
    clientInseeLookupFakeHttp();

    $component = Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Nom saisi manuellement',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany')
        ->call('selectInseeEstablishment', '73282932000082')
        ->assertSet('inseeSelectedEstablishmentSiret', '73282932000082')
        ->assertSee('SIRET de l’établissement sélectionné')
        ->assertSee('Établissement sélectionné')
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'Nom saisi manuellement',
            'siren' => '732829320',
        ]);

    expect(Client::query()->count())->toBe(0)
        ->and(ClientEstablishment::query()->count())->toBe(0)
        ->and(ClientAddress::query()->count())->toBe(0);

    $component->assertSee('73282932000082');
});

it('invalide la sélection précédente lors d’une nouvelle recherche à la création', function (): void {
    clientInseeLookupFakeHttp();

    $component = Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany')
        ->call('selectInseeEstablishment', '73282932000074')
        ->assertSet('inseeSelectedEstablishmentSiret', '73282932000074');

    $component
        ->fillForm(['siren' => '356000000'])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found')
        ->assertSet('inseeLookupIdentifier', '356000000')
        ->assertSet('inseeSelectedEstablishmentSiret', null)
        ->assertSee('35600000000048')
        ->assertDontSee('73282932000074');

    expect($component->get('inseeEstablishments'))->toHaveCount(1);

    $component
        ->call('selectInseeEstablishment', '73282932000074')
        ->assertForbidden();
});

it('n’appelle pas l’API pour un SIREN vide', function (): void {
    Http::fake();

    Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'invalid')
        ->assertSet('inseeSelectedEstablishmentSiret', null)
        ->assertSee('Saisissez un SIREN');

    Http::assertNothingSent();
});

it('n’appelle pas l’API pour un SIREN invalide', function (): void {
    Http::fake();

    Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829321',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'invalid')
        ->assertSet('inseeSelectedEstablishmentSiret', null)
        ->assertSee('L’identifiant fourni est invalide.');

    Http::assertNothingSent();
});

it('présente un état non trouvé à la création', function (): void {
    Http::fake(['*' => Http::response(['header' => ['statut' => 404]], 404)]);

    Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'not_found')
        ->assertSet('inseeEstablishments', [])
        ->assertSee('Aucune entreprise trouvée');

    Http::assertSentCount(1);
});

it('signale une indisponibilité INSEE et permet de poursuivre la saisie manuelle', function (): void {
    Http::fake(['*' => Http::response([], 503)]);

    Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Saisie Manuelle Après Erreur',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'unavailable')
        ->assertSee('temporairement indisponible')
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'Saisie Manuelle Après Erreur',
            'siren' => '732829320',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Client::query()->whereHas('companyDetails', fn ($query) => $query->where('legal_name', 'Saisie Manuelle Après Erreur'))->exists())->toBeTrue();
});

it('invalide les résultats dès que le SIREN du formulaire change sans relancer la recherche', function (): void {
    clientInseeLookupFakeHttp();

    $component = Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732 829 320',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found')
        ->assertSet('inseeLookupIdentifier', '732829320')
        ->assertSee('SARL C2ME')
        ->assertSee('73282932000074');

    Http::assertSentCount(2);

    $component
        ->set('data.siren', '356000000')
        ->assertSet('inseeLookupStatus', 'idle')
        ->assertSet('inseeLookupMessage', null)
        ->assertSet('inseeCompanySuggestion', null)
        ->assertSet('inseeEstablishments', [])
        ->assertSet('inseeSelectedEstablishmentSiret', null)
        ->assertSet('inseeLookupIdentifier', null)
        ->assertSchemaStateSet([
            'type' => 'company',
            'siren' => '356000000',
        ])
        ->assertDontSee('SARL C2ME')
        ->assertDontSee('73282932000074');

    Http::assertSentCount(2);
});

it('invalide la sélection lorsque le SIREN change et refuse l’ancien SIRET', function (): void {
    clientInseeLookupFakeHttp();

    $client = clientInseeLookupCompany('Client SIREN Modifié', [
        'siren' => '732829320',
    ]);

    $component = Livewire::actingAs(clientInseeLookupUser('clients.clients.update'))
        ->test(EditClientPage::class, ['client' => $client->id])
        ->call('searchInseeCompany')
        ->call('selectInseeEstablishment', '73282932000074')
        ->assertSet('inseeSelectedEstablishmentSiret', '73282932000074');

    $component
        ->fillForm(['siren' => '356000000'])
        ->assertSet('inseeLookupStatus', 'idle')
        ->assertSet('inseeLookupMessage', null)
        ->assertSet('inseeCompanySuggestion', null)
        ->assertSet('inseeEstablishments', [])
        ->assertSet('inseeSelectedEstablishmentSiret', null)
        ->assertSet('inseeLookupIdentifier', null);

    expect($client->fresh()->companyDetails->siren)->toBe('732829320');

    $component
        ->call('selectInseeEstablishment', '73282932000074')
        ->assertForbidden();
});

it('refuse la recherche à la création lorsque la permission est retirée', function (): void {
    Http::fake();

    $user = clientInseeLookupUser('clients.clients.create');

    $component = Livewire::actingAs($user)
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ]);

    $user->revokePermissionTo('clients.clients.create');

    $component
        ->call('searchInseeCompany')
        ->assertForbidden();

    Http::assertNothingSent();
});

it('recherche avec clients.clients.update en modification et conserve les données initiales', function (): void {
    clientInseeLookupFakeHttp();

    $client = clientInseeLookupCompany('Ancienne Raison Sociale', [
        'trade_name' => 'Ancien Nom Commercial',
        'siren' => '732829320',
        'vat_number' => 'FR44732829320',
        'legal_form' => 'SARL',
        'share_capital' => 12000,
        'ape_code' => '43.91B',
        'incorporation_date' => '2020-01-01',
    ]);

    $component = Livewire::actingAs(clientInseeLookupUser('clients.clients.update'))
        ->test(EditClientPage::class, ['client' => $client->id])
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'Ancienne Raison Sociale',
            'trade_name' => 'Ancien Nom Commercial',
            'siren' => '732829320',
            'vat_number' => 'FR44732829320',
            'legal_form' => 'SARL',
            'share_capital' => 12000,
            'ape_code' => '43.91B',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found')
        ->assertSee('SARL C2ME')
        ->assertSee('73282932000074')
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'Ancienne Raison Sociale',
            'trade_name' => 'Ancien Nom Commercial',
            'siren' => '732829320',
            'vat_number' => 'FR44732829320',
            'legal_form' => 'SARL',
            'share_capital' => 12000,
            'ape_code' => '43.91B',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('selectInseeEstablishment', '73282932000074')
        ->assertSet('inseeSelectedEstablishmentSiret', '73282932000074');

    expect(ClientEstablishment::query()->count())->toBe(0)
        ->and(ClientAddress::query()->count())->toBe(0)
        ->and($client->fresh()->companyDetails->legal_name)->toBe('Ancienne Raison Sociale')
        ->and($client->fresh()->companyDetails->trade_name)->toBe('Ancien Nom Commercial');
});

it('invalide la sélection précédente lors d’une nouvelle recherche en modification', function (): void {
    clientInseeLookupFakeHttp();

    $client = clientInseeLookupCompany('Client Modification Recherche', [
        'siren' => '732829320',
    ]);

    $component = Livewire::actingAs(clientInseeLookupUser('clients.clients.update'))
        ->test(EditClientPage::class, ['client' => $client->id])
        ->call('searchInseeCompany')
        ->call('selectInseeEstablishment', '73282932000074')
        ->assertSet('inseeSelectedEstablishmentSiret', '73282932000074');

    $component
        ->fillForm(['siren' => '356000000'])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found')
        ->assertSet('inseeSelectedEstablishmentSiret', null)
        ->assertSee('35600000000048')
        ->assertDontSee('73282932000074');

    $component
        ->call('selectInseeEstablishment', '73282932000074')
        ->assertForbidden();
});

it('refuse la recherche en modification lorsque la permission est retirée', function (): void {
    Http::fake();

    $client = clientInseeLookupCompany('Client Modification Non Autorisé');
    $user = clientInseeLookupUser('clients.clients.update');

    $component = Livewire::actingAs($user)
        ->test(EditClientPage::class, ['client' => $client->id]);

    $user->revokePermissionTo('clients.clients.update');

    $component
        ->call('searchInseeCompany')
        ->assertForbidden();

    Http::assertNothingSent();
});

it('refuse la recherche sur un client archivé après le montage', function (): void {
    Http::fake();

    $client = clientInseeLookupCompany('Client Archivé Recherche INSEE');

    $component = Livewire::actingAs(clientInseeLookupAdmin())
        ->test(EditClientPage::class, ['client' => $client->id]);

    $client->archive();

    $component
        ->call('searchInseeCompany')
        ->assertNotFound();

    Http::assertNothingSent();
});

it('refuse un SIRET valide pour un autre SIREN absent des résultats', function (): void {
    clientInseeLookupFakeHttp();

    $component = Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found');

    expect($component->get('inseeSelectedEstablishmentSiret'))->toBeNull();

    $component
        ->call('selectInseeEstablishment', '35600000000048')
        ->assertForbidden();
});

it('refuse un SIRET injecté incohérent avec le SIREN courant', function (): void {
    clientInseeLookupFakeHttp();

    $component = Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found');

    $component
        ->call('selectInseeEstablishment', '73282932000099')
        ->assertForbidden();
});

it('refuse un SIRET injecté directement dans l’état Livewire', function (): void {
    clientInseeLookupFakeHttp();

    $component = Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany')
        ->call('selectInseeEstablishment', '73282932000074')
        ->assertSet('inseeSelectedEstablishmentSiret', '73282932000074');

    $component
        ->set('inseeSelectedEstablishmentSiret', '35600000000048')
        ->assertSet('inseeSelectedEstablishmentSiret', null);

    $component
        ->set('inseeSelectedEstablishmentSiret', '73282932000082')
        ->assertSet('inseeSelectedEstablishmentSiret', '73282932000082');
});

it('conserve les suggestions de doublons existantes sans interférence avec l’INSEE', function (): void {
    clientInseeLookupCompany('Entreprise Existante Doublon', [
        'siren' => '123456782',
    ]);

    Livewire::actingAs(clientInseeLookupAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Existante Doublon',
            'siren' => '123456782',
        ])
        ->call('searchAttachmentSuggestions')
        ->assertSet('showAttachmentSuggestions', true)
        ->assertSet('inseeLookupStatus', 'idle')
        ->assertSee('Entreprise Existante Doublon');
});
