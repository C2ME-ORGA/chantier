<?php

namespace App\Domains\Clients\Data;

use App\Domains\Clients\Services\ClientDuplicateCandidateReasonsBuilder;

/**
 * Read-only decoding of the historical duplicate detection reasons.
 *
 * The payload is an immutable snapshot written by
 * ClientDuplicateCandidateReasonsBuilder. Missing, empty, malformed or
 * unsupported payloads are reported through the state instead of failing.
 */
final readonly class ClientDuplicateCandidateReasons
{
    /**
     * @param  list<string>  $blockingReasons
     * @param  list<string>  $explanations
     * @param  list<ClientDuplicateScoreContribution>  $contributions
     * @param  list<ClientDuplicateSignal>  $retainedSignals
     * @param  list<ClientDuplicateSignal>  $ignoredSignals
     * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
     */
    public function __construct(
        public ClientDuplicateCandidateReasonsState $state,
        public ?int $schemaVersion,
        public ?ClientDuplicateFusionability $fusionability,
        public array $blockingReasons,
        public array $explanations,
        public array $contributions,
        public array $retainedSignals,
        public array $ignoredSignals,
        public array $incompatibilities,
    ) {}

    public static function fromArray(mixed $reasons): self
    {
        if ($reasons === null || $reasons === []) {
            return self::unavailable(ClientDuplicateCandidateReasonsState::Unavailable);
        }

        if (! is_array($reasons) || array_is_list($reasons)) {
            return self::unavailable(ClientDuplicateCandidateReasonsState::Invalid);
        }

        $schemaVersion = self::integerValue($reasons['schema_version'] ?? null);

        if ($schemaVersion !== ClientDuplicateCandidateReasonsBuilder::SCHEMA_VERSION) {
            return self::unavailable(
                ClientDuplicateCandidateReasonsState::UnsupportedVersion,
                $schemaVersion,
            );
        }

        return new self(
            state: ClientDuplicateCandidateReasonsState::Available,
            schemaVersion: $schemaVersion,
            fusionability: self::fusionability($reasons['fusionability'] ?? null),
            blockingReasons: self::stringList($reasons['blocking_reasons'] ?? null),
            explanations: self::stringList($reasons['explanations'] ?? null),
            contributions: self::contributions($reasons['contributions'] ?? null),
            retainedSignals: self::signals($reasons['retained_signals'] ?? null),
            ignoredSignals: self::signals($reasons['ignored_signals'] ?? null),
            incompatibilities: self::incompatibilities($reasons['incompatibilities'] ?? null),
        );
    }

    public function isAvailable(): bool
    {
        return $this->state === ClientDuplicateCandidateReasonsState::Available;
    }

    private static function unavailable(
        ClientDuplicateCandidateReasonsState $state,
        ?int $schemaVersion = null,
    ): self {
        return new self(
            state: $state,
            schemaVersion: $schemaVersion,
            fusionability: null,
            blockingReasons: [],
            explanations: [],
            contributions: [],
            retainedSignals: [],
            ignoredSignals: [],
            incompatibilities: [],
        );
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $item) {
            if (is_string($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @return list<ClientDuplicateScoreContribution>
     */
    private static function contributions(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $family = self::scoreFamily($entry['family'] ?? null);
            $rawScore = self::integerValue($entry['raw_score'] ?? null);
            $score = self::integerValue($entry['score'] ?? null);
            $cap = self::integerValue($entry['cap'] ?? null);
            $explanation = self::nonEmptyString($entry['explanation'] ?? null);

            if ($family === null || $rawScore === null || $score === null || $cap === null || $explanation === null) {
                continue;
            }

            $items[] = new ClientDuplicateScoreContribution(
                family: $family,
                rawScore: $rawScore,
                score: $score,
                cap: $cap,
                includedSignalCodes: self::stringList($entry['included_signal_codes'] ?? null),
                ignoredSignalCodes: self::stringList($entry['ignored_signal_codes'] ?? null),
                explanation: $explanation,
            );
        }

        return $items;
    }

    /**
     * @return list<ClientDuplicateSignal>
     */
    private static function signals(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $code = self::nonEmptyString($entry['code'] ?? null);
            $category = self::signalCategory($entry['category'] ?? null);
            $description = self::nonEmptyString($entry['description'] ?? null);
            $strength = self::signalStrength($entry['strength'] ?? null);
            $left = self::reference($entry['left'] ?? null);
            $right = self::reference($entry['right'] ?? null);

            if ($code === null || $category === null || $description === null || $strength === null || $left === null || $right === null) {
                continue;
            }

            $items[] = new ClientDuplicateSignal(
                code: $code,
                category: $category,
                description: $description,
                strength: $strength,
                left: $left,
                right: $right,
                values: self::comparedValues($entry['values'] ?? null),
            );
        }

        return $items;
    }

    /**
     * @return list<ClientDuplicateIncompatibility>
     */
    private static function incompatibilities(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $code = self::nonEmptyString($entry['code'] ?? null);
            $description = self::nonEmptyString($entry['description'] ?? null);
            $left = self::reference($entry['left'] ?? null);
            $right = self::reference($entry['right'] ?? null);

            if ($code === null || $description === null || $left === null || $right === null) {
                continue;
            }

            $items[] = new ClientDuplicateIncompatibility(
                code: $code,
                description: $description,
                left: $left,
                right: $right,
                values: self::comparedValues($entry['values'] ?? null),
            );
        }

        return $items;
    }

    /**
     * @return list<ClientDuplicateComparedValue>
     */
    private static function comparedValues(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $field = self::nonEmptyString($entry['field'] ?? null);

            if ($field === null) {
                continue;
            }

            $items[] = new ClientDuplicateComparedValue(
                field: $field,
                leftOriginal: self::nullableString($entry['left_original'] ?? null),
                leftNormalized: self::nullableString($entry['left_normalized'] ?? null),
                rightOriginal: self::nullableString($entry['right_original'] ?? null),
                rightNormalized: self::nullableString($entry['right_normalized'] ?? null),
            );
        }

        return $items;
    }

    private static function reference(mixed $value): ?ClientDuplicateSignalReference
    {
        if (! is_array($value)) {
            return null;
        }

        $clientId = self::integerValue($value['client_id'] ?? null);
        $recordType = self::nonEmptyString($value['record_type'] ?? null);

        if ($clientId === null || $recordType === null) {
            return null;
        }

        return new ClientDuplicateSignalReference(
            clientId: $clientId,
            recordType: $recordType,
            recordId: self::nullableInteger($value['record_id'] ?? null),
            ownerType: self::nullableString($value['owner_type'] ?? null),
            ownerId: self::nullableInteger($value['owner_id'] ?? null),
        );
    }

    private static function fusionability(mixed $value): ?ClientDuplicateFusionability
    {
        return is_string($value) ? ClientDuplicateFusionability::tryFrom($value) : null;
    }

    private static function scoreFamily(mixed $value): ?ClientDuplicateScoreFamily
    {
        return is_string($value) ? ClientDuplicateScoreFamily::tryFrom($value) : null;
    }

    private static function signalCategory(mixed $value): ?ClientDuplicateSignalCategory
    {
        return is_string($value) ? ClientDuplicateSignalCategory::tryFrom($value) : null;
    }

    private static function signalStrength(mixed $value): ?ClientDuplicateSignalStrength
    {
        return is_string($value) ? ClientDuplicateSignalStrength::tryFrom($value) : null;
    }

    private static function integerValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    private static function nullableInteger(mixed $value): ?int
    {
        return $value === null ? null : self::integerValue($value);
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return $value;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
