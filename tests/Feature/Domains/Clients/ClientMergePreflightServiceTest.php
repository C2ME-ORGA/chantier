<?php

use App\Domains\Clients\Data\ClientMergeConflict;
use App\Domains\Clients\Data\ClientMergeConflictType;
use App\Domains\Clients\Data\ClientMergeFieldState;
use App\Domains\Clients\Data\ClientMergePlan;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunction;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientMergePreflightService;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function mergePreflightCompany(string $legalName, ?string $siren = null, ?string $vatNumber = null): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create([
        'legal_name' => $legalName,
        'siren' => $siren,
        'vat_number' => $vatNumber,
    ]);

    return $client;
}

function mergePreflightIndividual(string $firstName = 'Jean', string $lastName = 'Dupont'): Client
{
    $client = Client::factory()->individual()->create();
    $client->individualDetails()->create([
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);

    return $client;
}

/**
 * @param  array<int, mixed>  $decisions
 */
function mergePreflightPlan(Client $target, Client $source, array $decisions = []): ClientMergePlan
{
    return app(ClientMergePreflightService::class)->prepare($target, $source, $decisions);
}

function mergePreflightConflict(ClientMergePlan $plan, ClientMergeConflictType $type): ?ClientMergeConflict
{
    foreach ($plan->conflicts as $conflict) {
        if ($conflict->type === $type) {
            return $conflict;
        }
    }

    return null;
}

function mergePreflightPrimaryContact(Client $client): ClientContact
{
    $contact = ClientContact::factory()->for($client)->create();

    DB::transaction(function () use ($contact): void {
        $contact->is_primary = true;
        $contact->save();
    });

    return $contact;
}

it('prépare une fusion exécutable entre deux sociétés sans arbitrage requis', function (): void {
    $target = mergePreflightCompany('Société Fusion');
    $source = mergePreflightCompany('Société Fusion');

    $plan = mergePreflightPlan($target, $source);

    expect($plan->targetId)->toBe($target->id)
        ->and($plan->sourceId)->toBe($source->id)
        ->and($plan->fingerprint)->toHaveLength(64)
        ->and($plan->conflicts)->toBe([])
        ->and($plan->requiredDecisionKeys())->toBe([])
        ->and($plan->isExecutable())->toBeTrue()
        ->and($plan->field('legal_name')?->state)->toBe(ClientMergeFieldState::Identical);
});

it('refuse la fusion d’une fiche avec elle-même', function (): void {
    $client = mergePreflightCompany('Fiche unique');

    $plan = mergePreflightPlan($client, $client);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::SameClient))->not->toBeNull();
});

it('refuse une fiche source archivée', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Source');
    $source->archive();

    $plan = mergePreflightPlan($target, $source);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::SourceArchived))->not->toBeNull();
});

it('refuse une fiche cible archivée', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Source');
    $target->archive();

    $plan = mergePreflightPlan($target, $source);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::TargetArchived))->not->toBeNull();
});

it('refuse une fiche source déjà fusionnée', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Source');
    $other = mergePreflightCompany('Autre');
    $source->markMergedInto($other, now());

    $plan = mergePreflightPlan($target, $source);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::SourceMerged))->not->toBeNull();
});

it('refuse une fiche cible déjà fusionnée', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Source');
    $other = mergePreflightCompany('Autre');
    $target->markMergedInto($other, now());

    $plan = mergePreflightPlan($target, $source);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::TargetMerged))->not->toBeNull();
});

it('refuse deux fiches de types différents', function (): void {
    $target = mergePreflightIndividual();
    $source = mergePreflightCompany('Société');

    $plan = mergePreflightPlan($target, $source);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::TypeMismatch))->not->toBeNull();
});

it('refuse deux SIREN connus différents', function (): void {
    $target = mergePreflightCompany('Cible', '732829320');
    $source = mergePreflightCompany('Source', '987654324');

    $plan = mergePreflightPlan($target, $source);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::SirenMismatch))->not->toBeNull();
});

it('refuse un SIRET incompatible avec le SIREN de la cible', function (): void {
    $target = mergePreflightCompany('Cible', '732829320');
    $source = mergePreflightCompany('Source');
    ClientEstablishment::factory()->for($source)->create([
        'name' => 'Établissement secondaire',
        'siret' => '12345678200002',
    ]);

    $plan = mergePreflightPlan($target, $source);

    $conflict = mergePreflightConflict($plan, ClientMergeConflictType::SiretMismatch);

    expect($plan->isExecutable())->toBeFalse()
        ->and($conflict)->not->toBeNull()
        ->and($conflict?->recordType)->toBe('client_establishment')
        ->and($conflict?->recordIds)->not->toBeEmpty();
});

it('conserve la valeur de la cible quand la source est vide', function (): void {
    $target = mergePreflightCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom cible']);
    $source = mergePreflightCompany('Cible');

    $field = mergePreflightPlan($target, $source)->field('trade_name');

    expect($field?->state)->toBe(ClientMergeFieldState::TargetOnly)
        ->and($field?->requiresDecision())->toBeFalse()
        ->and($field?->targetValue)->toBe('Nom cible')
        ->and($field?->sourceValue)->toBeNull();
});

it('exige une décision quand seule la source porte une valeur', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    $plan = mergePreflightPlan($target, $source);
    $field = $plan->field('trade_name');

    expect($field?->state)->toBe(ClientMergeFieldState::SourceOnly)
        ->and($field?->requiresDecision())->toBeTrue()
        ->and($plan->requiredDecisionKeys())->toContain('trade_name')
        ->and($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::MissingDecision))->not->toBeNull();
});

it('ne crée aucun conflit quand les deux valeurs sont identiques', function (): void {
    $target = mergePreflightCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom commun']);
    $source = mergePreflightCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom commun']);

    $plan = mergePreflightPlan($target, $source);

    expect($plan->field('trade_name')?->state)->toBe(ClientMergeFieldState::Identical)
        ->and($plan->field('trade_name')?->requiresDecision())->toBeFalse()
        ->and($plan->isExecutable())->toBeTrue();
});

it('exige une décision quand les deux valeurs sont contradictoires', function (): void {
    $target = mergePreflightCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom cible']);
    $source = mergePreflightCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    $plan = mergePreflightPlan($target, $source);

    expect($plan->field('trade_name')?->state)->toBe(ClientMergeFieldState::Different)
        ->and($plan->field('trade_name')?->requiresDecision())->toBeTrue()
        ->and($plan->isExecutable())->toBeFalse();
});

it('redevient exécutable avec une décision conforme au plan', function (): void {
    $target = mergePreflightCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom cible']);
    $source = mergePreflightCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    $plan = mergePreflightPlan($target, $source, [
        [
            'key' => 'trade_name',
            'value' => 'source',
            'expected_target_value' => 'Nom cible',
            'expected_source_value' => 'Nom source',
        ],
    ]);

    expect($plan->isExecutable())->toBeTrue()
        ->and($plan->decisions)->toHaveKey('trade_name')
        ->and($plan->decisions['trade_name']->value)->toBe('source')
        ->and($plan->requiredDecisionKeys())->toBe([]);
});

it('refuse une décision obsolète dont les valeurs attendues ont changé', function (): void {
    $target = mergePreflightCompany('Cible');
    $target->companyDetails->update(['trade_name' => 'Nom cible']);
    $source = mergePreflightCompany('Cible');
    $source->companyDetails->update(['trade_name' => 'Nom source']);

    $plan = mergePreflightPlan($target, $source, [
        [
            'key' => 'trade_name',
            'value' => 'source',
            'expected_target_value' => 'Ancienne valeur',
            'expected_source_value' => 'Nom source',
        ],
    ]);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::StaleDecision))->not->toBeNull();
});

it('ne propose jamais de reprendre le SIREN ou la TVA de la source', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible', '732829320', 'FR44732829320');

    $plan = mergePreflightPlan($target, $source);
    $limitation = mergePreflightConflict($plan, ClientMergeConflictType::IdentifierRetainedOnSource);

    expect($plan->field('siren')?->decisionAllowed)->toBeFalse()
        ->and($plan->field('siren')?->requiresDecision())->toBeFalse()
        ->and($plan->field('vat_number')?->decisionAllowed)->toBeFalse()
        ->and($plan->requiredDecisionKeys())->not->toContain('siren')
        ->and($limitation)->not->toBeNull()
        ->and($limitation?->blocking)->toBeFalse()
        ->and($plan->isExecutable())->toBeTrue();
});

it('refuse toute décision portant sur un identifiant non transférable', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible', '732829320');

    $plan = mergePreflightPlan($target, $source, [
        [
            'key' => 'siren',
            'value' => 'source',
            'expected_target_value' => null,
            'expected_source_value' => '732829320',
        ],
    ]);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::StaleDecision))->not->toBeNull();
});

it('détecte un conflit de contacts principaux', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible');

    $targetContact = mergePreflightPrimaryContact($target);
    $sourceContact = mergePreflightPrimaryContact($source);

    $plan = mergePreflightPlan($target, $source);
    $conflict = mergePreflightConflict($plan, ClientMergeConflictType::PrimaryContact);

    expect($plan->isExecutable())->toBeFalse()
        ->and($conflict)->not->toBeNull()
        ->and($conflict?->fieldKey)->toBe('primary_contact')
        ->and($conflict?->recordIds)->toEqualCanonicalizing([$targetContact->id, $sourceContact->id])
        ->and($plan->requiredDecisionKeys())->toContain('primary_contact');
});

it('détecte un conflit entre un contact principal direct et un contact principal d’établissement', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible');
    $establishment = ClientEstablishment::factory()->for($source)->create(['name' => 'Agence']);

    $targetContact = mergePreflightPrimaryContact($target);
    $sourceContact = ClientContact::factory()->forEstablishment($establishment->id)->create();

    DB::transaction(function () use ($sourceContact): void {
        $sourceContact->is_primary = true;
        $sourceContact->save();
    });

    $plan = mergePreflightPlan($target, $source);
    $conflict = mergePreflightConflict($plan, ClientMergeConflictType::PrimaryContact);

    expect($plan->isExecutable())->toBeFalse()
        ->and($conflict)->not->toBeNull()
        ->and($conflict?->recordIds)->toEqualCanonicalizing([$targetContact->id, $sourceContact->id])
        ->and($plan->requiredDecisionKeys())->toContain('primary_contact');
});

it('détecte un conflit d’adresses principales par type', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible');
    $type = ClientAddressType::factory()->create(['code' => 'FACTURATION', 'name' => 'Facturation']);

    $targetAddress = ClientAddress::factory()->create(['client_id' => $target->id]);
    $sourceAddress = ClientAddress::factory()->create(['client_id' => $source->id]);

    $targetAssignment = ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $targetAddress->id,
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);
    $sourceAssignment = ClientAddressTypeAssignment::factory()->create([
        'client_address_id' => $sourceAddress->id,
        'client_address_type_id' => $type->id,
        'is_primary' => true,
    ]);

    $plan = mergePreflightPlan($target, $source);
    $conflict = mergePreflightConflict($plan, ClientMergeConflictType::PrimaryAddressType);

    expect($conflict)->not->toBeNull()
        ->and($conflict?->fieldKey)->toBe('primary_address_type:'.$type->id)
        ->and($conflict?->recordIds)->toEqualCanonicalizing([$targetAssignment->id, $sourceAssignment->id]);
});

it('détecte un conflit de fonctions principales des contacts', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible');
    $function = ClientContactFunction::factory()->create(['code' => 'CONDUCTEUR', 'name' => 'Conducteur']);

    $targetContact = ClientContact::factory()->for($target)->create();
    $sourceContact = ClientContact::factory()->for($source)->create();

    $targetAssignment = ClientContactFunctionAssignment::factory()->create([
        'client_contact_id' => $targetContact->id,
        'client_contact_function_id' => $function->id,
        'is_primary' => true,
    ]);
    $sourceAssignment = ClientContactFunctionAssignment::factory()->create([
        'client_contact_id' => $sourceContact->id,
        'client_contact_function_id' => $function->id,
        'is_primary' => true,
    ]);

    $plan = mergePreflightPlan($target, $source);
    $conflict = mergePreflightConflict($plan, ClientMergeConflictType::PrimaryContactFunction);

    expect($conflict)->not->toBeNull()
        ->and($conflict?->fieldKey)->toBe('primary_contact_function:'.$function->id)
        ->and($conflict?->recordIds)->toEqualCanonicalizing([$targetAssignment->id, $sourceAssignment->id]);
});

it('refuse une décision sur un champ qui ne requiert aucun arbitrage', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible');

    $plan = mergePreflightPlan($target, $source, [
        [
            'key' => 'legal_name',
            'value' => 'target',
            'expected_target_value' => 'Cible',
            'expected_source_value' => 'Cible',
        ],
    ]);

    expect($plan->isExecutable())->toBeFalse()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::StaleDecision))->not->toBeNull();
});

it('n’ajoute aucune contrainte inter-clients sur les moyens de communication', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Cible');

    $targetContact = ClientContact::factory()->for($target)->create();
    $sourceContact = ClientContact::factory()->for($source)->create();

    DB::transaction(function () use ($targetContact, $sourceContact): void {
        $targetContact->methods()->create([
            'channel' => 'email',
            'type' => null,
            'value' => 'cible@example.test',
            'is_primary' => true,
        ]);

        $sourceContact->methods()->create([
            'channel' => 'email',
            'type' => null,
            'value' => 'source@example.test',
            'is_primary' => true,
        ]);
    });

    $plan = mergePreflightPlan($target, $source);

    expect($plan->isExecutable())->toBeTrue()
        ->and(mergePreflightConflict($plan, ClientMergeConflictType::PrimaryContact))->toBeNull();
});

it('produit une empreinte stable et sensible aux modifications', function (): void {
    $target = mergePreflightCompany('Cible');
    $source = mergePreflightCompany('Source');
    $note = $source->notes()->create([
        'content' => 'Note initiale',
        'noted_at' => now(),
    ]);

    $first = mergePreflightPlan($target, $source)->fingerprint;
    $second = mergePreflightPlan($target, $source)->fingerprint;

    $note->content = 'Note modifiée';
    $note->save();

    $third = mergePreflightPlan($target, $source)->fingerprint;

    expect($second)->toBe($first)
        ->and($third)->not->toBe($first);
});
