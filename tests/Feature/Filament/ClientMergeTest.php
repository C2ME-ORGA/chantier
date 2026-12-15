<?php

use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Models\ClientNote;
use App\Filament\Pages\ClientMergePage;
use App\Filament\Pages\ViewClientDuplicatePage;
use App\Filament\Pages\ViewClientPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientMergeDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientMergeAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientMergeSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('SA');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

function clientMergeUser(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(array_values($permissions));
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function clientMergeCompany(string $legalName, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
    ], $overrides));

    return $client;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function clientMergeCandidate(Client $first, Client $second, array $overrides = []): ClientDuplicateCandidate
{
    return ClientDuplicateCandidate::create([
        'client_id' => min((int) $first->getKey(), (int) $second->getKey()),
        'candidate_client_id' => max((int) $first->getKey(), (int) $second->getKey()),
        'level' => $overrides['level'] ?? 'probable',
        'score' => $overrides['score'] ?? 80,
        'reasons' => $overrides['reasons'] ?? ['schema_version' => 1, 'fusionability' => 'eligible_for_review'],
        'status' => $overrides['status'] ?? ClientDuplicateCandidateStatus::Open,
        'detected_at' => $overrides['detected_at'] ?? now(),
    ]);
}

function clientMergePage(Client $target, Client $source, ?User $actor = null): mixed
{
    return Livewire::actingAs($actor ?? clientMergeDirector())
        ->test(ClientMergePage::class, [
            'target' => $target->getKey(),
            'source' => $source->getKey(),
        ])
        ->call('preview');
}

function clientMergeConfirmButtonTag(string $html): string
{
    preg_match('/<button[^>]*wire:click="merge"[^>]*>/', $html, $matches);

    return $matches[0] ?? '';
}

it('autorise la fusion aux porteurs de la permission dédiée et refuse les autres', function (): void {
    $director = clientMergeDirector();
    $admin = clientMergeAdmin();
    $superAdmin = clientMergeSuperAdmin();

    $this->actingAs($director);
    $this->get(ClientMergePage::getUrl())->assertOk();

    $this->actingAs($admin);
    $this->get(ClientMergePage::getUrl())->assertForbidden();

    $this->actingAs($superAdmin);
    $this->get(ClientMergePage::getUrl())->assertForbidden();

    $withoutView = clientMergeUser('clients.clients.merge');
    Livewire::actingAs($withoutView)->test(ClientMergePage::class)->assertForbidden();

    $withoutMerge = clientMergeUser('clients.clients.view');
    Livewire::actingAs($withoutMerge)->test(ClientMergePage::class)->assertForbidden();
});

it('prévisualise deux fiches distinctes sélectionnées', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Entreprise Fusion Cible', ['trade_name' => 'Cible']);
    $source = clientMergeCompany('Entreprise Fusion Source', ['trade_name' => 'Source']);

    $component = clientMergePage($target, $source);

    $component
        ->assertSet('step', 'preview')
        ->assertSee('Entreprise Fusion Cible')
        ->assertSee('Entreprise Fusion Source')
        ->assertSee($target->reference)
        ->assertSee($source->reference)
        ->assertSee('Fiche cible (conservée)')
        ->assertSee('Fiche source (absorbée)');
});

it('refuse de sélectionner une fiche archivée ou fusionnée', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Fiche Cible Valide');
    $source = clientMergeCompany('Fiche Source Valide');

    $archived = clientMergeCompany('Fiche Archivée');
    $archived->archive();

    $merged = clientMergeCompany('Fiche Fusionnée');
    DB::table('clients')->where('id', $merged->getKey())->update([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
        'archived_at' => now(),
    ]);

    Livewire::actingAs($director)
        ->test(ClientMergePage::class, ['target' => $archived->getKey(), 'source' => $source->getKey()])
        ->assertSet('step', 'select')
        ->assertSet('targetClientId', 0)
        ->assertNotified('Fiche indisponible');

    Livewire::actingAs($director)
        ->test(ClientMergePage::class, ['target' => $target->getKey(), 'source' => $merged->getKey()])
        ->assertSet('step', 'select')
        ->assertSet('sourceClientId', 0)
        ->assertNotified('Fiche indisponible');
});

it('refuse de fusionner une fiche avec elle-même', function (): void {
    $director = clientMergeDirector();
    $client = clientMergeCompany('Fiche Unique');

    Livewire::actingAs($director)
        ->test(ClientMergePage::class, ['target' => $client->getKey(), 'source' => $client->getKey()])
        ->assertSet('step', 'select')
        ->assertSet('targetClientId', 0)
        ->assertNotified('Sélection invalide');

    Livewire::actingAs($director)
        ->test(ClientMergePage::class)
        ->set('selection.target', $client->getKey())
        ->set('selection.source', $client->getKey())
        ->call('preview')
        ->assertSet('step', 'select')
        ->assertNotified('Sélection invalide');
});

it('affiche les informations comparatives et l’état de chaque champ', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Comparaison Commune', ['trade_name' => 'Nom Cible', 'website' => 'https://cible.test']);
    $source = clientMergeCompany('Comparaison Commune', ['trade_name' => 'Nom Source']);

    clientMergePage($target, $source)
        ->assertSee('Informations générales')
        ->assertSee('Raison sociale')
        ->assertSee('Nom commercial')
        ->assertSee('Identique')
        ->assertSee('Divergent')
        ->assertSee('Nom Cible')
        ->assertSee('Nom Source');
});

it('affiche les divergences et les limitations non bloquantes', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Limitation Cible', ['siren' => '732829320']);
    $source = clientMergeCompany('Limitation Source', ['vat_number' => 'FR40303265045']);

    $component = clientMergePage($target, $source);

    $component
        ->assertSee('Limitations non bloquantes')
        ->assertSee('reste sur la fiche source')
        ->assertSee('Non transférable');
});

it('enregistre un arbitrage et l’applique lors de la fusion', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Arbitrage Commun', ['trade_name' => 'Nom Cible']);
    $source = clientMergeCompany('Arbitrage Commun', ['trade_name' => 'Nom Source']);

    $component = clientMergePage($target, $source);

    $component
        ->call('chooseField', 'trade_name', 'source')
        ->assertSet('decisions.trade_name.value', 'source')
        ->assertSee('Tous les arbitrages requis sont renseignés.')
        ->call('openConfirmation')
        ->assertSet('step', 'confirm');

    $component
        ->set('confirmationChecked', true)
        ->call('merge')
        ->assertSet('step', 'result')
        ->assertNotified('Fusion réalisée');

    expect($target->companyDetails()->first()->trade_name)->toBe('Nom Source')
        ->and(Client::withArchived()->find($source->getKey())->merged_into_client_id)->toBe($target->getKey());
});

it('bloque la confirmation tant qu’une décision obligatoire manque', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Décision Manquante');
    $source = clientMergeCompany('Décision Manquante', ['trade_name' => 'Nom Source']);

    $component = clientMergePage($target, $source);

    $component
        ->assertSee('Arbitrages manquants')
        ->call('openConfirmation')
        ->assertSet('step', 'preview')
        ->assertNotified('Fusion impossible');

    expect(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull();
});

it('bloque une fusion présentant des conflits incompatibles', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Conflit Cible', ['siren' => '732829320']);
    $source = clientMergeCompany('Conflit Source', ['siren' => '987654324']);

    $component = clientMergePage($target, $source);

    $component
        ->assertSee('SIREN incompatibles')
        ->assertSee('SIREN connus différents')
        ->call('openConfirmation')
        ->assertSet('step', 'preview')
        ->assertNotified('Fusion impossible');

    expect(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull();
});

it('exige une confirmation explicite avant toute exécution', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Confirmation Commune');
    $source = clientMergeCompany('Confirmation Commune');

    $component = clientMergePage($target, $source)
        ->call('openConfirmation')
        ->assertSet('step', 'confirm');

    $component
        ->assertSee('wire:model.live="confirmationChecked"', false)
        ->assertSee('Confirmer la fusion')
        ->call('merge')
        ->assertSet('step', 'confirm')
        ->assertNotified('Confirmation requise');

    $disabledTag = clientMergeConfirmButtonTag($component->html());

    expect($disabledTag)->not->toBe('')
        ->and($disabledTag)->toMatch('/\sdisabled(?:\s|=|>|\/)/');

    $component->set('confirmationChecked', true);

    $enabledTag = clientMergeConfirmButtonTag($component->html());

    expect($enabledTag)->not->toBe('')
        ->and($enabledTag)->not->toMatch('/\sdisabled(?:\s|=|>|\/)/');

    expect(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull();
});

it('fusionne après confirmation et présente le résultat et la traçabilité', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Résultat Commun');
    $source = clientMergeCompany('Résultat Commun');
    $targetReference = $target->reference;
    $sourceReference = $source->reference;

    $component = clientMergePage($target, $source, $director)
        ->call('openConfirmation')
        ->set('confirmationChecked', true)
        ->call('merge')
        ->assertSet('step', 'result')
        ->assertNotified('Fusion réalisée');

    $component
        ->assertSee('Fiche cible conservée')
        ->assertSee($targetReference)
        ->assertSee('Fiche source fusionnée')
        ->assertSee($sourceReference)
        ->assertSee('Traçabilité')
        ->assertSee('Fiche cible ayant absorbé une source')
        ->assertSee('Fiche source fusionnée')
        ->assertSee($director->name);

    $sourceFresh = Client::withArchived()->find($source->getKey());

    expect($sourceFresh->merged_into_client_id)->toBe($target->getKey())
        ->and($sourceFresh->archived_at)->not->toBeNull()
        ->and(ClientActivityLog::query()->where('action', 'client.merged_in')->count())->toBe(1)
        ->and(ClientActivityLog::query()->where('action', 'client.merged_into')->count())->toBe(1);
});

it('refuse la fusion si la permission est retirée après le montage', function (): void {
    $director = clientMergeUser('clients.clients.view', 'clients.clients.merge');
    $target = clientMergeCompany('Révocation Cible');
    $source = clientMergeCompany('Révocation Source');

    $component = clientMergePage($target, $source, $director)
        ->assertSet('step', 'preview');

    $director->revokePermissionTo('clients.clients.merge');

    $component->call('$refresh')->assertForbidden();
});

it('refuse la fusion si les fiches changent entre la prévisualisation et la confirmation', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Mutation Commune');
    $source = clientMergeCompany('Mutation Commune');

    $component = clientMergePage($target, $source)
        ->call('openConfirmation')
        ->assertSet('step', 'confirm');

    DB::table('client_company_details')
        ->where('client_id', $source->getKey())
        ->update(['legal_name' => 'Mutation Modifiée']);

    $component
        ->set('confirmationChecked', true)
        ->call('merge')
        ->assertSet('step', 'preview')
        ->assertNotified('Fiches modifiées');

    expect(Client::withArchived()->find($source->getKey())->merged_at)->toBeNull();
});

it('refuse la manipulation des propriétés Livewire verrouillées', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Verrou Cible');
    $source = clientMergeCompany('Verrou Source');

    $component = clientMergePage($target, $source);

    expect(fn () => $component->set('planFingerprint', 'forge'))
        ->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $component->set('decisions', ['trade_name' => ['kind' => 'field', 'value' => 'source']]))
        ->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $component->set('step', 'confirm'))
        ->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $component->set('lastMergeResult', ['target_id' => 1]))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('ne transmet ni n’affiche les contacts et notes sans la permission dédiée', function (): void {
    $actor = clientMergeUser('clients.clients.view', 'clients.clients.merge');
    $target = clientMergeCompany('Confidentiel Cible');
    $source = clientMergeCompany('Confidentiel Source');

    $contact = ClientContact::factory()->for($source)->create(['last_name' => 'ContactSecret']);
    $contact->methods()->create([
        'channel' => 'email',
        'type' => null,
        'value' => 'contact.secret@example.test',
        'is_primary' => false,
    ]);

    ClientNote::factory()->for($source)->create(['content' => 'Note confidentielle de fusion']);

    $component = clientMergePage($target, $source, $actor);

    $component
        ->assertSee('ne sont pas accessibles avec vos permissions actuelles')
        ->assertDontSee('contact.secret@example.test')
        ->assertDontSee('ContactSecret')
        ->assertDontSee('Note confidentielle de fusion');

    $viewPage = Livewire::actingAs($actor)->test(ViewClientPage::class, ['client' => $source->getKey()]);

    $viewPage
        ->set('activeTab', 'notes')
        ->assertSet('activeTab', 'general')
        ->assertDontSee('Note confidentielle de fusion')
        ->assertDontSee('Ajouter une note');

    expect($viewPage->instance()->record->relationLoaded('notes'))->toBeFalse();
});

it('supprime et signale un arbitrage devenu obsolète après modification des fiches', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Obsolète Commun', ['trade_name' => 'Nom Cible']);
    $source = clientMergeCompany('Obsolète Commun', ['trade_name' => 'Nom Source']);

    $component = clientMergePage($target, $source)
        ->call('chooseField', 'trade_name', 'source')
        ->assertSet('decisions.trade_name.value', 'source');

    DB::table('client_company_details')
        ->where('client_id', $source->getKey())
        ->update(['trade_name' => 'Nom Source Modifié']);

    $component
        ->call('refreshPreview')
        ->assertSet('step', 'preview')
        ->assertNotified('Arbitrages obsolètes');

    expect($component->get('decisions'))->toBe([]);
});

it('refuse un appel Livewire direct à l’ajout de note sans permission contacts', function (): void {
    $actor = clientMergeUser('clients.clients.view', 'clients.clients.update');
    $client = clientMergeCompany('Note Protégée');

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->getKey()])
        ->call('createNote', ['content' => 'Tentative directe'])
        ->assertForbidden();

    expect(ClientNote::query()->where('client_id', $client->getKey())->count())->toBe(0);
});

it('propose la fusion depuis une fiche active et masque l’action sans permission', function (): void {
    $target = clientMergeCompany('Entrée Cible');

    Livewire::actingAs(clientMergeDirector())
        ->test(ViewClientPage::class, ['client' => $target->getKey()])
        ->assertSee('Fusionner cette fiche');

    Livewire::actingAs(clientMergeAdmin())
        ->test(ViewClientPage::class, ['client' => $target->getKey()])
        ->assertDontSee('Fusionner cette fiche');
});

it('propose la fusion depuis un doublon ouvert mais jamais depuis un rejeté', function (): void {
    $first = clientMergeCompany('Doublon Fusion A');
    $second = clientMergeCompany('Doublon Fusion B');
    $third = clientMergeCompany('Doublon Fusion C');
    $fourth = clientMergeCompany('Doublon Fusion D');

    $open = clientMergeCandidate($first, $second);
    $dismissed = clientMergeCandidate($third, $fourth, ['status' => ClientDuplicateCandidateStatus::Dismissed]);

    Livewire::actingAs(clientMergeDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $open->getKey()])
        ->assertSee('Préparer la fusion')
        ->assertDontSee('Fusionner ces fiches');

    Livewire::actingAs(clientMergeDirector())
        ->test(ViewClientDuplicatePage::class, ['candidate' => $dismissed->getKey()])
        ->assertDontSee('Préparer la fusion')
        ->assertDontSee('Fusionner ces fiches');
});

it('n’affiche aucun faux conflit « Arbitrage manquant » et retire l’arbitrage résolu', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Arbitrage Affichage', ['trade_name' => 'Nom Cible']);
    $source = clientMergeCompany('Arbitrage Affichage', ['trade_name' => 'Nom Source']);

    $component = clientMergePage($target, $source)
        ->assertDontSee('Arbitrage manquant')
        ->assertDontSee('Une décision explicite est requise pour le champ')
        ->assertSee('Arbitrages manquants')
        ->call('chooseField', 'trade_name', 'source')
        ->assertDontSee('Arbitrages manquants')
        ->assertSee('Tous les arbitrages requis sont renseignés');

    expect($component->get('decisions'))->toHaveKey('trade_name');
});

it('garantit des clés de conflits uniques entre arbitrage et conflit réel', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Clé Unique');
    $source = clientMergeCompany('Clé Unique');

    ClientContact::factory()->for($target)->create(['last_name' => 'Principal Cible', 'is_primary' => true]);
    ClientContact::factory()->for($source)->create(['last_name' => 'Principal Source', 'is_primary' => true]);

    $html = clientMergePage($target, $source)->assertSee('Contacts principaux en conflit')->html();

    preg_match_all('/wire:key="merge-conflict-[^"]+"/', $html, $matches);

    $keys = array_unique($matches[0] ?? []);

    expect($keys)->not->toBe([])
        ->and(count($keys))->toBe(count($matches[0] ?? []));
});

it('identifie cible et source dans les arbitrages de contacts et propose un récapitulatif lisible', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Contacts Arbitrage');
    $source = clientMergeCompany('Contacts Arbitrage');

    $targetContact = ClientContact::factory()->for($target)->create(['last_name' => 'Contact Cible', 'is_primary' => true]);
    ClientContact::factory()->for($source)->create(['last_name' => 'Contact Source', 'is_primary' => true]);

    $component = clientMergePage($target, $source)
        ->assertSee('(Cible)')
        ->assertSee('(Source)')
        ->call('chooseConflict', 'primary_contact', $targetContact->getKey())
        ->assertSet('step', 'preview')
        ->call('openConfirmation')
        ->assertSet('step', 'confirm')
        ->assertSee('Contact Source')
        ->assertSee('conserve le statut principal');
});

it('identifie cible et source dans les arbitrages d’adresses principales', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Adresses Arbitrage');
    $source = clientMergeCompany('Adresses Arbitrage');

    $type = ClientAddressType::factory()->create(['name' => 'Facturation']);

    $targetAddress = ClientAddress::factory()->create([
        'client_id' => $target->getKey(),
        'label' => 'Adresse Cible',
    ]);
    ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $targetAddress->getKey(),
        'client_address_type_id' => $type->getKey(),
        'is_primary' => true,
    ]);

    $sourceAddress = ClientAddress::factory()->create([
        'client_id' => $source->getKey(),
        'label' => 'Adresse Source',
    ]);
    ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $sourceAddress->getKey(),
        'client_address_type_id' => $type->getKey(),
        'is_primary' => true,
    ]);

    clientMergePage($target, $source)
        ->assertSee('Adresses principales en conflit')
        ->assertSee('Démarquer : Adresse Cible', false)
        ->assertSee('(Cible)')
        ->assertSee('Démarquer : Adresse Source', false)
        ->assertSee('(Source)');
});

it('interdit côté serveur l’arbitrage d’un contact masqué', function (): void {
    $actor = clientMergeUser('clients.clients.view', 'clients.clients.merge');
    $target = clientMergeCompany('Contact Masqué');
    $source = clientMergeCompany('Contact Masqué');

    $targetContact = ClientContact::factory()->for($target)->create(['last_name' => 'Caché Cible', 'is_primary' => true]);
    ClientContact::factory()->for($source)->create(['last_name' => 'Caché Source', 'is_primary' => true]);

    $component = clientMergePage($target, $source, $actor)
        ->assertSee('Arbitrage indisponible')
        ->assertSee('contacts masqués par vos permissions')
        ->assertDontSee('Caché Cible');

    $component
        ->call('chooseConflict', 'primary_contact', $targetContact->getKey())
        ->assertForbidden();
});

it('invalide les décisions obsolètes et retire le récapitulatif de confirmation', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Obsolète Récapitulatif', ['trade_name' => 'Nom Cible']);
    $source = clientMergeCompany('Obsolète Récapitulatif', ['trade_name' => 'Nom Source']);

    $component = clientMergePage($target, $source)
        ->call('chooseField', 'trade_name', 'source')
        ->call('openConfirmation')
        ->assertSet('step', 'confirm')
        ->set('confirmationChecked', true);

    DB::table('client_company_details')
        ->where('client_id', $source->getKey())
        ->update(['trade_name' => 'Nom Source Modifié']);

    $component
        ->call('$refresh')
        ->assertSet('step', 'preview')
        ->assertSet('confirmationChecked', false)
        ->assertSee('obsolètes')
        ->assertDontSee('Récapitulatif de confirmation')
        ->assertDontSee('Décisions prises');
});

it('affiche un état bloquant explicite pour un conflit non arbitrable', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Bloquant Explicite', ['siren' => '732829320']);
    $source = clientMergeCompany('Bloquant Explicite', ['siren' => '987654324']);

    clientMergePage($target, $source)
        ->assertSee('Fusion impossible')
        ->assertSee('conflit(s) bloquant(s) non arbitrable(s)')
        ->assertDontSee('Tous les arbitrages requis sont renseignés');
});

it('masque l’onglet Notes sans la permission contacts', function (): void {
    $actor = clientMergeUser('clients.clients.view');
    $client = clientMergeCompany('Onglet Masqué');
    ClientNote::factory()->for($client)->create(['content' => 'Note invisible']);

    Livewire::actingAs($actor)
        ->test(ViewClientPage::class, ['client' => $client->getKey()])
        ->assertDontSee('Notes')
        ->assertDontSee('Note invisible');
});

it('conditionne l’état de la source fusionnée dans le résultat', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Résultat Conditionnel');
    $source = clientMergeCompany('Résultat Conditionnel');

    $component = clientMergePage($target, $source, $director)
        ->call('openConfirmation')
        ->set('confirmationChecked', true)
        ->call('merge')
        ->assertSet('step', 'result')
        ->assertSee('Fiche source fusionnée')
        ->assertSee('est désormais archivée et reliée à la cible');

    DB::table('clients')->where('id', $source->getKey())->update([
        'merged_into_client_id' => null,
        'merged_at' => null,
    ]);

    $component
        ->call('$refresh')
        ->assertSet('step', 'result')
        ->assertSee('État de la source non confirmé')
        ->assertDontSee('est désormais archivée et reliée à la cible');
});

it('refuse la prévisualisation si une des deux sélections est absente', function (): void {
    $director = clientMergeDirector();
    $target = clientMergeCompany('Sélection Partielle');

    Livewire::actingAs($director)
        ->test(ClientMergePage::class)
        ->set('selection.target', $target->getKey())
        ->call('preview')
        ->assertHasErrors(['selection.source']);

    Livewire::actingAs($director)
        ->test(ClientMergePage::class)
        ->set('selection.source', $target->getKey())
        ->call('preview')
        ->assertHasErrors(['selection.target']);
});
