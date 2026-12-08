<?php

use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientDuplicateCandidateComparison;
use App\Domains\Clients\Data\ClientDuplicateCandidateComparisonState;
use App\Domains\Clients\Data\ClientDuplicateCandidateReasonsState;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Data\ClientDuplicateComparisonField;
use App\Domains\Clients\Data\ClientDuplicateComparisonFieldState;
use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Services\ClientDuplicateCandidateComparisonService;

function duplicateComparisonCompany(string $legalName, ?string $siren = null, array $overrides = []): Client
{
    $client = Client::factory()->create(['type' => 'company']);
    $client->companyDetails()->create(array_merge([
        'legal_name' => $legalName,
        'siren' => $siren,
    ], $overrides));

    return $client;
}

function duplicateComparisonIndividual(string $firstName, string $lastName): Client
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
function duplicateComparisonCandidate(Client $first, Client $second, array $overrides = []): ClientDuplicateCandidate
{
    return ClientDuplicateCandidate::create([
        'client_id' => min((int) $first->getKey(), (int) $second->getKey()),
        'candidate_client_id' => max((int) $first->getKey(), (int) $second->getKey()),
        'level' => $overrides['level'] ?? 'probable',
        'score' => array_key_exists('score', $overrides) ? $overrides['score'] : 80,
        'reasons' => array_key_exists('reasons', $overrides) ? $overrides['reasons'] : [],
        'status' => $overrides['status'] ?? ClientDuplicateCandidateStatus::Open,
        'detected_at' => $overrides['detected_at'] ?? now(),
    ]);
}

function duplicateComparisonField(ClientDuplicateCandidateComparison $comparison, string $key): ClientDuplicateComparisonField
{
    foreach ($comparison->fields as $field) {
        if ($field->key === $key) {
            return $field;
        }
    }

    throw new RuntimeException('Champ de comparaison introuvable : '.$key);
}

it('compare deux valeurs identiques après normalisation en conservant les originales', function (): void {
    $first = duplicateComparisonCompany('ACME SARL');
    $second = duplicateComparisonCompany('acme sarl');

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second));

    $field = duplicateComparisonField($comparison, 'legal_name');

    expect($comparison->state)->toBe(ClientDuplicateCandidateComparisonState::Comparable)
        ->and($comparison->isComparable())->toBeTrue()
        ->and($field->state)->toBe(ClientDuplicateComparisonFieldState::Same)
        ->and($field->leftOriginal)->toBe('ACME SARL')
        ->and($field->rightOriginal)->toBe('acme sarl')
        ->and($field->leftNormalized)->toBe('acme sarl')
        ->and($field->rightNormalized)->toBe('acme sarl')
        ->and($field->leftNormalized)->toBe($field->rightNormalized);
});

it('signale deux valeurs différentes', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonCompany('Beta SARL');

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second));

    $field = duplicateComparisonField($comparison, 'legal_name');

    expect($field->state)->toBe(ClientDuplicateComparisonFieldState::Different)
        ->and($field->leftOriginal)->toBe('Alpha SARL')
        ->and($field->rightOriginal)->toBe('Beta SARL');
});

it('distingue une valeur manquante à gauche et à droite', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonCompany('Beta SARL', null, ['trade_name' => 'Nom Commercial']);

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second));

    $tradeName = duplicateComparisonField($comparison, 'trade_name');

    expect($tradeName->state)->toBe(ClientDuplicateComparisonFieldState::MissingLeft)
        ->and($tradeName->leftOriginal)->toBeNull()
        ->and($tradeName->rightOriginal)->toBe('Nom Commercial');

    $otherFirst = duplicateComparisonCompany('Gamma SARL', null, ['trade_name' => 'Nom Commercial']);
    $otherSecond = duplicateComparisonCompany('Delta SARL');

    $reverse = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($otherFirst, $otherSecond));

    $reverseTradeName = duplicateComparisonField($reverse, 'trade_name');

    expect($reverseTradeName->state)->toBe(ClientDuplicateComparisonFieldState::MissingRight)
        ->and($reverseTradeName->leftOriginal)->toBe('Nom Commercial')
        ->and($reverseTradeName->rightOriginal)->toBeNull();
});

it('signale deux valeurs absentes au lieu de les considérer identiques', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonCompany('Beta SARL');

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second));

    expect(duplicateComparisonField($comparison, 'website')->state)->toBe(ClientDuplicateComparisonFieldState::BothMissing)
        ->and(duplicateComparisonField($comparison, 'establishments_siret')->state)->toBe(ClientDuplicateComparisonFieldState::BothMissing)
        ->and(duplicateComparisonField($comparison, 'addresses')->state)->toBe(ClientDuplicateComparisonFieldState::BothMissing)
        ->and(duplicateComparisonField($comparison, 'contacts')->state)->toBe(ClientDuplicateComparisonFieldState::BothMissing);
});

it('identifie deux SIREN connus différents comme incompatibilité actuelle', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL', '732829320');
    $second = duplicateComparisonCompany('Beta SARL', '123456782');

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second));

    expect(duplicateComparisonField($comparison, 'siren')->state)->toBe(ClientDuplicateComparisonFieldState::Different)
        ->and($comparison->incompatibilities)->toHaveCount(1)
        ->and($comparison->incompatibilities[0]->code)->toBe('distinct_known_siren')
        ->and($comparison->incompatibilities[0]->values[0]->leftOriginal)->toBe('732829320')
        ->and($comparison->incompatibilities[0]->values[0]->rightOriginal)->toBe('123456782');
});

it('identifie deux types de clients différents comme incompatibilité actuelle', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonIndividual('Jean', 'Dupont');

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second));

    $codes = array_map(
        static fn ($incompatibility): string => $incompatibility->code,
        $comparison->incompatibilities,
    );

    expect($codes)->toContain('client_type_mismatch')
        ->and(duplicateComparisonField($comparison, 'legal_name')->state)->toBe(ClientDuplicateComparisonFieldState::MissingRight)
        ->and(duplicateComparisonField($comparison, 'first_name')->state)->toBe(ClientDuplicateComparisonFieldState::MissingLeft)
        ->and(duplicateComparisonField($comparison, 'last_name')->state)->toBe(ClientDuplicateComparisonFieldState::MissingLeft);
});

it('compare les établissements, adresses et contacts à partir des profils actuels', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonCompany('Beta SARL');

    foreach ([$first, $second] as $client) {
        ClientAddress::factory()->create([
            'client_id' => $client->getKey(),
            'line_1' => '1 rue du Test',
            'postal_code' => '75001',
            'city' => 'Paris',
            'country_code' => 'FR',
            'country' => 'France',
        ]);

        $contact = ClientContact::factory()->for($client)->create([
            'first_name' => 'Camille',
            'last_name' => 'Martin',
        ]);

        ClientContactMethod::factory()->for($contact, 'contact')->create([
            'channel' => 'email',
            'type' => 'professionnel',
            'value' => 'camille.martin@example.test',
            'is_primary' => true,
        ]);
    }

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second));

    expect(duplicateComparisonField($comparison, 'addresses')->state)->toBe(ClientDuplicateComparisonFieldState::Same)
        ->and(duplicateComparisonField($comparison, 'contacts')->state)->toBe(ClientDuplicateComparisonFieldState::Same)
        ->and(duplicateComparisonField($comparison, 'addresses')->leftOriginal)->toContain('1 rue du Test');
});

it('refuse la comparaison normale d’un client fusionné', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonCompany('Beta SARL');
    $target = duplicateComparisonCompany('Cible SARL');

    $second->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second));

    expect($comparison->state)->toBe(ClientDuplicateCandidateComparisonState::NotComparableMerged)
        ->and($comparison->isComparable())->toBeFalse()
        ->and($comparison->firstProfile)->toBeNull()
        ->and($comparison->secondProfile)->toBeNull()
        ->and($comparison->fields)->toBe([])
        ->and($comparison->incompatibilities)->toBe([])
        ->and($comparison->secondClient->merged)->toBeTrue()
        ->and($comparison->secondClient->mergedIntoClientId)->toBe((int) $target->getKey());
});

it('refuse la comparaison d’un client archivé en mode actif', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonCompany('Beta SARL');
    $second->archive();

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second), ClientComparisonMode::Active);

    expect($comparison->state)->toBe(ClientDuplicateCandidateComparisonState::NotComparableArchived)
        ->and($comparison->isComparable())->toBeFalse()
        ->and($comparison->secondClient->archived)->toBeTrue()
        ->and($comparison->secondProfile)->toBeNull()
        ->and($comparison->fields)->toBe([]);
});

it('autorise la comparaison d’un client archivé en mode archives', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonCompany('Beta SARL');
    $second->archive();

    $comparison = app(ClientDuplicateCandidateComparisonService::class)
        ->compare(duplicateComparisonCandidate($first, $second), ClientComparisonMode::Archives);

    expect($comparison->state)->toBe(ClientDuplicateCandidateComparisonState::Comparable)
        ->and($comparison->secondClient->archived)->toBeTrue()
        ->and($comparison->secondProfile)->not->toBeNull()
        ->and(duplicateComparisonField($comparison, 'legal_name')->state)->toBe(ClientDuplicateComparisonFieldState::Different);
});

it('ne fabrique ni score ni niveau lorsque les valeurs sont absentes ou invalides', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL');
    $second = duplicateComparisonCompany('Beta SARL');

    $comparison = app(ClientDuplicateCandidateComparisonService::class)->compare(
        duplicateComparisonCandidate($first, $second, [
            'score' => null,
            'level' => 'inconnu',
        ]),
    );

    expect($comparison->state)->toBe(ClientDuplicateCandidateComparisonState::Comparable)
        ->and($comparison->score)->toBeNull()
        ->and($comparison->level)->toBeNull();
});

it('conserve les raisons historiques sans les remplacer par les différences actuelles', function (): void {
    $first = duplicateComparisonCompany('Ancien Nom', '732829320');
    $second = duplicateComparisonCompany('Autre Nom', '123456782');

    $candidate = duplicateComparisonCandidate($first, $second, [
        'reasons' => [
            'schema_version' => 1,
            'fusionability' => 'not_evaluated',
        ],
    ]);

    $first->companyDetails()->firstOrFail()->update(['legal_name' => 'Nom Actuel']);

    $comparison = app(ClientDuplicateCandidateComparisonService::class)->compare($candidate);

    expect($comparison->reasons->state)->toBe(ClientDuplicateCandidateReasonsState::Available)
        ->and($comparison->reasons->fusionability)->toBe(ClientDuplicateFusionability::NotEvaluated)
        ->and($comparison->incompatibilities)->toHaveCount(1)
        ->and($comparison->incompatibilities[0]->code)->toBe('distinct_known_siren')
        ->and(duplicateComparisonField($comparison, 'legal_name')->leftOriginal)->toBe('Nom Actuel')
        ->and($comparison->reasons->state)->not->toBe(ClientDuplicateCandidateReasonsState::Unavailable);
});

it('ne modifie ni les clients ni le candidat pendant la comparaison', function (): void {
    $first = duplicateComparisonCompany('Alpha SARL', '732829320');
    $second = duplicateComparisonCompany('Beta SARL', '123456782');
    $candidate = duplicateComparisonCandidate($first, $second);

    $clientSnapshot = $first->fresh()->getAttributes();
    $candidateClientSnapshot = $second->fresh()->getAttributes();
    $candidateSnapshot = $candidate->fresh()->getAttributes();

    app(ClientDuplicateCandidateComparisonService::class)->compare($candidate);

    expect($first->fresh()->getAttributes())->toEqual($clientSnapshot)
        ->and($second->fresh()->getAttributes())->toEqual($candidateClientSnapshot)
        ->and($candidate->fresh()->getAttributes())->toEqual($candidateSnapshot);
});

it('signale une comparaison indisponible lorsque les clients sont introuvables', function (): void {
    $candidate = new ClientDuplicateCandidate([
        'client_id' => 999999,
        'candidate_client_id' => 999998,
        'level' => 'weak',
        'score' => null,
        'reasons' => [],
        'status' => ClientDuplicateCandidateStatus::Open,
        'detected_at' => now(),
    ]);

    $comparison = app(ClientDuplicateCandidateComparisonService::class)->compare($candidate);

    expect($comparison->state)->toBe(ClientDuplicateCandidateComparisonState::Unavailable)
        ->and($comparison->firstProfile)->toBeNull()
        ->and($comparison->secondProfile)->toBeNull()
        ->and($comparison->fields)->toBe([])
        ->and($comparison->firstClient->clientId)->toBe(999998)
        ->and($comparison->secondClient->clientId)->toBe(999999);
});

it('signale une comparaison indisponible lorsque les deux identifiants sont identiques', function (): void {
    $candidate = new ClientDuplicateCandidate([
        'client_id' => 42,
        'candidate_client_id' => 42,
        'level' => 'possible',
        'score' => 40,
        'reasons' => [],
        'status' => ClientDuplicateCandidateStatus::Open,
        'detected_at' => now(),
    ]);

    $comparison = app(ClientDuplicateCandidateComparisonService::class)->compare($candidate);

    expect($comparison->state)->toBe(ClientDuplicateCandidateComparisonState::Unavailable)
        ->and($comparison->fields)->toBe([]);
});
