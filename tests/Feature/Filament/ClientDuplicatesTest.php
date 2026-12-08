<?php

use App\Domains\Clients\Actions\DismissClientDuplicateCandidate;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Filament\Pages\ClientDuplicatesPage;
use App\Filament\Pages\ViewClientDuplicatePage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientDuplicatesUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_values($permissions));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientDuplicatesDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientDuplicatesAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientDuplicatesSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('SA');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientDuplicatesCompany(string $legalName, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
    ], $overrides));

    return $client;
}

function clientDuplicatesIndividual(string $firstName, string $lastName): Client
{
    $client = Client::factory()->create(['type' => 'individual']);
    $client->individualDetails()->create([
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);

    return $client;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function clientDuplicatesCandidate(Client $first, Client $second, array $overrides = []): ClientDuplicateCandidate
{
    return ClientDuplicateCandidate::create([
        'client_id' => min((int) $first->getKey(), (int) $second->getKey()),
        'candidate_client_id' => max((int) $first->getKey(), (int) $second->getKey()),
        'level' => $overrides['level'] ?? ClientDuplicateLevel::Probable->value,
        'score' => array_key_exists('score', $overrides) ? $overrides['score'] : 80,
        'reasons' => array_key_exists('reasons', $overrides)
            ? $overrides['reasons']
            : [
                'schema_version' => 1,
                'fusionability' => ClientDuplicateFusionability::EligibleForReview->value,
            ],
        'status' => $overrides['status'] ?? ClientDuplicateCandidateStatus::Open,
        'detected_at' => $overrides['detected_at'] ?? now(),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{first: Client, second: Client, candidate: ClientDuplicateCandidate}
 */
function clientDuplicatesPair(string $suffix, array $overrides = []): array
{
    $first = clientDuplicatesCompany('Alpha '.$suffix);
    $second = clientDuplicatesCompany('Beta '.$suffix);

    return [
        'first' => $first,
        'second' => $second,
        'candidate' => clientDuplicatesCandidate($first, $second, $overrides),
    ];
}

it('autorise DIR et ADM à consulter la page et la liste', function (): void {
    $pair = clientDuplicatesPair('Accès');

    foreach ([clientDuplicatesDirector(), clientDuplicatesAdmin()] as $user) {
        $this->actingAs($user);

        expect(ClientDuplicatesPage::canAccess())->toBeTrue();

        $this->get(ClientDuplicatesPage::getUrl())->assertOk();

        Livewire::actingAs($user)
            ->test(ClientDuplicatesPage::class)
            ->assertCanSeeTableRecords([$pair['candidate']]);
    }
});

it('refuse SA qui ne possède aucune permission clients', function (): void {
    $this->actingAs(clientDuplicatesSuperAdmin());

    expect(ClientDuplicatesPage::canAccess())->toBeFalse();
    $this->get(ClientDuplicatesPage::getUrl())->assertForbidden();
});

it('refuse un utilisateur sans clients.doublons.view', function (): void {
    $user = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.clients.view',
        'clients.archives.view',
    );

    $this->actingAs($user);

    expect(ClientDuplicatesPage::canAccess())->toBeFalse();
    $this->get(ClientDuplicatesPage::getUrl())->assertForbidden();
    Livewire::actingAs($user)->test(ClientDuplicatesPage::class)->assertForbidden();
});

it('refuse un utilisateur sans clients.clients.view', function (): void {
    $user = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
    );

    $this->actingAs($user);

    expect(ClientDuplicatesPage::canAccess())->toBeFalse();
    $this->get(ClientDuplicatesPage::getUrl())->assertForbidden();
    Livewire::actingAs($user)->test(ClientDuplicatesPage::class)->assertForbidden();
});

it('prend en compte une révocation de permission pendant la session', function (): void {
    $pair = clientDuplicatesPair('Révocation');
    $user = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    $component = Livewire::actingAs($user)
        ->test(ClientDuplicatesPage::class)
        ->assertCanSeeTableRecords([$pair['candidate']]);

    $user->revokePermissionTo('clients.doublons.view');

    $component->set('tableSearch', 'révocation')->assertForbidden();
});

it('affiche les candidats ouverts par défaut et exclut les rejetés', function (): void {
    $open = clientDuplicatesPair('ouverts');
    $dismissed = clientDuplicatesPair('rejetés', [
        'status' => ClientDuplicateCandidateStatus::Dismissed,
    ]);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertCanSeeTableRecords([$open['candidate']])
        ->assertCanNotSeeTableRecords([$dismissed['candidate']])
        ->assertSee($open['candidate']->detected_at->format('d/m/Y H:i'));
});

it('filtre les candidats rejetés et tous les statuts', function (): void {
    $open = clientDuplicatesPair('ouverts filtre');
    $dismissed = clientDuplicatesPair('rejetés filtre', [
        'status' => ClientDuplicateCandidateStatus::Dismissed,
    ]);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->filterTable('status', ClientDuplicateCandidateStatus::Dismissed->value)
        ->assertCanSeeTableRecords([$dismissed['candidate']])
        ->assertCanNotSeeTableRecords([$open['candidate']]);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->filterTable('status', 'all')
        ->assertCanSeeTableRecords([$open['candidate'], $dismissed['candidate']]);
});

it('filtre par niveau', function (): void {
    $weak = clientDuplicatesPair('faible', ['level' => ClientDuplicateLevel::Weak->value]);
    $certain = clientDuplicatesPair('certain', ['level' => ClientDuplicateLevel::Certain->value]);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->filterTable('level', ClientDuplicateLevel::Weak->value)
        ->assertCanSeeTableRecords([$weak['candidate']])
        ->assertCanNotSeeTableRecords([$certain['candidate']]);
});

it('trie par score décroissant avec les scores nuls en dernier', function (): void {
    $low = clientDuplicatesPair('score faible', ['score' => 40]);
    $high = clientDuplicatesPair('score élevé', ['score' => 90]);
    $withoutScore = clientDuplicatesPair('sans score', ['score' => null]);

    $component = Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertCanSeeTableRecords([$high['candidate'], $low['candidate'], $withoutScore['candidate']], true)
        ->assertTableColumnExists('score')
        ->assertTableColumnExists('level');

    $component->assertTableColumnStateSet('score', '—', $withoutScore['candidate'])
        ->assertTableColumnStateSet('score', '90,00 / 100', $high['candidate']);
});

it('masque le score, le niveau et le filtre de niveau sans clients.contacts.view', function (): void {
    $olderHigh = clientDuplicatesPair('sans contacts haut', [
        'score' => 90,
        'level' => 'certain',
        'detected_at' => now()->subDay(),
    ]);
    $newerLow = clientDuplicatesPair('sans contacts bas', [
        'score' => 40,
        'level' => 'weak',
        'detected_at' => now(),
    ]);

    $user = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    $component = Livewire::actingAs($user)
        ->test(ClientDuplicatesPage::class)
        ->assertTableColumnDoesNotExist('score')
        ->assertTableColumnDoesNotExist('level')
        ->assertCanSeeTableRecords([$newerLow['candidate'], $olderHigh['candidate']], true)
        ->assertDontSee('90,00 / 100');

    expect($component->instance()->getTable()->getFilter('level'))->toBeNull()
        ->and($olderHigh['candidate']->fresh()->score)->toBe('90.0000')
        ->and($newerLow['candidate']->fresh()->level)->toBe('weak');
});

it('trie par date décroissante en cas d’égalité de score', function (): void {
    $older = clientDuplicatesPair('date ancienne', [
        'score' => 75,
        'detected_at' => now()->subDay(),
    ]);
    $newer = clientDuplicatesPair('date récente', [
        'score' => 75,
        'detected_at' => now(),
    ]);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertCanSeeTableRecords([$newer['candidate'], $older['candidate']], true);
});

it('recherche un candidat par référence client', function (): void {
    $target = clientDuplicatesPair('référence cible');
    $other = clientDuplicatesPair('référence autre');

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->searchTable($target['first']->reference)
        ->assertCanSeeTableRecords([$target['candidate']])
        ->assertCanNotSeeTableRecords([$other['candidate']]);
});

it('recherche un candidat par raison sociale et nom commercial', function (): void {
    $target = clientDuplicatesPair('raison sociale cible');
    $target['first']->companyDetails()->update(['trade_name' => 'CommerceUnique']);
    $other = clientDuplicatesPair('raison sociale autre');

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->searchTable('raison sociale cible')
        ->assertCanSeeTableRecords([$target['candidate']])
        ->assertCanNotSeeTableRecords([$other['candidate']]);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->searchTable('CommerceUnique')
        ->assertCanSeeTableRecords([$target['candidate']])
        ->assertCanNotSeeTableRecords([$other['candidate']]);
});

it('recherche un candidat par identité d’un particulier', function (): void {
    $individual = clientDuplicatesIndividual('Camille', 'IdentiteUnique');
    $company = clientDuplicatesCompany('Entreprise Recherche Particulier');
    $target = clientDuplicatesCandidate($individual, $company);

    $other = clientDuplicatesPair('particulier autre');

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->searchTable('IdentiteUnique')
        ->assertCanSeeTableRecords([$target])
        ->assertCanNotSeeTableRecords([$other['candidate']]);
});

it('masque les candidats archivés sans permission et retire le filtre archives', function (): void {
    $archivedClient = clientDuplicatesCompany('Client Archivé Liste');
    $activeClient = clientDuplicatesCompany('Client Actif Liste');
    $archivedClient->archive();
    $archivedCandidate = clientDuplicatesCandidate($archivedClient, $activeClient);

    $viewer = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    $component = Livewire::actingAs($viewer)
        ->test(ClientDuplicatesPage::class)
        ->assertCanNotSeeTableRecords([$archivedCandidate]);

    expect($component->instance()->getTable()->getFilter('archive_scope'))->toBeNull();
});

it('affiche et filtre les candidats archivés avec clients.archives.view', function (): void {
    $archivedClient = clientDuplicatesCompany('Client Archivé Filtrable');
    $activeClient = clientDuplicatesCompany('Client Actif Filtrable');
    $archivedClient->archive();
    $archivedCandidate = clientDuplicatesCandidate($archivedClient, $activeClient);
    $activePair = clientDuplicatesPair('actif filtre archives');

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->filterTable('archive_scope', 'with_archived')
        ->assertCanSeeTableRecords([$archivedCandidate])
        ->assertCanNotSeeTableRecords([$activePair['candidate']])
        ->assertSee('Client A archivé');

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->filterTable('archive_scope', 'all')
        ->assertCanSeeTableRecords([$archivedCandidate, $activePair['candidate']]);
});

it('recherche un client archivé lorsque l’utilisateur possède archives.view', function (): void {
    $archivedClient = clientDuplicatesCompany('Client Archivé Recherche Unique');
    $activeClient = clientDuplicatesCompany('Client Actif Recherche');
    $archivedClient->archive();
    $candidate = clientDuplicatesCandidate($archivedClient, $activeClient);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->filterTable('archive_scope', 'all')
        ->searchTable('Archivé Recherche Unique')
        ->assertCanSeeTableRecords([$candidate]);
});

it('affiche un client fusionné et la référence de sa cible', function (): void {
    $mergedClient = clientDuplicatesCompany('Client Fusionné Liste');
    $otherClient = clientDuplicatesCompany('Client Autre Fusion');
    $target = clientDuplicatesCompany('Client Cible Fusion');
    $mergedClient->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();
    $candidate = clientDuplicatesCandidate($mergedClient, $otherClient);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertCanSeeTableRecords([$candidate])
        ->assertSee('fusionné')
        ->assertSee($target->reference);
});

it('affiche un état neutre pour des raisons absentes, malformées ou non évaluées', function (): void {
    $nullPair = clientDuplicatesPair('raisons nulles', ['reasons' => null]);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertCanSeeTableRecords([$nullPair['candidate']])
        ->assertSee('Indisponible');

    $malformedPair = clientDuplicatesPair('raisons malformées');
    DB::table('client_duplicate_candidates')
        ->where('id', $malformedPair['candidate']->getKey())
        ->update(['reasons' => '{not-json']);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertSee('Indisponible');

    $notEvaluatedPair = clientDuplicatesPair('raisons non évaluées', [
        'reasons' => [
            'schema_version' => 1,
            'fusionability' => ClientDuplicateFusionability::NotEvaluated->value,
        ],
    ]);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertSee('Non évaluée');
});

it('affiche un niveau inconnu sans erreur', function (): void {
    $pair = clientDuplicatesPair('niveau inconnu', ['level' => 'inconnu']);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertCanSeeTableRecords([$pair['candidate']])
        ->assertSee('Inconnu');
});

it('affiche un statut inconnu sans erreur', function (): void {
    $pair = clientDuplicatesPair('statut inconnu');
    DB::table('client_duplicate_candidates')
        ->where('id', $pair['candidate']->getKey())
        ->update(['status' => 'inconnu']);

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->filterTable('status', 'all')
        ->assertCanSeeTableRecords([$pair['candidate']])
        ->assertSee('Inconnu');
});

it('ne modifie ni les clients ni le candidat lors de la consultation', function (): void {
    $pair = clientDuplicatesCompany('Client Consultation');
    $second = clientDuplicatesCompany('Client Consultation Bis');
    $candidate = clientDuplicatesCandidate($pair, $second);

    $clientSnapshot = $pair->fresh()->getAttributes();
    $secondSnapshot = $second->fresh()->getAttributes();
    $candidateSnapshot = $candidate->fresh()->getAttributes();

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertCanSeeTableRecords([$candidate]);

    expect($pair->fresh()->getAttributes())->toEqual($clientSnapshot)
        ->and($second->fresh()->getAttributes())->toEqual($secondSnapshot)
        ->and($candidate->fresh()->getAttributes())->toEqual($candidateSnapshot);
});

it('rejette une proposition depuis la liste avec confirmation', function (): void {
    $pair = clientDuplicatesPair('rejet liste');
    $actor = clientDuplicatesDirector();
    $candidate = $pair['candidate'];
    $score = $candidate->score;
    $level = $candidate->level;
    $reasons = $candidate->reasons;
    $detectedAt = $candidate->detected_at;
    $clientId = $candidate->client_id;
    $candidateClientId = $candidate->candidate_client_id;
    $firstSnapshot = $pair['first']->fresh()->getAttributes();
    $secondSnapshot = $pair['second']->fresh()->getAttributes();

    $component = Livewire::actingAs($actor)->test(ClientDuplicatesPage::class);

    $component
        ->assertActionVisible(TestAction::make('dismiss')->table($candidate))
        ->mountAction(TestAction::make('dismiss')->table($candidate))
        ->assertMountedActionModalSee('Rejeter cette proposition de doublon ?')
        ->callMountedAction()
        ->assertNotified('Proposition rejetée')
        ->assertCanNotSeeTableRecords([$candidate]);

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
        ->and($pair['first']->fresh()->getAttributes())->toEqual($firstSnapshot)
        ->and($pair['second']->fresh()->getAttributes())->toEqual($secondSnapshot)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

it('masque et refuse le rejet sans clients.doublons.dismiss', function (): void {
    $pair = clientDuplicatesPair('rejet protégé');
    $candidate = $pair['candidate'];

    $component = Livewire::actingAs(clientDuplicatesAdmin())
        ->test(ClientDuplicatesPage::class)
        ->assertActionHidden(TestAction::make('dismiss')->table($candidate));

    $component
        ->mountAction(TestAction::make('dismiss')->table($candidate))
        ->callMountedAction();

    expect($candidate->fresh()->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($candidate->fresh()->reviewed_by_user_id)->toBeNull()
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(0);
});

it('masque le rejet sur une proposition déjà rejetée', function (): void {
    $pair = clientDuplicatesPair('rejet déjà fait');
    $actor = clientDuplicatesDirector();
    $candidate = $pair['candidate'];

    app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate);

    $candidate->refresh();

    Livewire::actingAs($actor)
        ->test(ClientDuplicatesPage::class)
        ->filterTable('status', 'all')
        ->assertActionHidden(TestAction::make('dismiss')->table($candidate))
        ->mountAction(TestAction::make('dismiss')->table($candidate))
        ->callMountedAction();

    expect(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

it('autorise le rejet d’une proposition avec un client fusionné sans modifier les clients', function (): void {
    $merged = clientDuplicatesCompany('Client Fusionné Rejet');
    $other = clientDuplicatesCompany('Client Autre Rejet');
    $target = clientDuplicatesCompany('Client Cible Rejet');
    $merged->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();
    $candidate = clientDuplicatesCandidate($merged, $other);
    $mergedSnapshot = $merged->fresh()->getAttributes();

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->assertActionVisible(TestAction::make('dismiss')->table($candidate))
        ->mountAction(TestAction::make('dismiss')->table($candidate))
        ->callMountedAction()
        ->assertNotified('Proposition rejetée');

    expect($candidate->fresh()->status)->toBe(ClientDuplicateCandidateStatus::Dismissed)
        ->and($merged->fresh()->getAttributes())->toEqual($mergedSnapshot)
        ->and($target->fresh()->merged_into_client_id)->toBeNull();
});

it('masque le rejet sur un statut inconnu', function (): void {
    $pair = clientDuplicatesPair('statut incompatible');
    $candidate = $pair['candidate'];

    DB::table('client_duplicate_candidates')
        ->where('id', $candidate->getKey())
        ->update(['status' => 'incompatible']);

    $candidate->refresh();

    Livewire::actingAs(clientDuplicatesDirector())
        ->test(ClientDuplicatesPage::class)
        ->filterTable('status', 'all')
        ->assertActionHidden(TestAction::make('dismiss')->table($candidate));

    expect($candidate->fresh()->getRawOriginal('status'))->toBe('incompatible')
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(0);
});

it('lance une détection depuis la liste et affiche les compteurs réels', function (): void {
    $first = clientDuplicatesCompany('Entreprise Détection Manuelle');
    $second = clientDuplicatesCompany('Entreprise Détection Manuelle');
    $actor = clientDuplicatesDirector();
    $firstSnapshot = $first->fresh()->getAttributes();
    $secondSnapshot = $second->fresh()->getAttributes();

    $component = Livewire::actingAs($actor)->test(ClientDuplicatesPage::class);

    expect(ClientDuplicateCandidate::count())->toBe(0);

    $component
        ->assertSee('Lancer une détection')
        ->assertActionVisible('detectDuplicates')
        ->mountAction('detectDuplicates')
        ->assertMountedActionModalSee('Lancer une détection de doublons ?')
        ->callMountedAction()
        ->assertNotified(
            Notification::make()
                ->title('Détection terminée')
                ->body('1 créée(s), 0 actualisée(s), 0 inchangée(s), 0 échec(s).')
                ->success(),
        );

    $candidate = ClientDuplicateCandidate::query()->sole();

    expect(ClientActivityLog::query()->where('action', 'duplicate_candidate.created')->count())->toBe(1)
        ->and($first->fresh()->getAttributes())->toEqual($firstSnapshot)
        ->and($second->fresh()->getAttributes())->toEqual($secondSnapshot);

    $component->assertCanSeeTableRecords([$candidate]);
});

it('ne duplique pas les propositions lors d’une double soumission', function (): void {
    $first = clientDuplicatesCompany('Entreprise Détection Double');
    $second = clientDuplicatesCompany('Entreprise Détection Double');
    $actor = clientDuplicatesDirector();

    $component = Livewire::actingAs($actor)->test(ClientDuplicatesPage::class);

    $component->mountAction('detectDuplicates')->callMountedAction();
    $component->mountAction('detectDuplicates')->callMountedAction()
        ->assertNotified(
            Notification::make()
                ->title('Détection terminée')
                ->body('0 créée(s), 0 actualisée(s), 1 inchangée(s), 0 échec(s).')
                ->success(),
        );

    expect(ClientDuplicateCandidate::query()->count())->toBe(1)
        ->and(ClientActivityLog::query()->where('action', 'duplicate_candidate.created')->count())->toBe(1)
        ->and(ClientActivityLog::query()->where('action', 'duplicate_candidate.refreshed')->count())->toBe(0);
});

it('masque et refuse la détection sans clients.doublons.detect', function (): void {
    $first = clientDuplicatesCompany('Entreprise Détection Protégée');
    $second = clientDuplicatesCompany('Entreprise Détection Protégée');
    $user = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
    );

    $component = Livewire::actingAs($user)
        ->test(ClientDuplicatesPage::class)
        ->assertDontSee('Lancer une détection')
        ->assertActionHidden('detectDuplicates');

    $component->mountAction('detectDuplicates')->callMountedAction();

    expect(ClientDuplicateCandidate::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('respecte le mode actif par défaut et n’inclut les archives qu’avec la permission', function (): void {
    $active = clientDuplicatesCompany('Entreprise Détection Archives');
    $archived = clientDuplicatesCompany('Entreprise Détection Archives');
    $archived->archive();
    $director = clientDuplicatesDirector();

    $component = Livewire::actingAs($director)->test(ClientDuplicatesPage::class);

    $component->mountAction('detectDuplicates')->callMountedAction();

    expect(ClientDuplicateCandidate::query()->count())->toBe(0);

    $component
        ->mountAction('detectDuplicates')
        ->fillForm(['include_archived' => true])
        ->callMountedAction();

    $candidate = ClientDuplicateCandidate::query()->sole();

    expect(in_array($archived->getKey(), [$candidate->client_id, $candidate->candidate_client_id], true))->toBeTrue();

    $withoutArchives = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
        'clients.doublons.detect',
    );

    $otherActive = clientDuplicatesCompany('Entreprise Détection Archives Protégée');
    $otherArchived = clientDuplicatesCompany('Entreprise Détection Archives Protégée');
    $otherArchived->archive();

    $otherComponent = Livewire::actingAs($withoutArchives)
        ->test(ClientDuplicatesPage::class)
        ->assertActionVisible('detectDuplicates')
        ->mountAction('detectDuplicates')
        ->assertMountedActionModalDontSee('Inclure les clients archivés');

    $otherComponent
        ->set('mountedActions.0.data.include_archived', true)
        ->callMountedAction();

    expect(ClientDuplicateCandidate::query()->where(function ($query) use ($otherArchived): void {
        $query->where('client_id', $otherArchived->getKey())
            ->orWhere('candidate_client_id', $otherArchived->getKey());
    })->count())->toBe(0);
});

it('conserve les propositions rejetées lors d’une nouvelle détection', function (): void {
    $first = clientDuplicatesCompany('Entreprise Détection Rejet');
    $second = clientDuplicatesCompany('Entreprise Détection Rejet');
    $actor = clientDuplicatesDirector();

    $component = Livewire::actingAs($actor)->test(ClientDuplicatesPage::class);

    $component->mountAction('detectDuplicates')->callMountedAction();

    $candidate = ClientDuplicateCandidate::query()->sole();
    $score = $candidate->score;
    $level = $candidate->level;
    $reasons = $candidate->reasons;

    app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate);
    $candidate->refresh();
    $reviewedAt = $candidate->reviewed_at;
    $reviewedBy = $candidate->reviewed_by_user_id;

    $component->mountAction('detectDuplicates')->callMountedAction();

    $candidate->refresh();

    expect($candidate->status)->toBe(ClientDuplicateCandidateStatus::Dismissed)
        ->and($candidate->reviewed_by_user_id)->toBe($reviewedBy)
        ->and($candidate->reviewed_at->equalTo($reviewedAt))->toBeTrue()
        ->and($candidate->score)->toBe($score)
        ->and($candidate->level)->toBe($level)
        ->and($candidate->reasons)->toEqual($reasons)
        ->and(ClientDuplicateCandidate::query()->count())->toBe(1);
});

it('ne restitue aucune donnée de contact lors d’une détection sans contacts.view', function (): void {
    $first = clientDuplicatesCompany('Entreprise Détection Contact');
    $second = clientDuplicatesCompany('Entreprise Détection Contact');
    $contact = ClientContact::factory()->for($first)->create([
        'first_name' => 'Camille',
        'last_name' => 'DetectionContact',
    ]);
    ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'type' => 'professionnel',
        'value' => 'detection.secret@example.test',
        'is_primary' => true,
    ]);

    $user = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
        'clients.doublons.detect',
    );

    $component = Livewire::actingAs($user)
        ->test(ClientDuplicatesPage::class)
        ->assertTableColumnDoesNotExist('score')
        ->assertTableColumnDoesNotExist('level')
        ->mountAction('detectDuplicates')
        ->callMountedAction()
        ->assertNotified(
            Notification::make()
                ->title('Détection terminée')
                ->body('1 créée(s), 0 actualisée(s), 0 inchangée(s), 0 échec(s).')
                ->success(),
        )
        ->assertDontSee('DetectionContact')
        ->assertDontSee('detection.secret@example.test');

    $publicState = json_encode(get_object_vars($component->instance()), JSON_THROW_ON_ERROR);

    expect($publicState)->not->toContain('DetectionContact')
        ->and($publicState)->not->toContain('detection.secret@example.test')
        ->and(ClientDuplicateCandidate::query()->count())->toBe(1);
});

it('refuse le rejet de la liste si clients.doublons.view est révoquée après le montage', function (): void {
    $pair = clientDuplicatesPair('rejet révocation doublons');
    $actor = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
        'clients.doublons.dismiss',
    );
    $candidate = $pair['candidate'];
    $firstSnapshot = $pair['first']->fresh()->getAttributes();

    $component = Livewire::actingAs($actor)->test(ClientDuplicatesPage::class);
    $component->mountAction(TestAction::make('dismiss')->table($candidate));

    $actor->revokePermissionTo('clients.doublons.view');

    $component->callMountedAction()->assertForbidden();

    expect($candidate->fresh()->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($candidate->fresh()->reviewed_by_user_id)->toBeNull()
        ->and($pair['first']->fresh()->getAttributes())->toEqual($firstSnapshot)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(0);
});

it('refuse le rejet de la liste si clients.clients.view est révoquée après le montage', function (): void {
    $pair = clientDuplicatesPair('rejet révocation clients');
    $actor = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
        'clients.doublons.dismiss',
    );
    $candidate = $pair['candidate'];
    $secondSnapshot = $pair['second']->fresh()->getAttributes();

    $component = Livewire::actingAs($actor)->test(ClientDuplicatesPage::class);
    $component->mountAction(TestAction::make('dismiss')->table($candidate));

    $actor->revokePermissionTo('clients.clients.view');

    $component->callMountedAction()->assertForbidden();

    expect($candidate->fresh()->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($pair['second']->fresh()->getAttributes())->toEqual($secondSnapshot)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(0);
});

it('refuse le rejet du détail si clients.clients.view est révoquée après le montage', function (): void {
    $first = clientDuplicatesCompany('Entreprise Rejet Révocation Détail A');
    $second = clientDuplicatesCompany('Entreprise Rejet Révocation Détail B');
    $candidate = clientDuplicatesCandidate($first, $second);
    $actor = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
        'clients.doublons.dismiss',
    );

    $component = Livewire::actingAs($actor)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()]);
    $component->mountAction('dismissCandidate');

    $actor->revokePermissionTo('clients.clients.view');

    $component->callMountedAction()->assertForbidden();

    expect($candidate->fresh()->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($candidate->fresh()->reviewed_by_user_id)->toBeNull()
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(0);
});

it('refuse la détection si clients.doublons.view est révoquée après le montage', function (): void {
    $first = clientDuplicatesCompany('Entreprise Détection Révocation Doublons');
    $second = clientDuplicatesCompany('Entreprise Détection Révocation Doublons');
    $actor = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
        'clients.doublons.detect',
    );

    $component = Livewire::actingAs($actor)->test(ClientDuplicatesPage::class);
    $component->mountAction('detectDuplicates');

    $actor->revokePermissionTo('clients.doublons.view');

    $component->callMountedAction()->assertForbidden();

    expect(ClientDuplicateCandidate::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse la détection si clients.clients.view est révoquée après le montage', function (): void {
    $first = clientDuplicatesCompany('Entreprise Détection Révocation Clients');
    $second = clientDuplicatesCompany('Entreprise Détection Révocation Clients');
    $actor = clientDuplicatesUser(
        'identity.admin_panel.access',
        'clients.doublons.view',
        'clients.clients.view',
        'clients.doublons.detect',
    );

    $component = Livewire::actingAs($actor)->test(ClientDuplicatesPage::class);
    $component->mountAction('detectDuplicates');

    $actor->revokePermissionTo('clients.clients.view');

    $component->callMountedAction()->assertForbidden();

    expect(ClientDuplicateCandidate::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});
