<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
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

function clientInseeApplicationAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientInseeApplicationUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_merge(['identity.admin_panel.access'], array_values($permissions)));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function clientInseeApplicationCompany(string $legalName, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
        'siren' => '732829320',
    ], $overrides));

    return $client;
}

/**
 * @param  array<string, mixed>  $legalUnitOverrides
 */
function clientInseeApplicationFakeHttp(array $legalUnitOverrides = []): void
{
    Http::fake(function ($request) use ($legalUnitOverrides) {
        $url = urldecode($request->url());

        if (str_contains($url, '/siren/732829320')) {
            return Http::response([
                'header' => ['statut' => 200],
                'uniteLegale' => array_merge([
                    'siren' => '732829320',
                    'denominationUniteLegale' => 'SARL C2ME',
                    'denominationUsuelle1UniteLegale' => 'C2ME',
                    'categorieJuridiqueUniteLegale' => '5499',
                    'activitePrincipaleUniteLegale' => '43.91B',
                    'etatAdministratifUniteLegale' => 'A',
                    'dateCreationUniteLegale' => '2023-03-01',
                    'donneeInterneBrute' => 'VALEUR_BRUTE_INSEE',
                ], $legalUnitOverrides),
            ]);
        }

        if (str_contains($url, '/siret?') && str_contains($url, 'q=siren:732829320')) {
            return Http::response([
                'header' => ['statut' => 200, 'total' => 0],
                'etablissements' => [],
            ]);
        }

        return Http::response([], 404);
    });
}

it('affiche la comparaison des cinq champs autorisés à la création', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'C2ME Ancienne',
            'trade_name' => '',
            'siren' => '732 829 320',
            'ape_code' => '4321A',
            'incorporation_date' => '',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found')
        ->assertSee('Informations à reprendre dans le formulaire')
        ->assertSee('Valeur actuelle')
        ->assertSee('Proposition INSEE')
        ->assertSee('Décision')
        ->assertSee('C2ME Ancienne')
        ->assertSee('SARL C2ME')
        ->assertSee('43.91B')
        ->assertSee('2023-03-01')
        ->assertSee('Conserver')
        ->assertSee('Compléter si vide')
        ->assertSee('Remplacer')
        ->assertDontSee('VALEUR_BRUTE_INSEE');

    expect($component->get('inseeFieldDecisions'))->toBe([
        'legal_name' => 'keep',
        'trade_name' => 'complete_if_empty',
        'siren' => 'keep',
        'ape_code' => 'keep',
        'incorporation_date' => 'complete_if_empty',
    ])
        ->and($component->get('inseeApplicationResult'))->toBeNull();

    $component->assertSchemaStateSet([
        'type' => 'company',
        'legal_name' => 'C2ME Ancienne',
        'trade_name' => '',
        'siren' => '732 829 320',
        'ape_code' => '4321A',
        'incorporation_date' => '',
    ]);

    expect(Client::query()->count())->toBe(0);
    Http::assertSentCount(2);
});

it('affiche la comparaison en modification sans écraser les données initiales', function (): void {
    clientInseeApplicationFakeHttp();

    $client = clientInseeApplicationCompany('Ancienne Raison Sociale', [
        'trade_name' => 'Ancien Nom Commercial',
        'siren' => '732829320',
        'vat_number' => 'FR44732829320',
        'legal_form' => 'SARL',
        'share_capital' => 12000,
        'ape_code' => '4321A',
        'incorporation_date' => '2020-01-01',
    ]);

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found')
        ->assertSee('Ancienne Raison Sociale')
        ->assertSee('SARL C2ME')
        ->assertSee('Informations à reprendre dans le formulaire')
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'Ancienne Raison Sociale',
            'trade_name' => 'Ancien Nom Commercial',
            'siren' => '732829320',
            'vat_number' => 'FR44732829320',
            'legal_form' => 'SARL',
            'share_capital' => 12000,
            'ape_code' => '4321A',
            'incorporation_date' => '2020-01-01',
        ]);

    expect($component->get('inseeFieldDecisions'))->toBe([
        'legal_name' => 'keep',
        'trade_name' => 'keep',
        'siren' => 'keep',
        'ape_code' => 'keep',
        'incorporation_date' => 'keep',
    ]);

    expect($client->fresh()->companyDetails->legal_name)->toBe('Ancienne Raison Sociale');
});

it('applique keep et complete_if_empty sans confirmation et sans sauvegarder en base', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Nom Actuel',
            'trade_name' => '',
            'siren' => '732829320',
            'ape_code' => '43.91B',
            'incorporation_date' => '',
            'vat_number' => 'FR44732829320',
            'legal_form' => 'SARL',
            'share_capital' => 12000,
            'website' => 'https://example.test',
        ])
        ->call('searchInseeCompany')
        ->assertSet('inseeLookupStatus', 'found')
        ->call('applyInseeCompanySuggestion')
        ->assertSet('inseePendingReplacements', [])
        ->assertSee('Résultat de l’application des informations INSEE')
        ->assertSee('Champs appliqués')
        ->assertSee('Champs conservés')
        ->assertDontSee('Confirmation des remplacements')
        ->assertDontSee('Aucun champ appliqué.');

    expect($component->get('inseeApplicationResult'))->toBe([
        'applied_fields' => ['trade_name', 'incorporation_date'],
        'kept_fields' => ['legal_name', 'siren', 'ape_code'],
        'ignored_fields' => [],
    ]);

    $component->assertSchemaStateSet([
        'type' => 'company',
        'legal_name' => 'Nom Actuel',
        'trade_name' => 'C2ME',
        'siren' => '732829320',
        'ape_code' => '43.91B',
        'incorporation_date' => '2023-03-01',
        'vat_number' => 'FR44732829320',
        'legal_form' => 'SARL',
        'share_capital' => 12000,
        'website' => 'https://example.test',
    ]);

    expect(Client::query()->count())->toBe(0)
        ->and(ClientEstablishment::query()->count())->toBe(0)
        ->and(ClientAddress::query()->count())->toBe(0);

    $component
        ->fillForm(['legal_name' => 'Nom Modifié Manuellement'])
        ->assertSchemaStateSet([
            'legal_name' => 'Nom Modifié Manuellement',
            'trade_name' => 'C2ME',
            'incorporation_date' => '2023-03-01',
        ]);
});

it('conserve un champ déjà renseigné avec complete_if_empty', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Nom Actuel',
            'trade_name' => 'Nom Commercial Existant',
            'siren' => '732829320',
            'ape_code' => '43.91B',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('searchInseeCompany')
        ->call('setInseeFieldDecision', 'trade_name', 'complete_if_empty')
        ->call('applyInseeCompanySuggestion')
        ->assertSet('inseePendingReplacements', [])
        ->assertDontSee('Confirmation des remplacements');

    expect($component->get('inseeApplicationResult'))->toBe([
        'applied_fields' => [],
        'kept_fields' => ['legal_name', 'trade_name', 'siren', 'ape_code', 'incorporation_date'],
        'ignored_fields' => [],
    ]);

    $component->assertSchemaStateSet([
        'trade_name' => 'Nom Commercial Existant',
    ]);

    expect(Client::query()->count())->toBe(0);
});

it('exige une confirmation explicite avant de remplacer des valeurs existantes', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'C2ME Ancienne',
            'trade_name' => 'Nom Conservé',
            'siren' => '732829320',
            'ape_code' => '4321A',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('searchInseeCompany')
        ->call('setInseeFieldDecision', 'legal_name', 'replace')
        ->call('setInseeFieldDecision', 'ape_code', 'replace')
        ->call('applyInseeCompanySuggestion')
        ->assertSet('inseeApplicationResult', null)
        ->assertSee('Confirmation des remplacements')
        ->assertSee('Les informations suivantes vont être remplacées')
        ->assertSee('C2ME Ancienne')
        ->assertSee('SARL C2ME')
        ->assertSee('4321A')
        ->assertSee('43.91B')
        ->assertSee('Confirmer l’application')
        ->assertSchemaStateSet([
            'legal_name' => 'C2ME Ancienne',
            'ape_code' => '4321A',
        ]);

    expect($component->get('inseePendingReplacements'))->toBe([
        'legal_name' => [
            'label' => 'Raison sociale',
            'current' => 'C2ME Ancienne',
            'proposed' => 'SARL C2ME',
        ],
        'ape_code' => [
            'label' => 'Code APE',
            'current' => '4321A',
            'proposed' => '43.91B',
        ],
    ]);

    expect(Client::query()->count())->toBe(0);

    $component
        ->call('confirmInseeCompanySuggestionApplication')
        ->assertSet('inseePendingReplacements', [])
        ->assertSet('inseePendingConfirmationFingerprint', null)
        ->assertSee('Résultat de l’application des informations INSEE')
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'SARL C2ME',
            'trade_name' => 'Nom Conservé',
            'siren' => '732829320',
            'ape_code' => '43.91B',
            'incorporation_date' => '2020-01-01',
        ]);

    expect($component->get('inseeApplicationResult'))->toBe([
        'applied_fields' => ['legal_name', 'ape_code'],
        'kept_fields' => ['trade_name', 'siren', 'incorporation_date'],
        'ignored_fields' => [],
    ]);

    expect(Client::query()->count())->toBe(0);

    $component
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Client::query()->count())->toBe(1)
        ->and(Client::query()->firstOrFail()->companyDetails->legal_name)->toBe('SARL C2ME');
});

it('n’efface pas une valeur existante lorsque la proposition INSEE est absente', function (): void {
    clientInseeApplicationFakeHttp(['activitePrincipaleUniteLegale' => null]);

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Nom Actuel',
            'trade_name' => 'Nom Commercial Existant',
            'siren' => '732829320',
            'ape_code' => '4321A',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('searchInseeCompany')
        ->assertSee('Proposition absente — conservé');

    expect($component->get('inseeFieldDecisions')['ape_code'])->toBe('keep');

    $component
        ->call('setInseeFieldDecision', 'ape_code', 'replace')
        ->call('applyInseeCompanySuggestion')
        ->assertSet('inseePendingReplacements', [])
        ->assertDontSee('Confirmation des remplacements')
        ->assertSee('Champs ignorés')
        ->assertSee('proposition absente')
        ->assertSchemaStateSet([
            'ape_code' => '4321A',
        ]);

    expect($component->get('inseeApplicationResult'))->toBe([
        'applied_fields' => [],
        'kept_fields' => ['legal_name', 'trade_name', 'siren', 'incorporation_date'],
        'ignored_fields' => ['ape_code' => 'proposal_missing'],
    ]);

    expect(Client::query()->count())->toBe(0);
});

it('refuse un champ non autorisé dans une décision', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany');

    $component
        ->call('setInseeFieldDecision', 'legal_form_code', 'replace')
        ->assertForbidden();
});

it('refuse une décision inconnue', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany');

    $component
        ->call('setInseeFieldDecision', 'legal_name', 'supprimer')
        ->assertForbidden();
});

it('refuse une confirmation devenue obsolète après changement de décision', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'C2ME Ancienne',
            'trade_name' => 'Nom Conservé',
            'siren' => '732829320',
            'ape_code' => '43.91B',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('searchInseeCompany')
        ->call('setInseeFieldDecision', 'legal_name', 'replace')
        ->call('applyInseeCompanySuggestion')
        ->assertSee('Confirmation des remplacements');

    $component
        ->call('setInseeFieldDecision', 'legal_name', 'keep')
        ->assertSet('inseePendingReplacements', [])
        ->assertSchemaStateSet(['legal_name' => 'C2ME Ancienne']);

    $component
        ->call('confirmInseeCompanySuggestionApplication')
        ->assertForbidden();
});

it('refuse une confirmation obsolète après modification manuelle du formulaire', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'C2ME Ancienne',
            'trade_name' => 'Nom Conservé',
            'siren' => '732829320',
            'ape_code' => '43.91B',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('searchInseeCompany')
        ->call('setInseeFieldDecision', 'legal_name', 'replace')
        ->call('applyInseeCompanySuggestion')
        ->assertSee('Confirmation des remplacements');

    $component
        ->set('data.legal_name', 'Saisie Manuelle Modifiée')
        ->assertSet('inseePendingReplacements', [])
        ->assertSchemaStateSet(['legal_name' => 'Saisie Manuelle Modifiée']);

    $component
        ->call('confirmInseeCompanySuggestionApplication')
        ->assertForbidden();
});

it('refuse une confirmation obsolète après changement du SIREN', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'C2ME Ancienne',
            'trade_name' => 'Nom Conservé',
            'siren' => '732829320',
            'ape_code' => '43.91B',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('searchInseeCompany')
        ->call('setInseeFieldDecision', 'legal_name', 'replace')
        ->call('applyInseeCompanySuggestion')
        ->assertSee('Confirmation des remplacements');

    $component
        ->set('data.siren', '356000000')
        ->assertSet('inseeLookupStatus', 'idle')
        ->assertSet('inseeLookupMessage', null)
        ->assertSet('inseeCompanySuggestion', null)
        ->assertSet('inseeEstablishments', [])
        ->assertSet('inseeSelectedEstablishmentSiret', null)
        ->assertSet('inseeLookupIdentifier', null)
        ->assertSet('inseeFieldDecisions', [])
        ->assertSet('inseePendingReplacements', [])
        ->assertSet('inseeApplicationResult', null)
        ->assertSchemaStateSet([
            'legal_name' => 'C2ME Ancienne',
            'siren' => '356000000',
        ]);

    $component
        ->call('confirmInseeCompanySuggestionApplication')
        ->assertForbidden();
});

it('refuse d’appliquer une recherche obsolète après changement du SIREN', function (): void {
    clientInseeApplicationFakeHttp();

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'C2ME Ancienne',
            'trade_name' => 'Nom Conservé',
            'siren' => '732829320',
            'ape_code' => '43.91B',
            'incorporation_date' => '2020-01-01',
        ])
        ->call('searchInseeCompany');

    $component
        ->set('data.siren', '356000000')
        ->assertSet('inseeLookupStatus', 'idle')
        ->assertSchemaStateSet(['legal_name' => 'C2ME Ancienne']);

    $component
        ->call('applyInseeCompanySuggestion')
        ->assertForbidden();
});

it('refuse l’application sans permission à la création', function (): void {
    clientInseeApplicationFakeHttp();

    $user = clientInseeApplicationUser('clients.clients.create');

    $component = Livewire::actingAs($user)
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'siren' => '732829320',
        ])
        ->call('searchInseeCompany');

    $user->revokePermissionTo('clients.clients.create');

    $component
        ->call('applyInseeCompanySuggestion')
        ->assertForbidden();
});

it('refuse l’application sans permission ou sur un client non modifiable en modification', function (): void {
    clientInseeApplicationFakeHttp();

    $client = clientInseeApplicationCompany('Client Modification Sécurisée');
    $user = clientInseeApplicationUser('clients.clients.update');

    $component = Livewire::actingAs($user)
        ->test(EditClientPage::class, ['client' => $client->id])
        ->call('searchInseeCompany');

    $user->revokePermissionTo('clients.clients.update');

    $component
        ->call('applyInseeCompanySuggestion')
        ->assertForbidden();

    $admin = clientInseeApplicationAdmin();
    $component = Livewire::actingAs($admin)
        ->test(EditClientPage::class, ['client' => $client->id])
        ->call('searchInseeCompany');

    $client->archive();

    $component
        ->call('applyInseeCompanySuggestion')
        ->assertNotFound();
});

it('applique les informations en modification en préservant les champs personnalisés et sans sauvegarde automatique', function (): void {
    clientInseeApplicationFakeHttp();

    $client = clientInseeApplicationCompany('Ancienne Raison Sociale', [
        'trade_name' => 'Ancien Nom Commercial',
        'siren' => '732829320',
        'vat_number' => 'FR44732829320',
        'legal_form' => 'SARL',
        'share_capital' => 12000,
        'ape_code' => '4321A',
        'incorporation_date' => '2020-01-01',
    ]);
    $customField = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => 'champ_insee_preserve',
        'label' => 'Champ personnalisé préservé',
    ]);
    $customValue = ClientCustomFieldValue::factory()->forClient($client)->forDefinition($customField)->create([
        'value_text' => 'Texte existant préservé',
    ]);

    $component = Livewire::actingAs(clientInseeApplicationAdmin())
        ->test(EditClientPage::class, ['client' => $client->id])
        ->call('searchInseeCompany')
        ->call('setInseeFieldDecision', 'legal_name', 'replace')
        ->call('applyInseeCompanySuggestion')
        ->assertSee('Confirmation des remplacements')
        ->call('confirmInseeCompanySuggestionApplication')
        ->assertSchemaStateSet([
            'type' => 'company',
            'legal_name' => 'SARL C2ME',
            'trade_name' => 'Ancien Nom Commercial',
            'siren' => '732829320',
            'vat_number' => 'FR44732829320',
            'legal_form' => 'SARL',
            'share_capital' => 12000,
            'ape_code' => '4321A',
            'incorporation_date' => '2020-01-01',
            'custom_fields.'.$customField->code => 'Texte existant préservé',
        ]);

    expect($client->fresh()->companyDetails->legal_name)->toBe('Ancienne Raison Sociale')
        ->and($customValue->fresh()->value_text)->toBe('Texte existant préservé')
        ->and(ClientEstablishment::query()->count())->toBe(0)
        ->and(ClientAddress::query()->count())->toBe(0);

    $component
        ->call('save')
        ->assertHasNoFormErrors();

    expect($client->fresh()->companyDetails->legal_name)->toBe('SARL C2ME')
        ->and($customValue->fresh()->value_text)->toBe('Texte existant préservé');
});
