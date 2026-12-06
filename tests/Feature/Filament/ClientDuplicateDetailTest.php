<?php

use App\Domains\Clients\Actions\DismissClientDuplicateCandidate;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Filament\Pages\ClientDuplicatesPage;
use App\Filament\Pages\ViewClientDuplicatePage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function duplicateDetailUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_values($permissions));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function duplicateDetailDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function duplicateDetailAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function duplicateDetailSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('SA');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function duplicateDetailCompany(string $legalName, ?string $siren = null, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
        'siren' => $siren,
    ], $overrides));

    return $client;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function duplicateDetailCandidate(Client $first, Client $second, array $overrides = []): ClientDuplicateCandidate
{
    return ClientDuplicateCandidate::create([
        'client_id' => min((int) $first->getKey(), (int) $second->getKey()),
        'candidate_client_id' => max((int) $first->getKey(), (int) $second->getKey()),
        'level' => $overrides['level'] ?? 'probable',
        'score' => array_key_exists('score', $overrides) ? $overrides['score'] : 80,
        'reasons' => array_key_exists('reasons', $overrides)
            ? $overrides['reasons']
            : ['schema_version' => 1, 'fusionability' => 'eligible_for_review'],
        'status' => $overrides['status'] ?? ClientDuplicateCandidateStatus::Open,
        'detected_at' => $overrides['detected_at'] ?? now(),
    ]);
}

/**
 * @return array<string, mixed>
 */
function duplicateDetailReasons(): array
{
    $left = [
        'client_id' => 1,
        'record_type' => 'client',
        'record_id' => 1,
        'owner_type' => 'client',
        'owner_id' => 1,
    ];
    $right = [
        'client_id' => 2,
        'record_type' => 'client',
        'record_id' => 2,
        'owner_type' => 'client',
        'owner_id' => 2,
    ];

    return [
        'schema_version' => 1,
        'fusionability' => 'blocked',
        'blocking_reasons' => ['Motif bloquant historique.'],
        'explanations' => [
            'Explication historique conservée.',
            'E-mails : 15 points retenus sur 15 bruts (plafond de 15 non atteint).',
            'Téléphones : 8 points retenus sur 8 bruts (plafond de 8 non atteint).',
            '2 signal(aux) ignoré(s) pour éviter un double comptage ou faute de configuration.',
            'Les identifiants légaux seuls ne suffisent pas à qualifier un doublon certain.',
        ],
        'contributions' => [
            [
                'family' => 'legal_identifier',
                'raw_score' => 40,
                'score' => 40,
                'cap' => 60,
                'included_signal_codes' => ['legal_identifier.siren.same'],
                'ignored_signal_codes' => ['legal_identifier.vat_number.same'],
                'explanation' => 'Contribution historique des identifiants légaux.',
            ],
            [
                'family' => 'email',
                'raw_score' => 15,
                'score' => 15,
                'cap' => 15,
                'included_signal_codes' => ['email.same'],
                'ignored_signal_codes' => [],
                'explanation' => 'E-mails : 15 points retenus sur 15 bruts (plafond de 15 non atteint).',
            ],
            [
                'family' => 'phone',
                'raw_score' => 8,
                'score' => 8,
                'cap' => 8,
                'included_signal_codes' => ['phone.same'],
                'ignored_signal_codes' => ['phone.same'],
                'explanation' => 'Téléphones : 8 points retenus sur 8 bruts (plafond de 8 non atteint).',
            ],
        ],
        'retained_signals' => [
            [
                'code' => 'legal_identifier.siren.same',
                'category' => 'legal_identifier',
                'description' => 'Signal historique SIREN identique.',
                'strength' => 'strong',
                'left' => $left,
                'right' => $right,
                'values' => [[
                    'field' => 'siren',
                    'left_original' => '111111111',
                    'left_normalized' => '111111111',
                    'right_original' => '111111111',
                    'right_normalized' => '111111111',
                ]],
            ],
            [
                'code' => 'email.same',
                'category' => 'email',
                'description' => 'Signal historique e-mail identique.',
                'strength' => 'strong',
                'left' => $left,
                'right' => $right,
                'values' => [[
                    'field' => 'value',
                    'left_original' => 'contact.secret@example.test',
                    'left_normalized' => 'contact.secret@example.test',
                    'right_original' => 'contact.secret@example.test',
                    'right_normalized' => 'contact.secret@example.test',
                ]],
            ],
            [
                'code' => 'phone.same',
                'category' => 'phone',
                'description' => 'Signal historique téléphone identique.',
                'strength' => 'strong',
                'left' => $left,
                'right' => $right,
                'values' => [[
                    'field' => 'value',
                    'left_original' => '0600000000',
                    'left_normalized' => '0600000000',
                    'right_original' => '0600000000',
                    'right_normalized' => '0600000000',
                ]],
            ],
        ],
        'ignored_signals' => [
            [
                'code' => 'phone.same',
                'category' => 'phone',
                'description' => 'Signal historique téléphone ignoré.',
                'strength' => 'strong',
                'left' => $left,
                'right' => $right,
                'values' => [[
                    'field' => 'value',
                    'left_original' => '0611111111',
                    'left_normalized' => '0611111111',
                    'right_original' => '0611111111',
                    'right_normalized' => '0611111111',
                ]],
            ],
            [
                'code' => 'website.same',
                'category' => 'website',
                'description' => 'Signal historique site internet ignoré.',
                'strength' => 'moderate',
                'left' => $left,
                'right' => $right,
                'values' => [[
                    'field' => 'website',
                    'left_original' => 'https://ignore.test',
                    'left_normalized' => 'ignore.test',
                    'right_original' => 'https://ignore.test',
                    'right_normalized' => 'ignore.test',
                ]],
            ],
        ],
        'incompatibilities' => [[
            'code' => 'distinct_known_siren',
            'description' => 'Incompatibilité historique SIREN distincts.',
            'left' => $left,
            'right' => $right,
            'values' => [[
                'field' => 'siren',
                'left_original' => '111111111',
                'left_normalized' => '111111111',
                'right_original' => '222222222',
                'right_normalized' => '222222222',
            ]],
        ]],
    ];
}

it('autorise DIR et ADM à consulter la comparaison', function (): void {
    $first = duplicateDetailCompany('Entreprise Détail A');
    $second = duplicateDetailCompany('Entreprise Détail B');
    $candidate = duplicateDetailCandidate($first, $second);

    foreach ([duplicateDetailDirector(), duplicateDetailAdmin()] as $user) {
        $this->actingAs($user);

        expect(ViewClientDuplicatePage::canAccess())->toBeTrue();

        $this->get(ViewClientDuplicatePage::getUrl(['candidate' => $candidate->getKey()]))
            ->assertOk()
            ->assertSee('Entreprise Détail A')
            ->assertSee('Entreprise Détail B');

        Livewire::actingAs($user)
            ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
            ->assertSee('Comparaison de doublons');
    }
});

it('refuse SA, les permissions manquantes et un candidat inexistant', function (): void {
    $first = duplicateDetailCompany('Entreprise Accès A');
    $second = duplicateDetailCompany('Entreprise Accès B');
    $candidate = duplicateDetailCandidate($first, $second);

    $this->actingAs(duplicateDetailSuperAdmin());
    expect(ViewClientDuplicatePage::canAccess())->toBeFalse();
    $this->get(ViewClientDuplicatePage::getUrl(['candidate' => $candidate->getKey()]))->assertForbidden();

    $withoutDuplicates = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.clients.view',
        'clients.archives.view',
    );
    $this->actingAs($withoutDuplicates);
    $this->get(ViewClientDuplicatePage::getUrl(['candidate' => $candidate->getKey()]))->assertForbidden();
    Livewire::actingAs($withoutDuplicates)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertForbidden();

    $withoutClients = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
    );
    $this->actingAs($withoutClients);
    $this->get(ViewClientDuplicatePage::getUrl(['candidate' => $candidate->getKey()]))->assertForbidden();
    Livewire::actingAs($withoutClients)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertForbidden();

    $this->actingAs(duplicateDetailDirector());
    $this->get(ViewClientDuplicatePage::getUrl(['candidate' => 999999]))->assertNotFound();
});

it('prend en compte une révocation de permission pendant la session', function (): void {
    $first = duplicateDetailCompany('Entreprise Révocation A');
    $second = duplicateDetailCompany('Entreprise Révocation B');
    $candidate = duplicateDetailCandidate($first, $second);

    $user = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    $component = Livewire::actingAs($user)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Entreprise Révocation A');

    $user->revokePermissionTo('clients.clients.view');

    $component->call('$refresh')->assertForbidden();
});

it('refuse la comparaison d’un client archivé sans archives.view', function (): void {
    $archived = duplicateDetailCompany('Entreprise Archivée Protégée');
    $active = duplicateDetailCompany('Entreprise Active Protégée');
    $archived->archive();
    $candidate = duplicateDetailCandidate($archived, $active);

    $user = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    $this->actingAs($user);
    $this->get(ViewClientDuplicatePage::getUrl(['candidate' => $candidate->getKey()]))
        ->assertForbidden()
        ->assertDontSee('Entreprise Archivée Protégée');

    Livewire::actingAs($user)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertForbidden();
});

it('autorise la comparaison d’un client archivé avec archives.view', function (): void {
    $archived = duplicateDetailCompany('Entreprise Archivée Accessible');
    $active = duplicateDetailCompany('Entreprise Active Accessible');
    $archived->archive();
    $candidate = duplicateDetailCandidate($archived, $active);

    $this->actingAs(duplicateDetailDirector())
        ->get(ViewClientDuplicatePage::getUrl(['candidate' => $candidate->getKey()]))
        ->assertOk()
        ->assertSee('Entreprise Archivée Accessible')
        ->assertSee('Archivé');
});

it('affiche un état explicite pour un client fusionné', function (): void {
    $merged = duplicateDetailCompany('Entreprise Fusionnée Détail');
    $other = duplicateDetailCompany('Entreprise Autre Fusion Détail');
    $target = duplicateDetailCompany('Entreprise Cible Détail');
    $merged->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();
    $candidate = duplicateDetailCandidate($merged, $other);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Comparaison impossible')
        ->assertSee('fusionné')
        ->assertSee($target->reference)
        ->assertDontSee('Comparaison des champs');
});

it('compare les champs identiques, différents et manquants avec les valeurs originales', function (): void {
    $first = duplicateDetailCompany('ACME SARL', null, [
        'website' => 'https://acme.test',
    ]);
    $second = duplicateDetailCompany('acme sarl', null, [
        'trade_name' => 'Nom Commercial B',
    ]);
    $candidate = duplicateDetailCandidate($first, $second);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('ACME SARL')
        ->assertSee('acme sarl')
        ->assertSee('Identique')
        ->assertSee('Absent chez A')
        ->assertSee('Absent chez B')
        ->assertSee('Absent des deux côtés');
});

it('affiche les écarts lorsque les valeurs sont réellement différentes', function (): void {
    $first = duplicateDetailCompany('Alpha Détail');
    $second = duplicateDetailCompany('Beta Détail');
    $candidate = duplicateDetailCandidate($first, $second);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Alpha Détail')
        ->assertSee('Beta Détail')
        ->assertSee('Différent');
});

it('compare les établissements et leurs SIRET', function (): void {
    $first = duplicateDetailCompany('Entreprise Établissement A', '732829320');
    $second = duplicateDetailCompany('Entreprise Établissement B', '123456782');

    ClientEstablishment::factory()->for($first)->create([
        'name' => 'Siège A',
        'siret' => '73282932000074',
    ]);
    ClientEstablishment::factory()->for($second)->create([
        'name' => 'Siège B',
        'siret' => '12345678200010',
    ]);

    $candidate = duplicateDetailCandidate($first, $second);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Siège A')
        ->assertSee('Siège B')
        ->assertSee('73282932000074')
        ->assertSee('12345678200010')
        ->assertSee('SIRET des établissements');
});

it('masque les établissements archivés sans archives.view et les affiche avec', function (): void {
    $first = duplicateDetailCompany('Entreprise Établissement Archivé A');
    $second = duplicateDetailCompany('Entreprise Établissement Archivé B');
    $establishment = ClientEstablishment::factory()->for($first)->create([
        'name' => 'Établissement Archivé Détail',
    ]);
    $establishment->archive();
    $candidate = duplicateDetailCandidate($first, $second);

    $user = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    Livewire::actingAs($user)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertDontSee('Établissement Archivé Détail');

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Établissement Archivé Détail')
        ->assertSee('Archivé');
});

it('compare les adresses et leurs types', function (): void {
    $first = duplicateDetailCompany('Entreprise Adresse A');
    $second = duplicateDetailCompany('Entreprise Adresse B');
    $type = ClientAddressType::factory()->create(['name' => 'Facturation', 'is_active' => true]);

    foreach ([$first, $second] as $client) {
        $address = ClientAddress::factory()->create([
            'client_id' => $client->getKey(),
            'label' => 'Adresse de facturation',
            'line_1' => '1 rue du Doublon',
            'postal_code' => '75001',
            'city' => 'Paris',
            'country_code' => 'FR',
            'country' => 'France',
        ]);
        $address->typeAssignments()->create([
            'client_address_type_id' => $type->getKey(),
            'is_primary' => true,
        ]);
    }

    $candidate = duplicateDetailCandidate($first, $second);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Adresse de facturation')
        ->assertSee('Facturation')
        ->assertSee('1 rue du Doublon')
        ->assertSee('Identique');
});

it('ne restitue aucune donnée de contact sans clients.contacts.view', function (): void {
    $first = duplicateDetailCompany('Entreprise Contact Protégé A');
    $second = duplicateDetailCompany('Entreprise Contact Protégé B');
    $contact = ClientContact::factory()->for($first)->create([
        'first_name' => 'Camille',
        'last_name' => 'ContactSecret',
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professionnel',
        'value' => 'contact.secret@example.test',
        'is_primary' => true,
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'type' => 'mobile',
        'value' => '0600000000',
        'is_primary' => true,
    ]);
    $candidate = duplicateDetailCandidate($first, $second, ['reasons' => duplicateDetailReasons()]);

    $user = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    $component = Livewire::actingAs($user)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Entreprise Contact Protégé A')
        ->assertSee('Identique')
        ->assertSee('Signal historique SIREN identique.')
        ->assertSee('Signal historique site internet ignoré.')
        ->assertSee('Contribution historique des identifiants légaux.')
        ->assertSee('Statut : Ouvert')
        ->assertSee('Fusionabilité historique')
        ->assertDontSee('Score :')
        ->assertDontSee('Niveau :')
        ->assertDontSee('80,00 / 100')
        ->assertDontSee('Probable')
        ->assertSee('Les informations détaillées des contacts ne sont pas accessibles avec vos permissions actuelles.')
        ->assertDontSee('ContactSecret')
        ->assertDontSee('contact.secret@example.test')
        ->assertDontSee('0600000000')
        ->assertDontSee('0611111111')
        ->assertDontSee('Signal historique e-mail identique.')
        ->assertDontSee('Signal historique téléphone identique.')
        ->assertDontSee('Signal historique téléphone ignoré.')
        ->assertDontSee('email.same')
        ->assertDontSee('phone.same')
        ->assertDontSee('E-mails :')
        ->assertDontSee('Téléphones :')
        ->assertDontSee('signal(aux) ignoré(s)')
        ->assertDontSee('Signaux liés aux contacts masqués');

    $publicState = json_encode(get_object_vars($component->instance()), JSON_THROW_ON_ERROR);
    $viewData = json_encode($component->instance()->getViewData(), JSON_THROW_ON_ERROR);

    expect($publicState)->not->toContain('ContactSecret')
        ->and($publicState)->not->toContain('contact.secret@example.test')
        ->and($publicState)->not->toContain('0600000000')
        ->and($publicState)->not->toContain('email.same')
        ->and($publicState)->not->toContain('phone.same')
        ->and($viewData)->not->toContain('ContactSecret')
        ->and($viewData)->not->toContain('contact.secret@example.test')
        ->and($viewData)->not->toContain('0600000000')
        ->and($viewData)->not->toContain('0611111111')
        ->and($viewData)->not->toContain('email.same')
        ->and($viewData)->not->toContain('phone.same')
        ->and($viewData)->not->toContain('E-mails :')
        ->and($viewData)->not->toContain('Téléphones :')
        ->and($viewData)->not->toContain('signal(aux) ignoré(s)')
        ->and($viewData)->not->toContain('80,00 / 100')
        ->and($viewData)->not->toContain('Probable')
        ->and($candidate->fresh()->reasons)->toEqual(duplicateDetailReasons());
});

it('affiche les contacts avec clients.contacts.view', function (): void {
    $first = duplicateDetailCompany('Entreprise Contact Visible A');
    $second = duplicateDetailCompany('Entreprise Contact Visible B');
    $contact = ClientContact::factory()->for($first)->create([
        'first_name' => 'Camille',
        'last_name' => 'ContactVisible',
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professionnel',
        'value' => 'contact.visible@example.test',
        'is_primary' => true,
    ]);
    $candidate = duplicateDetailCandidate($first, $second, ['reasons' => duplicateDetailReasons()]);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Score : 80,00 / 100')
        ->assertSee('Niveau : Probable')
        ->assertSee('ContactVisible')
        ->assertSee('contact.visible@example.test')
        ->assertSee('Signal historique e-mail identique.')
        ->assertSee('Signal historique téléphone identique.')
        ->assertSee('Signal historique téléphone ignoré.')
        ->assertSee('contact.secret@example.test')
        ->assertSee('email.same')
        ->assertSee('phone.same')
        ->assertSee('E-mails :')
        ->assertSee('Téléphones :')
        ->assertSee('2 signal(aux) ignoré(s)');
});

it('masque le score et le niveau sans contacts.view et les conserve avec', function (): void {
    $first = duplicateDetailCompany('Entreprise Score Masqué A');
    $second = duplicateDetailCompany('Entreprise Score Masqué B');
    $candidate = duplicateDetailCandidate($first, $second, [
        'score' => 90,
        'level' => 'certain',
    ]);

    $user = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    Livewire::actingAs($user)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertDontSee('Score :')
        ->assertDontSee('Niveau :')
        ->assertDontSee('90,00 / 100')
        ->assertDontSee('Certain')
        ->assertSee('Statut : Ouvert')
        ->assertSee('Fusionabilité historique');

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Score : 90,00 / 100')
        ->assertSee('Niveau : Certain');
});

it('affiche les raisons historiques complètes sans les recalculer', function (): void {
    $first = duplicateDetailCompany('Entreprise Historique A', '732829320');
    $second = duplicateDetailCompany('Entreprise Historique B', '123456782');
    $candidate = duplicateDetailCandidate($first, $second, ['reasons' => duplicateDetailReasons()]);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Signal historique SIREN identique.')
        ->assertSee('Signal historique e-mail identique.')
        ->assertSee('Signal historique téléphone identique.')
        ->assertSee('Signal historique téléphone ignoré.')
        ->assertSee('Signal historique site internet ignoré.')
        ->assertSee('Contribution historique des identifiants légaux.')
        ->assertSee('E-mails :')
        ->assertSee('Téléphones :')
        ->assertSee('email.same')
        ->assertSee('phone.same')
        ->assertSee('2 signal(aux) ignoré(s)')
        ->assertSee('Motif bloquant historique.')
        ->assertSee('Incompatibilité historique SIREN distincts.')
        ->assertSee('Explication historique conservée.')
        ->assertSee('Les identifiants légaux seuls ne suffisent pas')
        ->assertSee('111111111')
        ->assertSee('732829320')
        ->assertSee('123456782');
});

it('gère les historiques indisponibles, inconnus ou invalides', function (): void {
    $first = duplicateDetailCompany('Entreprise Historique Indisponible A');
    $second = duplicateDetailCompany('Entreprise Historique Indisponible B');

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, [
            'candidate' => duplicateDetailCandidate($first, $second, ['reasons' => null])->getKey(),
        ])
        ->assertSee('L’historique de détection est indisponible');

    $firstBis = duplicateDetailCompany('Entreprise Version Inconnue A');
    $secondBis = duplicateDetailCompany('Entreprise Version Inconnue B');

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, [
            'candidate' => duplicateDetailCandidate($firstBis, $secondBis, ['reasons' => ['schema_version' => 99]])->getKey(),
        ])
        ->assertSee('Le format de l’historique de détection n’est pas pris en charge');

    $firstTer = duplicateDetailCompany('Entreprise Structure Invalide A');
    $secondTer = duplicateDetailCompany('Entreprise Structure Invalide B');
    $candidate = duplicateDetailCandidate($firstTer, $secondTer);
    DB::table('client_duplicate_candidates')
        ->where('id', $candidate->getKey())
        ->update(['reasons' => '{not-json']);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('L’historique de détection est indisponible');

    $firstQuater = duplicateDetailCompany('Entreprise Structure Invalide C');
    $secondQuater = duplicateDetailCompany('Entreprise Structure Invalide D');
    $candidateInvalide = duplicateDetailCandidate($firstQuater, $secondQuater);
    DB::table('client_duplicate_candidates')
        ->where('id', $candidateInvalide->getKey())
        ->update(['reasons' => '"invalide"']);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidateInvalide->getKey()])
        ->assertSee('Les données historiques de détection sont invalides.');
});

it('affiche un score nul, un niveau invalide et un candidat rejeté sans erreur', function (): void {
    $first = duplicateDetailCompany('Entreprise Métadonnées A');
    $second = duplicateDetailCompany('Entreprise Métadonnées B');
    $candidate = duplicateDetailCandidate($first, $second, [
        'score' => null,
        'level' => 'inconnu',
        'status' => ClientDuplicateCandidateStatus::Dismissed,
    ]);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Score : —')
        ->assertSee('Niveau : Inconnu')
        ->assertSee('Statut : Rejeté');
});

it('affiche une fiche sans détails sans erreur', function (): void {
    $first = Client::factory()->create(['type' => 'company']);
    $second = duplicateDetailCompany('Entreprise Détails Complets');
    $candidate = duplicateDetailCandidate($first, $second);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee($first->reference)
        ->assertSee('Entreprise Détails Complets');
});

it('ne modifie ni les clients, ni leurs enfants, ni le candidat', function (): void {
    $first = duplicateDetailCompany('Entreprise Lecture Seule A', '732829320');
    $second = duplicateDetailCompany('Entreprise Lecture Seule B', '123456782');
    $establishment = ClientEstablishment::factory()->for($first)->create([
        'name' => 'Établissement Lecture Seule',
        'siret' => '73282932000074',
    ]);
    $address = ClientAddress::factory()->create([
        'client_id' => $first->getKey(),
        'line_1' => '1 rue de la Lecture',
    ]);
    $contact = ClientContact::factory()->for($first)->create([
        'first_name' => 'Lecture',
        'last_name' => 'Seule',
    ]);
    $method = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professionnel',
        'value' => 'lecture.seule@example.test',
        'is_primary' => true,
    ]);
    $candidate = duplicateDetailCandidate($first, $second, ['reasons' => duplicateDetailReasons()]);

    $firstSnapshot = $first->fresh()->getAttributes();
    $secondSnapshot = $second->fresh()->getAttributes();
    $establishmentSnapshot = $establishment->fresh()->getAttributes();
    $addressSnapshot = $address->fresh()->getAttributes();
    $contactSnapshot = $contact->fresh()->getAttributes();
    $methodSnapshot = $method->fresh()->getAttributes();
    $candidateSnapshot = $candidate->fresh()->getAttributes();

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()]);

    expect($first->fresh()->getAttributes())->toEqual($firstSnapshot)
        ->and($second->fresh()->getAttributes())->toEqual($secondSnapshot)
        ->and($establishment->fresh()->getAttributes())->toEqual($establishmentSnapshot)
        ->and($address->fresh()->getAttributes())->toEqual($addressSnapshot)
        ->and($contact->fresh()->getAttributes())->toEqual($contactSnapshot)
        ->and($method->fresh()->getAttributes())->toEqual($methodSnapshot)
        ->and($candidate->fresh()->getAttributes())->toEqual($candidateSnapshot);
});

it('expose une action de comparaison depuis la liste des doublons', function (): void {
    $first = duplicateDetailCompany('Entreprise Lien Liste A');
    $second = duplicateDetailCompany('Entreprise Lien Liste B');
    $candidate = duplicateDetailCandidate($first, $second);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertTableActionHasUrl(
            'compare',
            ViewClientDuplicatePage::getUrl(['candidate' => $candidate->getKey()]),
            $candidate,
        );
});

it('rejette une proposition depuis la page de détail', function (): void {
    $first = duplicateDetailCompany('Entreprise Rejet Détail A');
    $second = duplicateDetailCompany('Entreprise Rejet Détail B');
    $candidate = duplicateDetailCandidate($first, $second, ['reasons' => duplicateDetailReasons()]);
    $actor = duplicateDetailDirector();
    $score = $candidate->score;
    $level = $candidate->level;
    $reasons = $candidate->reasons;
    $detectedAt = $candidate->detected_at;
    $clientId = $candidate->client_id;
    $candidateClientId = $candidate->candidate_client_id;
    $firstSnapshot = $first->fresh()->getAttributes();
    $secondSnapshot = $second->fresh()->getAttributes();

    $component = Livewire::actingAs($actor)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()]);

    $component
        ->assertActionVisible('dismissCandidate')
        ->mountAction('dismissCandidate')
        ->assertMountedActionModalSee('Rejeter cette proposition de doublon ?')
        ->callMountedAction()
        ->assertNotified('Proposition rejetée')
        ->assertActionHidden('dismissCandidate')
        ->assertSee('Statut : Rejeté')
        ->assertSee('Comparaison de doublons');

    $candidate->refresh();

    expect($candidate->status)->toBe(ClientDuplicateCandidateStatus::Dismissed)
        ->and($candidate->reviewed_by_user_id)->toBe($actor->id)
        ->and($candidate->reviewed_at)->not->toBeNull()
        ->and($candidate->score)->toBe($score)
        ->and($candidate->level)->toBe($level)
        ->and($candidate->reasons)->toEqual($reasons)
        ->and($candidate->detected_at->equalTo($detectedAt))->toBeTrue()
        ->and($candidate->client_id)->toBe($clientId)
        ->and($candidate->candidate_client_id)->toBe($candidateClientId)
        ->and($first->fresh()->getAttributes())->toEqual($firstSnapshot)
        ->and($second->fresh()->getAttributes())->toEqual($secondSnapshot)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

it('masque et refuse le rejet depuis le détail sans clients.doublons.dismiss', function (): void {
    $first = duplicateDetailCompany('Entreprise Rejet Protégé A');
    $second = duplicateDetailCompany('Entreprise Rejet Protégé B');
    $candidate = duplicateDetailCandidate($first, $second);

    $component = Livewire::actingAs(duplicateDetailAdmin())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertActionHidden('dismissCandidate');

    $component
        ->mountAction('dismissCandidate')
        ->callMountedAction();

    expect($candidate->fresh()->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($candidate->fresh()->reviewed_by_user_id)->toBeNull()
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(0);
});

it('masque le rejet sur une proposition déjà rejetée depuis le détail', function (): void {
    $first = duplicateDetailCompany('Entreprise Rejet Déjà A');
    $second = duplicateDetailCompany('Entreprise Rejet Déjà B');
    $candidate = duplicateDetailCandidate($first, $second);
    $actor = duplicateDetailDirector();

    app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate);
    $candidate->refresh();

    Livewire::actingAs($actor)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertActionHidden('dismissCandidate')
        ->mountAction('dismissCandidate')
        ->callMountedAction();

    expect(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

it('masque le rejet sur un statut incompatible depuis le détail', function (): void {
    $first = duplicateDetailCompany('Entreprise Rejet Incompatible A');
    $second = duplicateDetailCompany('Entreprise Rejet Incompatible B');
    $candidate = duplicateDetailCandidate($first, $second);

    DB::table('client_duplicate_candidates')
        ->where('id', $candidate->getKey())
        ->update(['status' => 'incompatible']);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertActionHidden('dismissCandidate')
        ->assertSee('Statut : Inconnu');

    expect($candidate->fresh()->getRawOriginal('status'))->toBe('incompatible')
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(0);
});

it('conserve le rejet sans exposer le score ou le niveau sans contacts.view', function (): void {
    $first = duplicateDetailCompany('Entreprise Rejet Confidentiel A');
    $second = duplicateDetailCompany('Entreprise Rejet Confidentiel B');
    $candidate = duplicateDetailCandidate($first, $second, [
        'score' => 90,
        'level' => 'certain',
    ]);

    $user = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
        'clients.doublons.dismiss',
    );

    Livewire::actingAs($user)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertActionVisible('dismissCandidate')
        ->assertSee('Rejeter cette proposition')
        ->assertDontSee('Score :')
        ->assertDontSee('Niveau :')
        ->assertDontSee('90,00 / 100')
        ->assertDontSee('Certain');
});

it('filtre les valeurs de contact dans les champs historiques libres sans contacts.view', function (): void {
    $first = duplicateDetailCompany('Entreprise Champs Libres A');
    $second = duplicateDetailCompany('Entreprise Champs Libres B');
    $contact = ClientContact::factory()->for($first)->create([
        'first_name' => 'Camille',
        'last_name' => 'ChampsLibres',
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professionnel',
        'value' => 'champs.libres@example.test',
        'is_primary' => true,
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'type' => 'mobile',
        'value' => '0600000000',
        'is_primary' => true,
    ]);

    $reasons = duplicateDetailReasons();
    $reasons['blocking_reasons'] = [
        'E-mail champs.libres@example.test en conflit.',
        'Téléphone 0600000000 en conflit.',
        'Exercice 2024 conservé.',
    ];
    $reasons['incompatibilities'][0]['description'] = 'Description champs.libres@example.test à vérifier.';
    $reasons['incompatibilities'][0]['values'][0]['left_original'] = '0600000000';
    $reasons['incompatibilities'][] = ['code' => 'incompatibilite_incomplete'];
    $reasons['contributions'][] = ['family' => 'contribution_incomplete'];

    $candidate = duplicateDetailCandidate($first, $second, ['reasons' => $reasons]);

    $user = duplicateDetailUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    $component = Livewire::actingAs($user)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Exercice 2024 conservé.')
        ->assertSee('[information masquée]')
        ->assertDontSee('champs.libres@example.test')
        ->assertDontSee('0600000000');

    $publicState = json_encode(get_object_vars($component->instance()), JSON_THROW_ON_ERROR);
    $viewDataArray = $component->instance()->getViewData();
    $viewData = json_encode($viewDataArray, JSON_THROW_ON_ERROR);

    expect($publicState)->not->toContain('champs.libres@example.test')
        ->and($publicState)->not->toContain('0600000000')
        ->and($viewData)->not->toContain('champs.libres@example.test')
        ->and($viewData)->not->toContain('0600000000')
        ->and($viewDataArray['reasons']['blocking_reasons'])->toContain('Exercice 2024 conservé.')
        ->and($candidate->fresh()->reasons)->toEqual($reasons);
});

it('conserve les champs historiques libres avec clients.contacts.view', function (): void {
    $first = duplicateDetailCompany('Entreprise Champs Libres Visibles A');
    $second = duplicateDetailCompany('Entreprise Champs Libres Visibles B');
    $contact = ClientContact::factory()->for($first)->create([
        'first_name' => 'Camille',
        'last_name' => 'ChampsLibresVisibles',
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professionnel',
        'value' => 'champs.visibles@example.test',
        'is_primary' => true,
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'type' => 'mobile',
        'value' => '0611111111',
        'is_primary' => true,
    ]);

    $reasons = duplicateDetailReasons();
    $reasons['blocking_reasons'] = [
        'E-mail champs.visibles@example.test en conflit.',
        'Téléphone 0611111111 en conflit.',
        'Exercice 2024 conservé.',
    ];
    $reasons['incompatibilities'][0]['description'] = 'Description champs.visibles@example.test à vérifier.';
    $reasons['incompatibilities'][0]['values'][0]['left_original'] = '0611111111';

    $candidate = duplicateDetailCandidate($first, $second, ['reasons' => $reasons]);

    Livewire::actingAs(duplicateDetailDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('champs.visibles@example.test')
        ->assertSee('0611111111')
        ->assertSee('Exercice 2024 conservé.')
        ->assertDontSee('[information masquée]');
});
