<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientAttachmentSuggestion;
use App\Domains\Clients\Data\ClientComparisonAddress;
use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Data\ClientDuplicateIncompatibility;
use App\Domains\Clients\Data\ClientDuplicatePair;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Data\ClientDuplicateSignal;
use InvalidArgumentException;

/**
 * Proposes active existing clients that match an unsaved company draft.
 *
 * Candidate pairs, signals and scores all come from the existing duplicate
 * detection engine. This service only ranks the results for the creation form;
 * it never persists a candidate, links a client or merges anything.
 */
final class ClientAttachmentSuggestionService
{
    private const MAX_SUGGESTIONS = 10;

    public function __construct(
        private readonly ClientComparisonProfileBuilder $profileBuilder,
        private readonly ClientDuplicateDetectionProfileProvider $profileProvider,
        private readonly ClientDuplicateDetectionService $detectionService,
        private readonly ClientDuplicateScoringService $scoringService,
    ) {}

    /**
     * @param  array<string, mixed>  $draft
     * @return list<ClientAttachmentSuggestion>
     */
    public function suggest(array $draft): array
    {
        try {
            $draftProfile = $this->profileBuilder->buildFromInput($draft);
        } catch (InvalidArgumentException) {
            return [];
        }

        if ($draftProfile->clientType !== 'company') {
            return [];
        }

        $profiles = [
            $draftProfile,
            ...iterator_to_array(
                $this->profileProvider->profiles(ClientComparisonMode::Active),
                preserve_keys: false,
            ),
        ];

        $detection = $this->detectionService->detect($profiles, ClientComparisonMode::Active);
        $suggestions = [];

        foreach ($detection->pairs as $pair) {
            $counterpart = $this->counterpartProfile($pair, $draftProfile);

            if (! $counterpart instanceof ClientComparisonProfile) {
                continue;
            }

            $scoring = $this->scoringService->score($pair);

            if ($scoring->retainedSignals === []) {
                continue;
            }

            $suggestions[] = $this->buildSuggestion($counterpart, $scoring, $draftProfile);
        }

        usort($suggestions, static function (ClientAttachmentSuggestion $left, ClientAttachmentSuggestion $right): int {
            if ($left->sirenMatch !== $right->sirenMatch) {
                return $right->sirenMatch <=> $left->sirenMatch;
            }

            if ($left->score !== $right->score) {
                return $right->score <=> $left->score;
            }

            return $left->clientId <=> $right->clientId;
        });

        return array_slice($suggestions, 0, self::MAX_SUGGESTIONS);
    }

    private function counterpartProfile(ClientDuplicatePair $pair, ClientComparisonProfile $draftProfile): ?ClientComparisonProfile
    {
        if ($pair->firstClientId === $draftProfile->clientId) {
            return $pair->secondProfile;
        }

        if ($pair->secondClientId === $draftProfile->clientId) {
            return $pair->firstProfile;
        }

        return null;
    }

    private function buildSuggestion(
        ClientComparisonProfile $counterpart,
        ClientDuplicateScoringResult $scoring,
        ClientComparisonProfile $draftProfile,
    ): ClientAttachmentSuggestion {
        $sirenMatch = $this->hasSameSiren($counterpart, $draftProfile)
            || $this->hasSirenSignal($scoring->retainedSignals);
        $incompatibleSiren = $this->hasIncompatibleSiren($scoring->incompatibilities);

        return new ClientAttachmentSuggestion(
            clientId: $counterpart->clientId,
            reference: $counterpart->reference,
            legalName: $counterpart->legalName,
            tradeName: $counterpart->tradeName,
            siren: $counterpart->siren,
            siret: $this->firstSiret($counterpart),
            address: $this->firstAddress($counterpart),
            reasons: $this->reasons($scoring->retainedSignals, $sirenMatch, $incompatibleSiren),
            score: $scoring->score,
            level: $scoring->level,
            sirenMatch: $sirenMatch,
            hasIncompatibleSiren: $incompatibleSiren,
        );
    }

    private function hasSameSiren(ClientComparisonProfile $left, ClientComparisonProfile $right): bool
    {
        return $left->normalizedSiren !== null
            && $right->normalizedSiren !== null
            && $left->normalizedSiren === $right->normalizedSiren;
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function hasSirenSignal(array $signals): bool
    {
        foreach ($signals as $signal) {
            if ($signal->code === 'legal_identifier.siren.same') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
     */
    private function hasIncompatibleSiren(array $incompatibilities): bool
    {
        foreach ($incompatibilities as $incompatibility) {
            if ($incompatibility->code === 'distinct_known_siren') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     * @return list<string>
     */
    private function reasons(array $signals, bool $sirenMatch, bool $incompatibleSiren): array
    {
        $reasons = [];

        if ($sirenMatch) {
            $reasons[] = 'SIREN identique après normalisation.';
        }

        foreach ($signals as $signal) {
            if ($signal->code === 'legal_identifier.siren.same' && $sirenMatch) {
                continue;
            }

            $reasons[] = $signal->description;
        }

        if ($incompatibleSiren) {
            $reasons[] = 'SIREN connus différents : vérifiez qu’il s’agit bien de la même entreprise.';
        }

        return array_values(array_unique($reasons));
    }

    private function firstSiret(ClientComparisonProfile $profile): ?string
    {
        foreach ($profile->establishments as $establishment) {
            if ($establishment->siret !== null && $establishment->siret !== '') {
                return $establishment->siret;
            }
        }

        return null;
    }

    private function firstAddress(ClientComparisonProfile $profile): ?string
    {
        $address = $profile->addresses[0] ?? null;

        if (! $address instanceof ClientComparisonAddress) {
            return null;
        }

        $parts = array_filter([
            $address->line1,
            trim(sprintf('%s %s', (string) ($address->postalCode ?? ''), (string) ($address->city ?? ''))),
            $address->country,
        ], static fn (?string $value): bool => $value !== null && trim($value) !== '');

        return $parts === [] ? null : implode(', ', array_map('trim', $parts));
    }
}
