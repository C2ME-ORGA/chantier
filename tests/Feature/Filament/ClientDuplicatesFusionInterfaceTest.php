<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Models\ClientNote;
use App\Filament\Pages\ClientDuplicatesPage;
use App\Filament\Pages\ClientMergePage;
use App\Filament\Pages\ViewClientDuplicatePage;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function lot4InterfaceDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function lot4InterfaceMergeOnlyUser(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo([
        'identity.admin_panel.access',
        'clients.clients.view',
        'clients.clients.merge',
    ]);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function lot4InterfaceCompany(string $legalName): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

function lot4InterfaceCandidate(Client $first, Client $second): ClientDuplicateCandidate
{
    return ClientDuplicateCandidate::create([
        'client_id' => min((int) $first->getKey(), (int) $second->getKey()),
        'candidate_client_id' => max((int) $first->getKey(), (int) $second->getKey()),
        'level' => 'probable',
        'score' => 80,
        'reasons' => ['schema_version' => 1, 'fusionability' => 'eligible_for_review'],
        'status' => 'open',
        'detected_at' => now(),
    ]);
}

function lot4InterfacePreview(Client $target, Client $source, User $actor): mixed
{
    return Livewire::actingAs($actor)
        ->test(ClientMergePage::class, [
            'target' => $target->getKey(),
            'source' => $source->getKey(),
        ])
        ->call('preview');
}

it('présente la liste des doublons avec les composants C2ME et sans texte obsolète', function (): void {
    $first = lot4InterfaceCompany('Entreprise Liste Doublon A');
    $second = lot4InterfaceCompany('Entreprise Liste Doublon B');
    $candidate = lot4InterfaceCandidate($first, $second);
    $actor = lot4InterfaceDirector();

    Livewire::actingAs($actor)
        ->test(ClientDuplicatesPage::class)
        ->assertSee('Rapprochements à examiner')
        ->assertSee('Comment lire un rapprochement')
        ->assertSee($first->reference)
        ->assertSee('Entreprise Liste Doublon A')
        ->assertSee($second->reference)
        ->assertSee('Entreprise Liste Doublon B')
        ->assertSee('Comparer')
        ->assertSee('Rejeter')
        ->assertSee('c2me-page-header', false)
        ->assertSee('c2me-info-card', false)
        ->assertSee('c2me-status-badge', false)
        ->assertDontSee('Une comparaison détaillée sera disponible dans une étape ultérieure')
        ->assertDontSee('Fusionner');
});

it('affiche un état vide C2ME quand aucun candidat ne correspond au filtre', function (): void {
    $actor = lot4InterfaceDirector();

    Livewire::actingAs($actor)
        ->test(ClientDuplicatesPage::class)
        ->searchTable('aucun-doublon-possible-xyz')
        ->assertSee('Aucun doublon détecté')
        ->assertSee('c2me-empty-state', false);
});

it('présente les onglets de comparaison et transmet le choix explicite de la fiche conservée', function (): void {
    $first = lot4InterfaceCompany('Entreprise Choix A');
    $second = lot4InterfaceCompany('Entreprise Choix B');
    $candidate = lot4InterfaceCandidate($first, $second);
    $actor = lot4InterfaceDirector();

    $leftUrl = ClientMergePage::getUrl([
        'target' => (int) $first->getKey(),
        'source' => (int) $second->getKey(),
    ]);
    $rightUrl = ClientMergePage::getUrl([
        'target' => (int) $second->getKey(),
        'source' => (int) $first->getKey(),
    ]);

    $component = Livewire::actingAs($actor)
        ->test(ViewClientDuplicatePage::class, ['candidate' => $candidate->getKey()])
        ->assertSee('Comparaison de doublons')
        ->assertSee('Synthèse')
        ->assertSee('Comparaison détaillée')
        ->assertSee('Raisons de détection')
        ->assertSee('Fusion')
        ->assertSee('c2me-page-tabs', false)
        ->assertSee('Préparer la fusion')
        ->assertDontSee('Fusionner ces fiches')
        ->assertSee($leftUrl, false);

    $component
        ->set('activeTab', 'fusion')
        ->assertSet('activeTab', 'fusion')
        ->set('preservedSide', 'right')
        ->assertSet('preservedSide', 'right')
        ->assertSee($rightUrl, false)
        ->assertDontSee($leftUrl, false);
});

it('affiche les conséquences de la fusion et la suppression des valeurs source personnalisées', function (): void {
    $actor = lot4InterfaceDirector();
    $target = lot4InterfaceCompany('Entreprise avertissements');
    $source = lot4InterfaceCompany('Entreprise avertissements');
    $definition = ClientCustomFieldDefinition::factory()->text()->create(['label' => 'Code contrat']);
    $fieldKey = 'custom_field:'.$definition->getKey();

    ClientCustomFieldValue::factory()->forClient($target)->forDefinition($definition)->create(['value_text' => 'Valeur cible']);
    ClientCustomFieldValue::factory()->forClient($source)->forDefinition($definition)->create(['value_text' => 'Valeur source']);

    $preview = lot4InterfacePreview($target, $source, $actor);

    $preview
        ->assertSee('Informations générales')
        ->assertSee('Arbitrages de champs')
        ->assertSee('Éléments transférés')
        ->assertSee('Ce qui restera sur la fiche source')
        ->assertSee('Les documents restent rattachés à la fiche source archivée.')
        ->assertSee('Les conditions commerciales restent rattachées à la fiche source archivée.')
        ->assertSee('Les journaux d’activité historiques restent rattachés à la fiche source.')
        ->assertSee('Les détails d’entreprise ou de particulier de la fiche source ne sont pas supprimés.')
        ->assertSee('Le SIREN et le numéro de TVA restent sur la fiche source.')
        ->assertSee('Ces informations ne sont pas automatiquement transférées à la fiche cible.')
        ->assertSee('Conséquences de l’archivage')
        ->assertSee('Code contrat')
        ->assertSee('Un arbitrage est requis ; la ligne de valeur source sera supprimée après la fusion');

    $preview
        ->call('chooseField', $fieldKey, 'target')
        ->assertSee('La valeur cible est conservée ; la valeur source sera supprimée après la fusion.')
        ->call('openConfirmation')
        ->assertSet('step', 'confirm')
        ->assertSee('Récapitulatif de confirmation')
        ->assertSee('Décisions prises')
        ->assertSee('Relations transférées')
        ->assertSee('Éléments non transférés')
        ->assertSee('Ce qui restera sur la fiche source')
        ->assertSee('Code contrat')
        ->assertSee('la valeur cible est conservée et la valeur source sera supprimée après la fusion');
});

it('avertit explicitement lorsque des contacts ou notes masqués peuvent être transférés', function (): void {
    $actor = lot4InterfaceMergeOnlyUser();
    $target = lot4InterfaceCompany('Entreprise masquée');
    $source = lot4InterfaceCompany('Entreprise masquée');

    ClientContact::factory()->for($source)->create(['last_name' => 'ContactMasqué']);
    ClientNote::factory()->for($source)->create(['content' => 'Note masquée']);

    $warning = 'Certains contacts ou notes peuvent être transférés vers la fiche conservée. Leur contenu n’est pas consultable avec vos permissions actuelles.';

    lot4InterfacePreview($target, $source, $actor)
        ->assertSee($warning)
        ->assertSee('Les informations des contacts ne sont pas accessibles avec vos permissions actuelles.')
        ->assertDontSee('ContactMasqué')
        ->assertDontSee('Note masquée')
        ->call('openConfirmation')
        ->assertSet('step', 'confirm')
        ->assertSee($warning);
});

it('n’affiche pas l’avertissement de contacts masqués lorsque la permission existe', function (): void {
    $actor = lot4InterfaceDirector();
    $target = lot4InterfaceCompany('Entreprise visible');
    $source = lot4InterfaceCompany('Entreprise visible');

    ClientContact::factory()->for($source)->create(['last_name' => 'ContactVisible']);
    ClientNote::factory()->for($source)->create(['content' => 'Note visible']);

    lot4InterfacePreview($target, $source, $actor)
        ->assertDontSee('Certains contacts ou notes peuvent être transférés vers la fiche conservée. Leur contenu n’est pas consultable avec vos permissions actuelles.')
        ->assertSee('ContactVisible')
        ->assertSee('Note visible');
});

it('affiche les informations conservées sur la fiche source dans le résultat de fusion', function (): void {
    $actor = lot4InterfaceDirector();
    $target = lot4InterfaceCompany('Entreprise résultat');
    $source = lot4InterfaceCompany('Entreprise résultat');

    lot4InterfacePreview($target, $source, $actor)
        ->call('openConfirmation')
        ->assertSet('step', 'confirm')
        ->set('confirmationChecked', true)
        ->call('merge')
        ->assertSet('step', 'result')
        ->assertNotified('Fusion réalisée')
        ->assertSee('Fusion réalisée')
        ->assertSee('Fiche cible conservée')
        ->assertSee('Fiche source fusionnée')
        ->assertSee('Informations conservées sur la fiche source')
        ->assertSee('Les documents restent rattachés à la fiche source archivée.')
        ->assertSee('Les conditions commerciales restent rattachées à la fiche source archivée.')
        ->assertSee('Les journaux d’activité historiques restent rattachés à la fiche source.')
        ->assertSee('Consulter la fiche cible')
        ->assertSee('Consulter la fiche source')
        ->assertSee('Traçabilité')
        ->assertSee(ViewClientPage::getUrl(['client' => $target->getKey()]), false)
        ->assertSee(ViewClientPage::getUrl(['client' => $source->getKey()]), false);
});
