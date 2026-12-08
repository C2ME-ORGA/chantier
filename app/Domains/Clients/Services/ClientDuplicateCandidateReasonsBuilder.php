<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientDuplicateComparedValue;
use App\Domains\Clients\Data\ClientDuplicateIncompatibility;
use App\Domains\Clients\Data\ClientDuplicateScoreContribution;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Data\ClientDuplicateSignal;
use App\Domains\Clients\Data\ClientDuplicateSignalReference;

/**
 * Serializes a scoring result into the canonical JSON payload stored in reasons.
 *
 * Score and level are deliberately excluded: their SQL columns are the source
 * of truth. Lists are sorted so equality does not depend on input collection
 * order.
 */
final class ClientDuplicateCandidateReasonsBuilder
{
    public const SCHEMA_VERSION = 1;

    /**
     * @return array<string, mixed>
     */
    public function build(ClientDuplicateScoringResult $result): array
    {
        $explanations = array_values(array_filter(
            $result->explanations,
            static fn (string $explanation): bool => ! str_starts_with($explanation, 'Score de ressemblance :'),
        ));
        sort($explanations);

        $blockingReasons = $result->blockingReasons;
        sort($blockingReasons);

        return $this->canonicalize([
            'schema_version' => self::SCHEMA_VERSION,
            'fusionability' => $result->fusionability->value,
            'blocking_reasons' => $blockingReasons,
            'explanations' => $explanations,
            'contributions' => $this->contributionArrays($result->contributions),
            'retained_signals' => $this->signalArrays($result->retainedSignals),
            'ignored_signals' => $this->signalArrays($result->ignoredSignals),
            'incompatibilities' => $this->incompatibilityArrays($result->incompatibilities),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $left
     * @param  array<string, mixed>|null  $right
     */
    public function areEqual(?array $left, ?array $right): bool
    {
        return $this->canonicalize($left ?? []) === $this->canonicalize($right ?? []);
    }

    public function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            $items = array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
            usort(
                $items,
                static fn (mixed $left, mixed $right): int => serialize($left) <=> serialize($right),
            );

            return $items;
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }

    /**
     * @param  list<ClientDuplicateScoreContribution>  $contributions
     * @return list<array<string, mixed>>
     */
    private function contributionArrays(array $contributions): array
    {
        $items = array_map(
            static fn (ClientDuplicateScoreContribution $contribution): array => [
                'family' => $contribution->family->value,
                'raw_score' => $contribution->rawScore,
                'score' => $contribution->score,
                'cap' => $contribution->cap,
                'included_signal_codes' => $contribution->includedSignalCodes,
                'ignored_signal_codes' => $contribution->ignoredSignalCodes,
                'explanation' => $contribution->explanation,
            ],
            $contributions,
        );

        usort($items, static fn (array $left, array $right): int => $left['family'] <=> $right['family']);

        return $items;
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     * @return list<array<string, mixed>>
     */
    private function signalArrays(array $signals): array
    {
        $items = array_map(
            fn (ClientDuplicateSignal $signal): array => [
                'code' => $signal->code,
                'category' => $signal->category->value,
                'description' => $signal->description,
                'strength' => $signal->strength->value,
                'left' => $this->referenceArray($signal->left),
                'right' => $this->referenceArray($signal->right),
                'values' => $this->comparedValueArrays($signal->values),
            ],
            $signals,
        );

        usort(
            $items,
            static fn (array $left, array $right): int => serialize($left) <=> serialize($right),
        );

        return $items;
    }

    /**
     * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
     * @return list<array<string, mixed>>
     */
    private function incompatibilityArrays(array $incompatibilities): array
    {
        $items = array_map(
            fn (ClientDuplicateIncompatibility $incompatibility): array => [
                'code' => $incompatibility->code,
                'description' => $incompatibility->description,
                'left' => $this->referenceArray($incompatibility->left),
                'right' => $this->referenceArray($incompatibility->right),
                'values' => $this->comparedValueArrays($incompatibility->values),
            ],
            $incompatibilities,
        );

        usort(
            $items,
            static fn (array $left, array $right): int => serialize($left) <=> serialize($right),
        );

        return $items;
    }

    /**
     * @param  list<ClientDuplicateComparedValue>  $values
     * @return list<array<string, mixed>>
     */
    private function comparedValueArrays(array $values): array
    {
        $items = array_map(
            static fn (ClientDuplicateComparedValue $value): array => [
                'field' => $value->field,
                'left_original' => $value->leftOriginal,
                'left_normalized' => $value->leftNormalized,
                'right_original' => $value->rightOriginal,
                'right_normalized' => $value->rightNormalized,
            ],
            $values,
        );

        usort($items, static fn (array $left, array $right): int => serialize($left) <=> serialize($right));

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function referenceArray(ClientDuplicateSignalReference $reference): array
    {
        return [
            'client_id' => $reference->clientId,
            'record_type' => $reference->recordType,
            'record_id' => $reference->recordId,
            'owner_type' => $reference->ownerType,
            'owner_id' => $reference->ownerId,
        ];
    }
}
