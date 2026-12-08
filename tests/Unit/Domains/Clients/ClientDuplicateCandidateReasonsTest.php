<?php

use App\Domains\Clients\Data\ClientDuplicateCandidateReasons;
use App\Domains\Clients\Data\ClientDuplicateCandidateReasonsState;
use App\Domains\Clients\Data\ClientDuplicateComparedValue;
use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateIncompatibility;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Data\ClientDuplicateScoreContribution;
use App\Domains\Clients\Data\ClientDuplicateScoreFamily;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Data\ClientDuplicateSignal;
use App\Domains\Clients\Data\ClientDuplicateSignalCategory;
use App\Domains\Clients\Data\ClientDuplicateSignalReference;
use App\Domains\Clients\Data\ClientDuplicateSignalStrength;
use App\Domains\Clients\Services\ClientDuplicateCandidateReasonsBuilder;

it('décode un historique de schéma v1 complet', function (): void {
    $payload = [
        'schema_version' => 1,
        'fusionability' => 'blocked',
        'blocking_reasons' => ['Les deux sociétés ont des SIREN connus différents.'],
        'explanations' => ['Explication historique.'],
        'contributions' => [[
            'family' => 'legal_identifier',
            'raw_score' => 65,
            'score' => 60,
            'cap' => 60,
            'included_signal_codes' => ['legal_identifier.siren.same'],
            'ignored_signal_codes' => [],
            'explanation' => 'Identifiants légaux : 60 points retenus sur 65 bruts.',
        ]],
        'retained_signals' => [[
            'code' => 'legal_identifier.siren.same',
            'category' => 'legal_identifier',
            'description' => 'Les deux sociétés ont le même SIREN.',
            'strength' => 'strong',
            'left' => [
                'client_id' => 1,
                'record_type' => 'client',
                'record_id' => 1,
                'owner_type' => 'client',
                'owner_id' => 1,
            ],
            'right' => [
                'client_id' => 2,
                'record_type' => 'client',
                'record_id' => 2,
                'owner_type' => 'client',
                'owner_id' => 2,
            ],
            'values' => [[
                'field' => 'siren',
                'left_original' => '732829320',
                'left_normalized' => '732829320',
                'right_original' => '732829320',
                'right_normalized' => '732829320',
            ]],
        ]],
        'ignored_signals' => [],
        'incompatibilities' => [[
            'code' => 'distinct_known_siren',
            'description' => 'Les deux sociétés ont des SIREN connus différents et ne sont pas fusionnables.',
            'left' => [
                'client_id' => 1,
                'record_type' => 'client',
                'record_id' => 1,
                'owner_type' => 'client',
                'owner_id' => 1,
            ],
            'right' => [
                'client_id' => 2,
                'record_type' => 'client',
                'record_id' => 2,
                'owner_type' => 'client',
                'owner_id' => 2,
            ],
            'values' => [[
                'field' => 'siren',
                'left_original' => '732829320',
                'left_normalized' => '732829320',
                'right_original' => '123456782',
                'right_normalized' => '123456782',
            ]],
        ]],
    ];

    $reasons = ClientDuplicateCandidateReasons::fromArray($payload);

    expect($reasons->state)->toBe(ClientDuplicateCandidateReasonsState::Available)
        ->and($reasons->isAvailable())->toBeTrue()
        ->and($reasons->schemaVersion)->toBe(1)
        ->and($reasons->fusionability)->toBe(ClientDuplicateFusionability::Blocked)
        ->and($reasons->blockingReasons)->toBe(['Les deux sociétés ont des SIREN connus différents.'])
        ->and($reasons->explanations)->toBe(['Explication historique.'])
        ->and($reasons->contributions)->toHaveCount(1)
        ->and($reasons->contributions[0])->toBeInstanceOf(ClientDuplicateScoreContribution::class)
        ->and($reasons->contributions[0]->family)->toBe(ClientDuplicateScoreFamily::LegalIdentifier)
        ->and($reasons->retainedSignals)->toHaveCount(1)
        ->and($reasons->retainedSignals[0])->toBeInstanceOf(ClientDuplicateSignal::class)
        ->and($reasons->retainedSignals[0]->category)->toBe(ClientDuplicateSignalCategory::LegalIdentifier)
        ->and($reasons->retainedSignals[0]->strength)->toBe(ClientDuplicateSignalStrength::Strong)
        ->and($reasons->retainedSignals[0]->values[0])->toBeInstanceOf(ClientDuplicateComparedValue::class)
        ->and($reasons->incompatibilities)->toHaveCount(1)
        ->and($reasons->incompatibilities[0])->toBeInstanceOf(ClientDuplicateIncompatibility::class)
        ->and($reasons->incompatibilities[0]->code)->toBe('distinct_known_siren');
});

it('signale un historique indisponible pour des raisons nulles ou vides', function (mixed $payload): void {
    $reasons = ClientDuplicateCandidateReasons::fromArray($payload);

    expect($reasons->state)->toBe(ClientDuplicateCandidateReasonsState::Unavailable)
        ->and($reasons->isAvailable())->toBeFalse()
        ->and($reasons->schemaVersion)->toBeNull()
        ->and($reasons->fusionability)->toBeNull()
        ->and($reasons->blockingReasons)->toBe([])
        ->and($reasons->explanations)->toBe([])
        ->and($reasons->contributions)->toBe([])
        ->and($reasons->retainedSignals)->toBe([])
        ->and($reasons->ignoredSignals)->toBe([])
        ->and($reasons->incompatibilities)->toBe([]);
})->with([
    'null' => [null],
    'tableau vide' => [[]],
]);

it('signale un historique non interprétable pour une version absente ou inconnue', function (mixed $payload, ?int $expectedVersion): void {
    $reasons = ClientDuplicateCandidateReasons::fromArray($payload);

    expect($reasons->state)->toBe(ClientDuplicateCandidateReasonsState::UnsupportedVersion)
        ->and($reasons->isAvailable())->toBeFalse()
        ->and($reasons->schemaVersion)->toBe($expectedVersion)
        ->and($reasons->fusionability)->toBeNull();
})->with([
    'version absente' => [['fusionability' => 'eligible_for_review'], null],
    'version inconnue' => [['schema_version' => 99, 'fusionability' => 'eligible_for_review'], 99],
    'version non numérique' => [['schema_version' => 'v1', 'fusionability' => 'eligible_for_review'], null],
]);

it('signale une structure racine malformée sans erreur fatale', function (mixed $payload): void {
    $reasons = ClientDuplicateCandidateReasons::fromArray($payload);

    expect($reasons->state)->toBe(ClientDuplicateCandidateReasonsState::Invalid)
        ->and($reasons->isAvailable())->toBeFalse();
})->with([
    'chaîne' => ['historique'],
    'liste' => [[1, 2, 3]],
    'nombre' => [42],
]);

it('tolère un historique incomplet ou partiellement malformé', function (): void {
    $reasons = ClientDuplicateCandidateReasons::fromArray([
        'schema_version' => 1,
        'fusionability' => 'valeur_inconnue',
        'blocking_reasons' => 'pas une liste',
        'explanations' => ['Explication', 42],
        'contributions' => 'pas une liste',
        'retained_signals' => [
            ['code' => 'signal.incomplet'],
            'pas un tableau',
        ],
        'ignored_signals' => null,
        'incompatibilities' => [
            ['code' => 'incompatibilite.incomplete'],
        ],
    ]);

    expect($reasons->state)->toBe(ClientDuplicateCandidateReasonsState::Available)
        ->and($reasons->fusionability)->toBeNull()
        ->and($reasons->blockingReasons)->toBe([])
        ->and($reasons->explanations)->toBe(['Explication'])
        ->and($reasons->contributions)->toBe([])
        ->and($reasons->retainedSignals)->toBe([])
        ->and($reasons->ignoredSignals)->toBe([])
        ->and($reasons->incompatibilities)->toBe([]);
});

it('reste compatible avec le payload produit par le constructeur de raisons', function (): void {
    $result = new ClientDuplicateScoringResult(
        firstClientId: 1,
        secondClientId: 2,
        score: 80,
        level: ClientDuplicateLevel::Probable,
        contributions: [
            new ClientDuplicateScoreContribution(
                family: ClientDuplicateScoreFamily::CompanyName,
                rawScore: 25,
                score: 20,
                cap: 45,
                includedSignalCodes: ['company_name.legal_name.same'],
                ignoredSignalCodes: [],
                explanation: 'Noms de société : 20 points retenus sur 25 bruts.',
            ),
        ],
        retainedSignals: [
            new ClientDuplicateSignal(
                code: 'company_name.legal_name.same',
                category: ClientDuplicateSignalCategory::CompanyName,
                description: 'Les deux sociétés ont la même raison sociale normalisée.',
                strength: ClientDuplicateSignalStrength::Strong,
                left: new ClientDuplicateSignalReference(1, 'client', 1, 'client', 1),
                right: new ClientDuplicateSignalReference(2, 'client', 2, 'client', 2),
                values: [
                    new ClientDuplicateComparedValue('legal_name', 'ACME SARL', 'acme sarl', 'acme sarl', 'acme sarl'),
                ],
            ),
        ],
        ignoredSignals: [],
        incompatibilities: [],
        fusionability: ClientDuplicateFusionability::EligibleForReview,
        blockingReasons: [],
        explanations: [
            'Score de ressemblance : 80/100 (Probable).',
            'Aucune incompatibilité bloquante.',
        ],
    );

    $reasons = ClientDuplicateCandidateReasons::fromArray(
        (new ClientDuplicateCandidateReasonsBuilder)->build($result),
    );

    expect($reasons->state)->toBe(ClientDuplicateCandidateReasonsState::Available)
        ->and($reasons->fusionability)->toBe(ClientDuplicateFusionability::EligibleForReview)
        ->and($reasons->contributions)->toHaveCount(1)
        ->and($reasons->retainedSignals)->toHaveCount(1)
        ->and($reasons->explanations)->toBe(['Aucune incompatibilité bloquante.']);
});
