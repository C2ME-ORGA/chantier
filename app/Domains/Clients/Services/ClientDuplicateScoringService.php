<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Data\ClientDuplicatePair;
use App\Domains\Clients\Data\ClientDuplicateScoreContribution;
use App\Domains\Clients\Data\ClientDuplicateScoreFamily;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Data\ClientDuplicateSignal;

/**
 * Deterministic scoring of one duplicate pair.
 *
 * One signal is retained per logical criterion, then scores are summed per
 * family with a cap. The final score is capped at 100. It never accesses the
 * database and never mutates the source pair.
 */
final class ClientDuplicateScoringService
{
    public function score(ClientDuplicatePair $pair): ClientDuplicateScoringResult
    {
        $signalDefinitions = $this->arrayConfig('clients.duplicates.signals');
        $familyCaps = $this->arrayConfig('clients.duplicates.family_caps');
        $thresholds = $this->arrayConfig('clients.duplicates.thresholds');

        /** @var array<string, array{signal: ClientDuplicateSignal, weight: int, family: ClientDuplicateScoreFamily}> $selectedByCriterion */
        $selectedByCriterion = [];
        $ignoredSignals = [];
        /** @var array<string, list<ClientDuplicateSignal>> $ignoredByFamily */
        $ignoredByFamily = [];

        foreach ($this->orderedSignals($pair->signals, $signalDefinitions) as $signal) {
            $definition = $signalDefinitions[$signal->code] ?? null;

            if (! is_array($definition)) {
                $ignoredSignals[] = $signal;

                continue;
            }

            $familyValue = $definition['family'] ?? null;
            $criterion = $definition['criterion'] ?? null;
            $weight = $definition['weight'] ?? null;
            $family = is_string($familyValue) ? ClientDuplicateScoreFamily::tryFrom($familyValue) : null;

            if (! $family instanceof ClientDuplicateScoreFamily || ! is_string($criterion) || ! is_int($weight) || $weight <= 0) {
                $ignoredSignals[] = $signal;

                continue;
            }

            if (isset($selectedByCriterion[$criterion])) {
                $ignoredSignals[] = $signal;
                $ignoredByFamily[$family->value][] = $signal;

                continue;
            }

            $selectedByCriterion[$criterion] = [
                'signal' => $signal,
                'weight' => $weight,
                'family' => $family,
            ];
        }

        /** @var array<string, list<array{signal: ClientDuplicateSignal, weight: int, family: ClientDuplicateScoreFamily}>> $selectedByFamily */
        $selectedByFamily = [];

        foreach ($selectedByCriterion as $selected) {
            $selectedByFamily[$selected['family']->value][] = $selected;
        }

        $contributions = [];
        $retainedSignals = [];
        $totalScore = 0;

        foreach (ClientDuplicateScoreFamily::cases() as $family) {
            $selected = $selectedByFamily[$family->value] ?? [];

            if ($selected === []) {
                continue;
            }

            $rawScore = array_sum(array_column($selected, 'weight'));
            $cap = max(0, (int) ($familyCaps[$family->value] ?? 100));
            $familyScore = min($rawScore, $cap);
            $includedCodes = array_map(
                static fn (array $entry): string => $entry['signal']->code,
                $selected,
            );
            $ignoredCodes = array_map(
                static fn (ClientDuplicateSignal $signal): string => $signal->code,
                $ignoredByFamily[$family->value] ?? [],
            );

            $contributions[] = new ClientDuplicateScoreContribution(
                family: $family,
                rawScore: $rawScore,
                score: $familyScore,
                cap: $cap,
                includedSignalCodes: $includedCodes,
                ignoredSignalCodes: $ignoredCodes,
                explanation: $this->contributionExplanation($family, $rawScore, $familyScore, $cap),
            );

            foreach ($selected as $entry) {
                $retainedSignals[] = $entry['signal'];
            }

            $totalScore += $familyScore;
        }

        $score = max(0, min(100, $totalScore));
        $level = $this->levelForScore($score, $thresholds);
        $contributingFamilies = array_map(
            static fn (ClientDuplicateScoreContribution $contribution): ClientDuplicateScoreFamily => $contribution->family,
            $contributions,
        );
        $legalIdentifiersOnly = count($contributingFamilies) === 1
            && $contributingFamilies[0] === ClientDuplicateScoreFamily::LegalIdentifier;

        if ($legalIdentifiersOnly && in_array($level, [ClientDuplicateLevel::Certain, ClientDuplicateLevel::Probable], true)) {
            $level = ClientDuplicateLevel::Possible;
        }

        $blockingReasons = array_map(
            static fn ($incompatibility): string => $incompatibility->description,
            $pair->incompatibilities,
        );

        if ($blockingReasons !== []) {
            $fusionability = ClientDuplicateFusionability::Blocked;
        } elseif ($retainedSignals === []) {
            $fusionability = ClientDuplicateFusionability::NotEvaluated;
        } else {
            $fusionability = ClientDuplicateFusionability::EligibleForReview;
        }

        $explanations = [
            "Score de ressemblance : {$score}/100 ({$level->label()}).",
        ];

        foreach ($contributions as $contribution) {
            $explanations[] = $contribution->explanation;
        }

        if ($ignoredSignals !== []) {
            $explanations[] = sprintf(
                '%d signal(aux) ignoré(s) pour éviter un double comptage ou faute de configuration.',
                count($ignoredSignals),
            );
        }

        if ($legalIdentifiersOnly) {
            $explanations[] = 'Les identifiants légaux seuls ne suffisent pas à qualifier un doublon certain.';
        }

        if ($this->containsSirenSignal($retainedSignals)) {
            $explanations[] = 'Un SIREN identique est un indice de rapprochement, pas une autorisation de fusion.';
        }

        if ($fusionability === ClientDuplicateFusionability::Blocked) {
            foreach ($blockingReasons as $reason) {
                $explanations[] = 'Fusion bloquée : '.$reason;
            }
        } elseif ($fusionability === ClientDuplicateFusionability::NotEvaluated) {
            $explanations[] = 'Fusion non évaluée faute de signal retenu.';
        } else {
            $explanations[] = 'Aucune incompatibilité bloquante ; une revue humaine reste nécessaire avant toute fusion.';
        }

        return new ClientDuplicateScoringResult(
            firstClientId: $pair->firstClientId,
            secondClientId: $pair->secondClientId,
            score: $score,
            level: $level,
            contributions: $contributions,
            retainedSignals: $retainedSignals,
            ignoredSignals: $ignoredSignals,
            incompatibilities: $pair->incompatibilities,
            fusionability: $fusionability,
            blockingReasons: $blockingReasons,
            explanations: $explanations,
        );
    }

    /**
     * @param  array<string, mixed>  $thresholds
     */
    private function levelForScore(int $score, array $thresholds): ClientDuplicateLevel
    {
        $certain = (int) ($thresholds['certain'] ?? 90);
        $probable = (int) ($thresholds['probable'] ?? 70);
        $possible = (int) ($thresholds['possible'] ?? 40);

        if ($score >= $certain) {
            return ClientDuplicateLevel::Certain;
        }

        if ($score >= $probable) {
            return ClientDuplicateLevel::Probable;
        }

        if ($score >= $possible) {
            return ClientDuplicateLevel::Possible;
        }

        return ClientDuplicateLevel::Weak;
    }

    private function contributionExplanation(
        ClientDuplicateScoreFamily $family,
        int $rawScore,
        int $familyScore,
        int $cap,
    ): string {
        $capExplanation = $rawScore > $cap
            ? "plafond de {$cap} appliqué"
            : "plafond de {$cap} non atteint";

        return "{$family->label()} : {$familyScore} points retenus sur {$rawScore} bruts ({$capExplanation}).";
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     * @param  array<string, mixed>  $definitions
     * @return list<ClientDuplicateSignal>
     */
    private function orderedSignals(array $signals, array $definitions): array
    {
        $ordered = $signals;

        usort($ordered, function (ClientDuplicateSignal $left, ClientDuplicateSignal $right) use ($definitions): int {
            $leftWeight = $this->signalWeight($left, $definitions);
            $rightWeight = $this->signalWeight($right, $definitions);

            if ($leftWeight !== $rightWeight) {
                return $rightWeight <=> $leftWeight;
            }

            $leftPriority = $this->signalPriority($left, $definitions);
            $rightPriority = $this->signalPriority($right, $definitions);

            if ($leftPriority !== $rightPriority) {
                return $rightPriority <=> $leftPriority;
            }

            if ($left->code !== $right->code) {
                return $left->code <=> $right->code;
            }

            return $this->signalSignature($left) <=> $this->signalSignature($right);
        });

        return $ordered;
    }

    /**
     * @param  array<string, mixed>  $definitions
     */
    private function signalWeight(ClientDuplicateSignal $signal, array $definitions): int
    {
        $definition = $definitions[$signal->code] ?? null;

        if (! is_array($definition)) {
            return 0;
        }

        return is_int($definition['weight'] ?? null) ? $definition['weight'] : 0;
    }

    /**
     * @param  array<string, mixed>  $definitions
     */
    private function signalPriority(ClientDuplicateSignal $signal, array $definitions): int
    {
        $definition = $definitions[$signal->code] ?? null;

        if (! is_array($definition)) {
            return 0;
        }

        return is_int($definition['priority'] ?? null) ? $definition['priority'] : 0;
    }

    private function signalSignature(ClientDuplicateSignal $signal): string
    {
        $values = array_map(
            static fn ($value): string => serialize([
                $value->field,
                $value->leftOriginal,
                $value->leftNormalized,
                $value->rightOriginal,
                $value->rightNormalized,
            ]),
            $signal->values,
        );
        sort($values);

        return serialize([
            $signal->code,
            $signal->category->value,
            $signal->description,
            $signal->strength->value,
            $signal->left->clientId,
            $signal->left->recordType,
            $signal->left->recordId,
            $signal->left->ownerType,
            $signal->left->ownerId,
            $signal->right->clientId,
            $signal->right->recordType,
            $signal->right->recordId,
            $signal->right->ownerType,
            $signal->right->ownerId,
            $values,
        ]);
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function containsSirenSignal(array $signals): bool
    {
        foreach ($signals as $signal) {
            if ($signal->code === 'legal_identifier.siren.same') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayConfig(string $key): array
    {
        $value = config($key, []);

        return is_array($value) ? $value : [];
    }
}
