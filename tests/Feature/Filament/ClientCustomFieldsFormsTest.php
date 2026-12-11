<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Filament\Pages\CreateClientPage;
use App\Filament\Pages\EditClientPage;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function customFieldFormAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function customFieldFormCompany(string $legalName = 'Entreprise Champs Personnalisés'): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

it('affiche les champs selon le type de client et masque les définitions inactives', function (): void {
    $company = ClientCustomFieldDefinition::factory()->text()->forCompany()->create([
        'code' => 'champ_entreprise',
        'label' => 'Champ entreprise',
    ]);
    $individual = ClientCustomFieldDefinition::factory()->text()->forIndividual()->create([
        'code' => 'champ_particulier',
        'label' => 'Champ particulier',
    ]);
    $all = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => 'champ_tous',
        'label' => 'Champ tous',
    ]);
    $inactive = ClientCustomFieldDefinition::factory()->text()->inactive()->create([
        'code' => 'champ_inactif',
        'label' => 'Champ inactif',
    ]);

    Livewire::actingAs(customFieldFormAdmin())
        ->test(CreateClientPage::class)
        ->assertFormFieldVisible('custom_fields.'.$company->code)
        ->assertFormFieldVisible('custom_fields.'.$all->code)
        ->assertFormFieldHidden('custom_fields.'.$individual->code)
        ->assertFormFieldDoesNotExist('custom_fields.'.$inactive->code)
        ->fillForm(['type' => 'individual'])
        ->assertFormFieldHidden('custom_fields.'.$company->code)
        ->assertFormFieldVisible('custom_fields.'.$individual->code);
});

it('préremplit les huit types de champ dans le formulaire de modification', function (): void {
    $client = customFieldFormCompany();
    $text = ClientCustomFieldDefinition::factory()->text()->create(['code' => 'champ_texte', 'label' => 'Texte']);
    $longText = ClientCustomFieldDefinition::factory()->longText()->create(['code' => 'champ_long', 'label' => 'Long']);
    $integer = ClientCustomFieldDefinition::factory()->integer()->create(['code' => 'champ_entier', 'label' => 'Entier']);
    $decimal = ClientCustomFieldDefinition::factory()->decimal()->create(['code' => 'champ_decimal', 'label' => 'Décimal']);
    $date = ClientCustomFieldDefinition::factory()->date()->create(['code' => 'champ_date', 'label' => 'Date']);
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->create(['code' => 'champ_booleen', 'label' => 'Booléen']);
    $select = ClientCustomFieldDefinition::factory()->select([
        ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
    ])->create(['code' => 'champ_liste', 'label' => 'Liste']);
    $url = ClientCustomFieldDefinition::factory()->url()->create(['code' => 'champ_url', 'label' => 'URL']);

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($text)->create(['value_text' => 'Texte existant']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($longText)->create(['value_text' => 'Texte long existant']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($integer)->create(['value_integer' => 42]);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($decimal)->create(['value_decimal' => '12.3400']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($date)->create(['value_date' => '2026-03-15']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($boolean)->create(['value_boolean' => false]);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($select)->create(['value_text' => 'industrie']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($url)->create(['value_text' => 'https://example.test']);

    Livewire::actingAs(customFieldFormAdmin())
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->assertSchemaStateSet([
            'custom_fields.'.$text->code => 'Texte existant',
            'custom_fields.'.$longText->code => 'Texte long existant',
            'custom_fields.'.$integer->code => 42,
            'custom_fields.'.$decimal->code => '12.3400',
            'custom_fields.'.$date->code => '2026-03-15',
            'custom_fields.'.$boolean->code => '0',
            'custom_fields.'.$select->code => 'industrie',
            'custom_fields.'.$url->code => 'https://example.test',
        ]);
});

it('enregistre les champs personnalisés depuis la modification client', function (): void {
    $client = customFieldFormCompany();
    $text = ClientCustomFieldDefinition::factory()->text()->create(['code' => 'champ_texte', 'label' => 'Texte']);
    $other = ClientCustomFieldDefinition::factory()->text()->create(['code' => 'champ_autre', 'label' => 'Autre']);
    $inactive = ClientCustomFieldDefinition::factory()->text()->inactive()->create(['code' => 'champ_inactif', 'label' => 'Inactif']);

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($other)->create(['value_text' => 'À conserver']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($inactive)->create(['value_text' => 'Valeur historique']);

    Livewire::actingAs(customFieldFormAdmin())
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->fillForm([
            'custom_fields' => [
                $text->code => 'Nouvelle valeur',
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $values = $client->fresh()->customFieldValues()->get()->keyBy('definition_id');

    expect($values->get($text->getKey())->value_text)->toBe('Nouvelle valeur')
        ->and($values->get($other->getKey())->value_text)->toBe('À conserver')
        ->and($values->get($inactive->getKey())->value_text)->toBe('Valeur historique');
});

it('enregistre et restitue un champ dont le libellé est numérique', function (): void {
    $client = customFieldFormCompany();
    $definition = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => 'champ_2024',
        'label' => '2024',
    ]);

    Livewire::actingAs(customFieldFormAdmin())
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->assertFormFieldVisible('custom_fields.champ_2024')
        ->fillForm([
            'custom_fields' => [
                'champ_2024' => 'Valeur 2024',
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $value = $client->fresh()->customFieldValues()
        ->where('definition_id', $definition->getKey())
        ->first();

    expect($value?->value_text)->toBe('Valeur 2024');

    Livewire::actingAs(customFieldFormAdmin())
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->assertSchemaStateSet([
            'custom_fields.champ_2024' => 'Valeur 2024',
        ]);
});

it('gère un code numérique historique sans le confondre avec un identifiant', function (): void {
    $client = customFieldFormCompany();
    $legacy = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => '2',
        'label' => 'Champ numérique historique',
    ]);
    $other = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => 'autre_champ',
        'label' => 'Autre champ',
    ]);

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($other)->create([
        'value_text' => 'Valeur autre',
    ]);

    Livewire::actingAs(customFieldFormAdmin())
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->assertFormFieldVisible('custom_fields.code:2')
        ->assertSchemaStateSet([
            'custom_fields.code:2' => null,
            'custom_fields.autre_champ' => 'Valeur autre',
        ])
        ->fillForm([
            'custom_fields' => [
                'code:2' => 'Valeur historique',
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $values = $client->fresh()->customFieldValues()->get()->keyBy('definition_id');

    expect($values->get($legacy->getKey())?->value_text)->toBe('Valeur historique')
        ->and($values->get($other->getKey())?->value_text)->toBe('Valeur autre');
});

it('crée un client avec une valeur obligatoire depuis le formulaire', function (): void {
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create([
        'code' => 'champ_obligatoire',
        'label' => 'Champ obligatoire',
    ]);

    Livewire::actingAs(customFieldFormAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Complète',
            'custom_fields' => [
                $required->code => 'Valeur fournie',
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $client = Client::query()->whereHas('companyDetails', fn ($query) => $query->where('legal_name', 'Entreprise Complète'))->firstOrFail();

    expect($client->customFieldValues()->first()?->value_text)->toBe('Valeur fournie');
});

it('bloque la création depuis le formulaire lorsqu’un champ obligatoire manque', function (): void {
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create([
        'code' => 'champ_obligatoire',
        'label' => 'Champ obligatoire',
    ]);

    Livewire::actingAs(customFieldFormAdmin())
        ->test(CreateClientPage::class)
        ->fillForm([
            'type' => 'company',
            'legal_name' => 'Entreprise Incomplète',
        ])
        ->call('create')
        ->assertHasFormErrors(['custom_fields.'.$required->code]);

    expect(Client::query()->count())->toBe(0);
});

it('bloque une modification ordinaire puis accepte la régularisation', function (): void {
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create([
        'code' => 'champ_obligatoire',
        'label' => 'Champ obligatoire',
    ]);
    $client = customFieldFormCompany('Raison À Compléter');

    $component = Livewire::actingAs(customFieldFormAdmin())
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->fillForm(['legal_name' => 'Raison Modifiée'])
        ->call('save')
        ->assertHasFormErrors(['custom_fields.'.$required->code]);

    expect($client->fresh()->companyDetails->legal_name)->toBe('Raison À Compléter');

    $component
        ->fillForm([
            'custom_fields' => [
                $required->code => 'Valeur régularisée',
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($client->fresh()->companyDetails->legal_name)->toBe('Raison Modifiée')
        ->and($client->fresh()->customFieldValues()->first()?->value_text)->toBe('Valeur régularisée');
});

it('applique la validation serveur d’une option inactive depuis le formulaire', function (): void {
    $client = customFieldFormCompany();
    $definition = ClientCustomFieldDefinition::factory()->select([
        ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
    ])->create(['code' => 'champ_liste', 'label' => 'Liste']);

    Livewire::actingAs(customFieldFormAdmin())
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->fillForm([
            'custom_fields' => [
                $definition->code => 'industrie',
            ],
        ])
        ->call('save')
        ->assertHasFormErrors(['custom_fields.'.$definition->code]);

    expect(ClientCustomFieldValue::query()->count())->toBe(0);
});

it('masque les champs personnalisés à un utilisateur sans permission de mise à jour', function (): void {
    $client = customFieldFormCompany();
    $definition = ClientCustomFieldDefinition::factory()->text()->create(['code' => 'champ_texte']);

    $user = User::factory()->create();
    $user->givePermissionTo('clients.clients.update');

    Livewire::actingAs($user)
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->assertFormFieldDoesNotExist('custom_fields.'.$definition->code)
        ->fillForm(['legal_name' => 'Raison Sans Champs'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($client->fresh()->companyDetails->legal_name)->toBe('Raison Sans Champs');
});

it('explique à un utilisateur non habilité qu’une régularisation est nécessaire', function (): void {
    $required = ClientCustomFieldDefinition::factory()->text()->required()->create([
        'code' => 'champ_obligatoire',
        'label' => 'Champ obligatoire',
    ]);
    $client = customFieldFormCompany('Raison À Régulariser Par Un Tiers');

    $user = User::factory()->create();
    $user->givePermissionTo('clients.clients.update');

    Livewire::actingAs($user)
        ->test(EditClientPage::class, ['client' => $client->getKey()])
        ->assertFormFieldDoesNotExist('custom_fields.'.$required->code)
        ->fillForm(['legal_name' => 'Raison Modifiée Sans Droits'])
        ->call('save')
        ->assertHasFormErrors(['custom_fields']);

    expect($client->fresh()->companyDetails->legal_name)->toBe('Raison À Régulariser Par Un Tiers');
});

it('affiche les valeurs personnalisées en consultation avec leurs formats et options historiques', function (): void {
    $client = customFieldFormCompany();
    $text = ClientCustomFieldDefinition::factory()->text()->create(['code' => 'champ_texte', 'label' => 'Libellé texte']);
    $boolean = ClientCustomFieldDefinition::factory()->boolean()->create(['code' => 'champ_booleen', 'label' => 'Libellé booléen']);
    $date = ClientCustomFieldDefinition::factory()->date()->create(['code' => 'champ_date', 'label' => 'Libellé date']);
    $decimal = ClientCustomFieldDefinition::factory()->decimal()->create(['code' => 'champ_decimal', 'label' => 'Libellé décimal']);
    $select = ClientCustomFieldDefinition::factory()->select([
        ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie historique', 'is_active' => false],
    ])->create(['code' => 'champ_liste', 'label' => 'Libellé liste']);
    $inactive = ClientCustomFieldDefinition::factory()->text()->inactive()->create(['code' => 'champ_inactif', 'label' => 'Libellé définition inactive']);
    $url = ClientCustomFieldDefinition::factory()->url()->create(['code' => 'champ_url', 'label' => 'Libellé URL']);

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($text)->create(['value_text' => 'Valeur texte']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($boolean)->create(['value_boolean' => false]);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($date)->create(['value_date' => '2026-03-15']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($decimal)->create(['value_decimal' => '1234.5000']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($select)->create(['value_text' => 'industrie']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($inactive)->create(['value_text' => 'Valeur historique conservée']);
    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($url)->create(['value_text' => 'https://example.test/page']);

    $viewer = User::factory()->create();
    $viewer->givePermissionTo('clients.clients.view');

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->getKey()])
        ->set('activeTab', 'custom_fields')
        ->assertSee('Libellé texte')
        ->assertSee('Valeur texte')
        ->assertSee('Libellé booléen')
        ->assertSee('Non')
        ->assertSee('15/03/2026')
        ->assertSee('1 234,5')
        ->assertSee('Industrie historique')
        ->assertSee('Libellé définition inactive')
        ->assertSee('Valeur historique conservée')
        ->assertSee('https://example.test/page')
        ->assertSee('Historique')
        ->assertDontSee('champ_texte');
});

it('respecte les périmètres et les permissions de consultation', function (): void {
    $client = Client::factory()->create(['type' => 'individual']);
    $client->individualDetails()->create(['first_name' => 'Camille', 'last_name' => 'Martin']);

    $companyOnly = ClientCustomFieldDefinition::factory()->text()->forCompany()->create([
        'code' => 'champ_entreprise',
        'label' => 'Champ entreprise historique',
    ]);
    $companyEmpty = ClientCustomFieldDefinition::factory()->text()->forCompany()->create([
        'code' => 'champ_entreprise_vide',
        'label' => 'Champ entreprise vide',
    ]);
    $applicable = ClientCustomFieldDefinition::factory()->text()->create([
        'code' => 'champ_applicable',
        'label' => 'Champ applicable',
    ]);

    ClientCustomFieldValue::factory()->forClient($client)->forDefinition($companyOnly)->create([
        'value_text' => 'Valeur hors périmètre',
    ]);

    $viewer = User::factory()->create();
    $viewer->givePermissionTo('clients.clients.view');

    Livewire::actingAs($viewer)
        ->test(ViewClientPage::class, ['client' => $client->getKey()])
        ->set('activeTab', 'custom_fields')
        ->assertSee('Champ entreprise historique')
        ->assertSee('Valeur hors périmètre')
        ->assertSee('Champ applicable')
        ->assertDontSee('Champ entreprise vide');

    $withoutView = User::factory()->create();

    Livewire::actingAs($withoutView)
        ->test(ViewClientPage::class, ['client' => $client->getKey()])
        ->assertForbidden();

    expect($companyEmpty->exists)->toBeTrue()
        ->and($applicable->exists)->toBeTrue();
});
