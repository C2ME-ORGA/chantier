<?php

use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateIncompatibility;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Data\ClientDuplicatePair;
use App\Domains\Clients\Data\ClientDuplicateScoreFamily;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Data\ClientDuplicateSignal;
use App\Domains\Clients\Data\ClientDuplicateSignalCategory;
use App\Domains\Clients\Data\ClientDuplicateSignalReference;
use App\Domains\Clients\Data\ClientDuplicateSignalStrength;
use App\Domains\Clients\Services\ClientDuplicateScoringService;
use Illuminate\Support\Facades\DB;

function scoringProfile(int $clientId): ClientComparisonProfile
{
    return new ClientComparisonProfile(
        clientId: $clientId,
        clientType: 'company',
        reference: 'CLI-'.$clientId,
        archived: false,
        merged: false,
        mergedIntoClientId: null,
        legalName: null,
        legalNameNormalized: null,
        legalNameWithoutLegalForm: null,
        tradeName: null,
        tradeNameNormalized: null,
        legalForm: null,
        siren: null,
        normalizedSiren: null,
        vatNumber: null,
        normalizedVatNumber: null,
        website: null,
        firstName: null,
        firstNameNormalized: null,
        lastName: null,
        lastNameNormalized: null,
        establishments: [],
        addresses: [],
        contacts: [],
    );
}

function scoringSignal(
    string $code,
    ClientDuplicateSignalCategory $category,
    int $leftClientId = 1,
    int $rightClientId = 2,
    ?string $description = null,
): ClientDuplicateSignal {
    return new ClientDuplicateSignal(
        code: $code,
        category: $category,
        description: $description ?? $code,
        strength: ClientDuplicateSignalStrength::Strong,
        left: new ClientDuplicateSignalReference($leftClientId, 'client', $leftClientId, 'client', $leftClientId),
        right: new ClientDuplicateSignalReference($rightClientId, 'client', $rightClientId, 'client', $rightClientId),
        values: [],
    );
}

/**
 * @param  list<ClientDuplicateSignal>  $signals
 * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
 */
function scoringPair(array $signals, array $incompatibilities = []): ClientDuplicatePair
{
    return new ClientDuplicatePair(
        firstClientId: 1,
        secondClientId: 2,
        firstProfile: scoringProfile(1),
        secondProfile: scoringProfile(2),
        signals: $signals,
        incompatibilities: $incompatibilities,
    );
}

function scoringIncompatibility(
    string $code = 'distinct_known_siren',
    string $description = 'Les deux sociétés ont des SIREN connus différents et ne sont pas fusionnables.',
): ClientDuplicateIncompatibility {
    return new ClientDuplicateIncompatibility(
        code: $code,
        description: $description,
        left: new ClientDuplicateSignalReference(1, 'client', 1, 'client', 1),
        right: new ClientDuplicateSignalReference(2, 'client', 2, 'client', 2),
        values: [],
    );
}

/**
 * @param  list<ClientDuplicateSignal>  $signals
 * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
 */
function scoreDuplicatePair(array $signals, array $incompatibilities = []): ClientDuplicateScoringResult
{
    return app(ClientDuplicateScoringService::class)->score(scoringPair($signals, $incompatibilities));
}

it('retourne un score nul et une fusion non évaluée sans signal', function (): void {
    $result = scoreDuplicatePair([]);

    expect($result->score)->toBe(0)
        ->and($result->level)->toBe(ClientDuplicateLevel::Weak)
        ->and($result->contributions)->toBe([])
        ->and($result->retainedSignals)->toBe([])
        ->and($result->ignoredSignals)->toBe([])
        ->and($result->fusionability)->toBe(ClientDuplicateFusionability::NotEvaluated)
        ->and($result->explanations)->not->toBe([]);
});

it('attribue le poids SIREN sans qualifier automatiquement le doublon de certain', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('legal_identifier.siren.same', ClientDuplicateSignalCategory::LegalIdentifier),
    ]);

    expect($result->score)->toBe(40)
        ->and($result->level)->toBe(ClientDuplicateLevel::Possible)
        ->and($result->contributions)->toHaveCount(1)
        ->and($result->contributions[0]->family)->toBe(ClientDuplicateScoreFamily::LegalIdentifier)
        ->and($result->contributions[0]->rawScore)->toBe(40)
        ->and($result->contributions[0]->score)->toBe(40)
        ->and($result->fusionability)->toBe(ClientDuplicateFusionability::EligibleForReview)
        ->and($result->blockingReasons)->toBe([])
        ->and($result->explanations)->toContain('Un SIREN identique est un indice de rapprochement, pas une autorisation de fusion.');
});

it('plafonne la famille des identifiants légaux', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('legal_identifier.siren.same', ClientDuplicateSignalCategory::LegalIdentifier),
        scoringSignal('legal_identifier.vat_number.same', ClientDuplicateSignalCategory::LegalIdentifier),
        scoringSignal('legal_identifier.siret.same', ClientDuplicateSignalCategory::LegalIdentifier),
    ]);

    expect($result->score)->toBe(60)
        ->and($result->level)->toBe(ClientDuplicateLevel::Possible)
        ->and($result->contributions[0]->rawScore)->toBe(85)
        ->and($result->contributions[0]->score)->toBe(60)
        ->and($result->contributions[0]->cap)->toBe(60)
        ->and($result->retainedSignals)->toHaveCount(3);
});

it('ne multiplie pas les points pour plusieurs SIRET identiques', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('legal_identifier.siret.same', ClientDuplicateSignalCategory::LegalIdentifier),
        scoringSignal('legal_identifier.siret.same', ClientDuplicateSignalCategory::LegalIdentifier),
    ]);

    expect($result->score)->toBe(20)
        ->and($result->retainedSignals)->toHaveCount(1)
        ->and($result->ignoredSignals)->toHaveCount(1)
        ->and($result->contributions[0]->ignoredSignalCodes)->toContain('legal_identifier.siret.same');
});

it('traite la raison sociale complète et sa variante sans forme juridique comme corrélées', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('company_name.legal_name.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('company_name.legal_name_without_legal_form.same', ClientDuplicateSignalCategory::CompanyName),
    ]);

    expect($result->score)->toBe(25)
        ->and($result->contributions[0]->rawScore)->toBe(25)
        ->and($result->retainedSignals)->toHaveCount(1)
        ->and($result->ignoredSignals)->toHaveCount(1)
        ->and($result->contributions[0]->includedSignalCodes)->toBe(['company_name.legal_name_without_legal_form.same']);
});

it('cumule les noms de société sans multiplier les établissements', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('company_name.legal_name_without_legal_form.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('trade_name.same', ClientDuplicateSignalCategory::TradeName),
        scoringSignal('establishment.name.same', ClientDuplicateSignalCategory::Establishment),
        scoringSignal('establishment.name.same', ClientDuplicateSignalCategory::Establishment),
    ]);

    expect($result->score)->toBe(45)
        ->and($result->contributions[0]->rawScore)->toBe(45)
        ->and($result->contributions[0]->score)->toBe(45)
        ->and($result->retainedSignals)->toHaveCount(3)
        ->and($result->ignoredSignals)->toHaveCount(1);
});

it('ne cumule pas intégralement adresse complète, localité et ligne seule', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('address.full.same', ClientDuplicateSignalCategory::Address),
        scoringSignal('address.locality.same', ClientDuplicateSignalCategory::Address),
        scoringSignal('address.line1.same', ClientDuplicateSignalCategory::Address),
    ]);

    expect($result->score)->toBe(12)
        ->and($result->contributions[0]->rawScore)->toBe(12)
        ->and($result->retainedSignals)->toHaveCount(1)
        ->and($result->ignoredSignals)->toHaveCount(2)
        ->and($result->contributions[0]->includedSignalCodes)->toBe(['address.full.same']);
});

it('plafonne les e-mails et téléphones multiples', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email),
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email),
        scoringSignal('phone.same', ClientDuplicateSignalCategory::Phone),
        scoringSignal('phone.same', ClientDuplicateSignalCategory::Phone),
    ]);

    expect($result->score)->toBe(23)
        ->and($result->contributions)->toHaveCount(2)
        ->and($result->retainedSignals)->toHaveCount(2)
        ->and($result->ignoredSignals)->toHaveCount(2);
});

it('ne cumule pas identité complète, prénom et nom d’un particulier', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('person_identity.first_name.same', ClientDuplicateSignalCategory::PersonIdentity),
        scoringSignal('person_identity.last_name.same', ClientDuplicateSignalCategory::PersonIdentity),
        scoringSignal('person_identity.full_name.same', ClientDuplicateSignalCategory::PersonIdentity),
    ]);

    expect($result->score)->toBe(35)
        ->and($result->contributions[0]->rawScore)->toBe(35)
        ->and($result->retainedSignals)->toHaveCount(1)
        ->and($result->ignoredSignals)->toHaveCount(2)
        ->and($result->contributions[0]->includedSignalCodes)->toBe(['person_identity.full_name.same']);
});

it('cumule identité, adresse, e-mail et téléphone sans dépasser les plafonds', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('person_identity.full_name.same', ClientDuplicateSignalCategory::PersonIdentity),
        scoringSignal('address.full.same', ClientDuplicateSignalCategory::Address),
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email),
        scoringSignal('phone.same', ClientDuplicateSignalCategory::Phone),
    ]);

    expect($result->score)->toBe(70)
        ->and($result->level)->toBe(ClientDuplicateLevel::Probable)
        ->and($result->fusionability)->toBe(ClientDuplicateFusionability::EligibleForReview);
});

it('plafonne le score global à 100', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('legal_identifier.siren.same', ClientDuplicateSignalCategory::LegalIdentifier),
        scoringSignal('legal_identifier.vat_number.same', ClientDuplicateSignalCategory::LegalIdentifier),
        scoringSignal('legal_identifier.siret.same', ClientDuplicateSignalCategory::LegalIdentifier),
        scoringSignal('company_name.legal_name_without_legal_form.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('trade_name.same', ClientDuplicateSignalCategory::TradeName),
        scoringSignal('establishment.name.same', ClientDuplicateSignalCategory::Establishment),
        scoringSignal('address.full.same', ClientDuplicateSignalCategory::Address),
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email),
        scoringSignal('phone.same', ClientDuplicateSignalCategory::Phone),
        scoringSignal('website.same', ClientDuplicateSignalCategory::Website),
    ]);

    expect($result->score)->toBe(100)
        ->and($result->level)->toBe(ClientDuplicateLevel::Certain)
        ->and($result->contributions)->not->toBe([]);
});

it('produit un résultat identique quel que soit l’ordre des signaux', function (): void {
    $signals = [
        scoringSignal('address.line1.same', ClientDuplicateSignalCategory::Address),
        scoringSignal('address.locality.same', ClientDuplicateSignalCategory::Address),
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email, description: 'email-b'),
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email, description: 'email-a'),
        scoringSignal('company_name.legal_name.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('company_name.legal_name_without_legal_form.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('person_identity.full_name.same', ClientDuplicateSignalCategory::PersonIdentity),
    ];

    $reference = scoreDuplicatePair($signals);

    foreach ([
        array_reverse($signals),
        [$signals[3], $signals[0], $signals[6], $signals[1], $signals[5], $signals[2], $signals[4]],
        [$signals[6], $signals[5], $signals[4], $signals[3], $signals[2], $signals[1], $signals[0]],
    ] as $permutation) {
        $result = scoreDuplicatePair($permutation);

        expect($result->score)->toBe($reference->score)
            ->and($result->level)->toBe($reference->level)
            ->and($result->fusionability)->toBe($reference->fusionability)
            ->and($result->contributions)->toEqual($reference->contributions)
            ->and($result->retainedSignals)->toEqual($reference->retainedSignals)
            ->and($result->ignoredSignals)->toEqual($reference->ignoredSignals)
            ->and($result->explanations)->toBe($reference->explanations);
    }
});

it('départage les poids égaux par priorité configurée', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('address.line1.same', ClientDuplicateSignalCategory::Address),
        scoringSignal('address.locality.same', ClientDuplicateSignalCategory::Address),
    ]);

    expect($result->retainedSignals)->toHaveCount(1)
        ->and($result->retainedSignals[0]->code)->toBe('address.locality.same')
        ->and($result->ignoredSignals)->toHaveCount(1)
        ->and($result->ignoredSignals[0]->code)->toBe('address.line1.same');
});

it('départage les poids et priorités égaux par ordre alphabétique du code', function (): void {
    config([
        'clients.duplicates.signals' => [
            'test.beta.same' => [
                'family' => 'company_name',
                'criterion' => 'test.tie',
                'weight' => 10,
                'priority' => 0,
            ],
            'test.alpha.same' => [
                'family' => 'company_name',
                'criterion' => 'test.tie',
                'weight' => 10,
                'priority' => 0,
            ],
        ],
        'clients.duplicates.family_caps' => [
            'company_name' => 100,
        ],
    ]);

    $result = scoreDuplicatePair([
        scoringSignal('test.beta.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('test.alpha.same', ClientDuplicateSignalCategory::CompanyName),
    ]);

    expect($result->score)->toBe(10)
        ->and($result->retainedSignals[0]->code)->toBe('test.alpha.same')
        ->and($result->ignoredSignals[0]->code)->toBe('test.beta.same');
});

it('départage les signaux strictement identiques par une signature canonique', function (): void {
    $signalB = scoringSignal('email.same', ClientDuplicateSignalCategory::Email, description: 'B');
    $signalA = scoringSignal('email.same', ClientDuplicateSignalCategory::Email, description: 'A');

    $first = scoreDuplicatePair([$signalB, $signalA]);
    $second = scoreDuplicatePair([$signalA, $signalB]);

    expect($first->retainedSignals[0]->description)->toBe('A')
        ->and($second->retainedSignals[0]->description)->toBe('A')
        ->and($first->ignoredSignals[0]->description)->toBe('B')
        ->and($second->ignoredSignals[0]->description)->toBe('B');
});

it('classe correctement les valeurs limites des seuils', function (int $weight, ClientDuplicateLevel $level): void {
    config([
        'clients.duplicates.signals' => [
            'email.same' => [
                'family' => 'email',
                'criterion' => 'email',
                'weight' => $weight,
            ],
        ],
        'clients.duplicates.family_caps' => [
            'email' => 100,
        ],
        'clients.duplicates.thresholds' => [
            'certain' => 90,
            'probable' => 70,
            'possible' => 40,
        ],
    ]);

    $result = $weight === 0
        ? scoreDuplicatePair([])
        : scoreDuplicatePair([
            scoringSignal('email.same', ClientDuplicateSignalCategory::Email),
        ]);

    expect($result->score)->toBe($weight)
        ->and($result->level)->toBe($level);
})->with([
    'zero' => [0, ClientDuplicateLevel::Weak],
    'weak upper bound' => [39, ClientDuplicateLevel::Weak],
    'possible lower bound' => [40, ClientDuplicateLevel::Possible],
    'possible upper bound' => [69, ClientDuplicateLevel::Possible],
    'probable lower bound' => [70, ClientDuplicateLevel::Probable],
    'probable upper bound' => [89, ClientDuplicateLevel::Probable],
    'certain lower bound' => [90, ClientDuplicateLevel::Certain],
    'maximum' => [100, ClientDuplicateLevel::Certain],
]);

it('bloque la fusion pour deux SIREN connus différents tout en conservant le score', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('company_name.legal_name_without_legal_form.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('trade_name.same', ClientDuplicateSignalCategory::TradeName),
        scoringSignal('establishment.name.same', ClientDuplicateSignalCategory::Establishment),
        scoringSignal('address.full.same', ClientDuplicateSignalCategory::Address),
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email),
        scoringSignal('phone.same', ClientDuplicateSignalCategory::Phone),
        scoringSignal('website.same', ClientDuplicateSignalCategory::Website),
    ], [
        scoringIncompatibility(),
    ]);

    expect($result->score)->toBe(88)
        ->and($result->level)->toBe(ClientDuplicateLevel::Probable)
        ->and($result->fusionability)->toBe(ClientDuplicateFusionability::Blocked)
        ->and($result->blockingReasons)->toHaveCount(1)
        ->and($result->incompatibilities)->toHaveCount(1);
});

it('bloque la fusion pour des types de clients différents', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('company_name.legal_name.same', ClientDuplicateSignalCategory::CompanyName),
    ], [
        scoringIncompatibility(
            'client_type_mismatch',
            'Une société et un particulier ne peuvent pas être fusionnés.',
        ),
    ]);

    expect($result->fusionability)->toBe(ClientDuplicateFusionability::Blocked)
        ->and($result->blockingReasons)->toBe(['Une société et un particulier ne peuvent pas être fusionnés.'])
        ->and($result->score)->toBe(20);
});

it('ne bloque pas une fusion lorsque le SIREN est absent', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('company_name.legal_name_without_legal_form.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email),
    ]);

    expect($result->fusionability)->toBe(ClientDuplicateFusionability::EligibleForReview)
        ->and($result->blockingReasons)->toBe([]);
});

it('ignore un signal inconnu sans modifier le score', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('future.approximate_signal', ClientDuplicateSignalCategory::CompanyName),
    ]);

    expect($result->score)->toBe(0)
        ->and($result->retainedSignals)->toBe([])
        ->and($result->ignoredSignals)->toHaveCount(1);
});

it('ne persiste aucun candidat pendant le scoring', function (): void {
    $before = DB::table('client_duplicate_candidates')->count();

    scoreDuplicatePair([
        scoringSignal('company_name.legal_name.same', ClientDuplicateSignalCategory::CompanyName),
        scoringSignal('email.same', ClientDuplicateSignalCategory::Email),
    ]);

    expect(DB::table('client_duplicate_candidates')->count())->toBe($before);
});

it('expose des contributions explicables avec plafonds', function (): void {
    $result = scoreDuplicatePair([
        scoringSignal('legal_identifier.siren.same', ClientDuplicateSignalCategory::LegalIdentifier),
        scoringSignal('legal_identifier.vat_number.same', ClientDuplicateSignalCategory::LegalIdentifier),
        scoringSignal('legal_identifier.siret.same', ClientDuplicateSignalCategory::LegalIdentifier),
    ]);

    $contribution = $result->contributions[0];

    expect($contribution->family)->toBe(ClientDuplicateScoreFamily::LegalIdentifier)
        ->and($contribution->explanation)->toContain('plafond de 60 appliqué')
        ->and($contribution->includedSignalCodes)->toHaveCount(3);
});
