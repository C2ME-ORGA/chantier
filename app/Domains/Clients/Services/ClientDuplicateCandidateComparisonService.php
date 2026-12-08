<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientComparisonAddress;
use App\Domains\Clients\Data\ClientComparisonContact;
use App\Domains\Clients\Data\ClientComparisonContactMethod;
use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Data\ClientDuplicateCandidateComparison;
use App\Domains\Clients\Data\ClientDuplicateCandidateComparisonState;
use App\Domains\Clients\Data\ClientDuplicateCandidateReasons;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Data\ClientDuplicateComparedValue;
use App\Domains\Clients\Data\ClientDuplicateComparisonClient;
use App\Domains\Clients\Data\ClientDuplicateComparisonField;
use App\Domains\Clients\Data\ClientDuplicateComparisonFieldState;
use App\Domains\Clients\Data\ClientDuplicateIncompatibility;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Data\ClientDuplicateSignalReference;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Normalizers\WebsiteNormalizer;
use InvalidArgumentException;

/**
 * Read-only comparison of the two clients referenced by a duplicate candidate.
 *
 * Historical reasons come from the persisted candidate snapshot. Current
 * fields and incompatibilities are rebuilt from the existing comparison
 * profiles. This service performs no authorization, no write, no detection
 * and no merge: the caller remains responsible for the archives and contact
 * permissions before exposing the result.
 */
final class ClientDuplicateCandidateComparisonService
{
    public function __construct(
        private readonly ClientComparisonProfileBuilder $profileBuilder,
        private readonly WebsiteNormalizer $websiteNormalizer,
    ) {}

    public function compare(
        ClientDuplicateCandidate $candidate,
        ClientComparisonMode $mode = ClientComparisonMode::Active,
    ): ClientDuplicateCandidateComparison {
        $firstClientId = (int) min((int) $candidate->client_id, (int) $candidate->candidate_client_id);
        $secondClientId = (int) max((int) $candidate->client_id, (int) $candidate->candidate_client_id);

        $reasons = ClientDuplicateCandidateReasons::fromArray($candidate->reasons);
        $score = $candidate->score;
        $levelValue = $candidate->getRawOriginal('level');
        $level = is_string($levelValue) ? ClientDuplicateLevel::tryFrom($levelValue) : null;
        $statusValue = $candidate->getRawOriginal('status');
        $status = is_string($statusValue) ? ClientDuplicateCandidateStatus::tryFrom($statusValue) : null;

        if ($firstClientId <= 0 || $secondClientId <= 0 || $firstClientId === $secondClientId) {
            return $this->buildUnavailable(
                firstClient: $this->emptySnapshot($firstClientId),
                secondClient: $this->emptySnapshot($secondClientId),
                reasons: $reasons,
                score: $score,
                level: $level,
                status: $status,
            );
        }

        $clients = Client::withArchived()
            ->whereIn('id', [$firstClientId, $secondClientId])
            ->get()
            ->keyBy(static fn (Client $client): int => (int) $client->getKey());

        $first = $clients->get($firstClientId);
        $second = $clients->get($secondClientId);

        if (! $first instanceof Client || ! $second instanceof Client) {
            return $this->buildUnavailable(
                firstClient: $this->emptySnapshot($firstClientId),
                secondClient: $this->emptySnapshot($secondClientId),
                reasons: $reasons,
                score: $score,
                level: $level,
                status: $status,
            );
        }

        $firstSnapshot = $this->snapshot($first);
        $secondSnapshot = $this->snapshot($second);

        if ($firstSnapshot->merged || $secondSnapshot->merged) {
            return $this->buildNotComparable(
                state: ClientDuplicateCandidateComparisonState::NotComparableMerged,
                firstClient: $firstSnapshot,
                secondClient: $secondSnapshot,
                reasons: $reasons,
                score: $score,
                level: $level,
                status: $status,
            );
        }

        if (! $mode->includesArchived() && ($firstSnapshot->archived || $secondSnapshot->archived)) {
            return $this->buildNotComparable(
                state: ClientDuplicateCandidateComparisonState::NotComparableArchived,
                firstClient: $firstSnapshot,
                secondClient: $secondSnapshot,
                reasons: $reasons,
                score: $score,
                level: $level,
                status: $status,
            );
        }

        try {
            $firstProfile = $this->profileBuilder->build($first, $mode);
            $secondProfile = $this->profileBuilder->build($second, $mode);
        } catch (InvalidArgumentException) {
            return $this->buildUnavailable(
                firstClient: $firstSnapshot,
                secondClient: $secondSnapshot,
                reasons: $reasons,
                score: $score,
                level: $level,
                status: $status,
            );
        }

        return new ClientDuplicateCandidateComparison(
            firstClient: $firstSnapshot,
            secondClient: $secondSnapshot,
            firstProfile: $firstProfile,
            secondProfile: $secondProfile,
            state: ClientDuplicateCandidateComparisonState::Comparable,
            fields: $this->fields($firstProfile, $secondProfile),
            incompatibilities: $this->incompatibilities($firstProfile, $secondProfile),
            reasons: $reasons,
            score: $score,
            level: $level,
            status: $status,
        );
    }

    private function buildUnavailable(
        ClientDuplicateComparisonClient $firstClient,
        ClientDuplicateComparisonClient $secondClient,
        ClientDuplicateCandidateReasons $reasons,
        ?string $score,
        ?ClientDuplicateLevel $level,
        ?ClientDuplicateCandidateStatus $status,
    ): ClientDuplicateCandidateComparison {
        return new ClientDuplicateCandidateComparison(
            firstClient: $firstClient,
            secondClient: $secondClient,
            firstProfile: null,
            secondProfile: null,
            state: ClientDuplicateCandidateComparisonState::Unavailable,
            fields: [],
            incompatibilities: [],
            reasons: $reasons,
            score: $score,
            level: $level,
            status: $status,
        );
    }

    private function buildNotComparable(
        ClientDuplicateCandidateComparisonState $state,
        ClientDuplicateComparisonClient $firstClient,
        ClientDuplicateComparisonClient $secondClient,
        ClientDuplicateCandidateReasons $reasons,
        ?string $score,
        ?ClientDuplicateLevel $level,
        ?ClientDuplicateCandidateStatus $status,
    ): ClientDuplicateCandidateComparison {
        return new ClientDuplicateCandidateComparison(
            firstClient: $firstClient,
            secondClient: $secondClient,
            firstProfile: null,
            secondProfile: null,
            state: $state,
            fields: [],
            incompatibilities: [],
            reasons: $reasons,
            score: $score,
            level: $level,
            status: $status,
        );
    }

    private function snapshot(Client $client): ClientDuplicateComparisonClient
    {
        $mergedIntoClientId = $client->merged_into_client_id;

        return new ClientDuplicateComparisonClient(
            clientId: (int) $client->getKey(),
            reference: $client->reference,
            type: $client->type,
            archived: $client->archived_at !== null,
            merged: $mergedIntoClientId !== null || $client->merged_at !== null,
            mergedIntoClientId: $mergedIntoClientId === null ? null : (int) $mergedIntoClientId,
        );
    }

    private function emptySnapshot(int $clientId): ClientDuplicateComparisonClient
    {
        return new ClientDuplicateComparisonClient(
            clientId: $clientId,
            reference: null,
            type: null,
            archived: false,
            merged: false,
            mergedIntoClientId: null,
        );
    }

    /**
     * @return list<ClientDuplicateComparisonField>
     */
    private function fields(ClientComparisonProfile $first, ClientComparisonProfile $second): array
    {
        $fields = [
            $this->scalarField(
                key: 'type',
                label: 'Type de client',
                leftOriginal: $first->clientType,
                leftNormalized: $this->normalizeSimple($first->clientType),
                rightOriginal: $second->clientType,
                rightNormalized: $this->normalizeSimple($second->clientType),
            ),
            $this->scalarField(
                key: 'reference',
                label: 'Référence',
                leftOriginal: $first->reference,
                leftNormalized: $this->normalizeSimple($first->reference),
                rightOriginal: $second->reference,
                rightNormalized: $this->normalizeSimple($second->reference),
            ),
        ];

        if ($first->isCompany() || $second->isCompany()) {
            $fields[] = $this->scalarField(
                key: 'legal_name',
                label: 'Raison sociale',
                leftOriginal: $first->legalName,
                leftNormalized: $first->legalNameNormalized,
                rightOriginal: $second->legalName,
                rightNormalized: $second->legalNameNormalized,
            );
            $fields[] = $this->scalarField(
                key: 'trade_name',
                label: 'Nom commercial',
                leftOriginal: $first->tradeName,
                leftNormalized: $first->tradeNameNormalized,
                rightOriginal: $second->tradeName,
                rightNormalized: $second->tradeNameNormalized,
            );
            $fields[] = $this->scalarField(
                key: 'legal_form',
                label: 'Forme juridique',
                leftOriginal: $first->legalForm,
                leftNormalized: $this->normalizeSimple($first->legalForm),
                rightOriginal: $second->legalForm,
                rightNormalized: $this->normalizeSimple($second->legalForm),
            );
            $fields[] = $this->scalarField(
                key: 'siren',
                label: 'SIREN',
                leftOriginal: $first->siren,
                leftNormalized: $first->normalizedSiren,
                rightOriginal: $second->siren,
                rightNormalized: $second->normalizedSiren,
            );
            $fields[] = $this->scalarField(
                key: 'vat_number',
                label: 'N° de TVA',
                leftOriginal: $first->vatNumber,
                leftNormalized: $first->normalizedVatNumber,
                rightOriginal: $second->vatNumber,
                rightNormalized: $second->normalizedVatNumber,
            );
            $fields[] = $this->scalarField(
                key: 'website',
                label: 'Site internet',
                leftOriginal: $first->website,
                leftNormalized: $this->websiteNormalizer->normalize($first->website),
                rightOriginal: $second->website,
                rightNormalized: $this->websiteNormalizer->normalize($second->website),
            );
        }

        if ($first->isIndividual() || $second->isIndividual()) {
            $fields[] = $this->scalarField(
                key: 'first_name',
                label: 'Prénom',
                leftOriginal: $first->firstName,
                leftNormalized: $first->firstNameNormalized,
                rightOriginal: $second->firstName,
                rightNormalized: $second->firstNameNormalized,
            );
            $fields[] = $this->scalarField(
                key: 'last_name',
                label: 'Nom',
                leftOriginal: $first->lastName,
                leftNormalized: $first->lastNameNormalized,
                rightOriginal: $second->lastName,
                rightNormalized: $second->lastNameNormalized,
            );
        }

        $fields[] = $this->collectionField(
            key: 'establishments_siret',
            label: 'SIRET des établissements',
            left: $this->establishmentValues($first),
            right: $this->establishmentValues($second),
        );
        $fields[] = $this->collectionField(
            key: 'addresses',
            label: 'Adresses',
            left: $this->addressValues($first),
            right: $this->addressValues($second),
        );
        $fields[] = $this->collectionField(
            key: 'contacts',
            label: 'Contacts',
            left: $this->contactValues($first),
            right: $this->contactValues($second),
        );

        return $fields;
    }

    private function scalarField(
        string $key,
        string $label,
        ?string $leftOriginal,
        ?string $leftNormalized,
        ?string $rightOriginal,
        ?string $rightNormalized,
    ): ClientDuplicateComparisonField {
        $left = $this->comparableValue($leftNormalized);
        $right = $this->comparableValue($rightNormalized);

        return new ClientDuplicateComparisonField(
            key: $key,
            label: $label,
            leftOriginal: $this->comparableValue($leftOriginal),
            rightOriginal: $this->comparableValue($rightOriginal),
            leftNormalized: $left,
            rightNormalized: $right,
            state: $this->state($left, $right),
        );
    }

    /**
     * @param  array{normalized: list<string>, original: list<string>}  $left
     * @param  array{normalized: list<string>, original: list<string>}  $right
     */
    private function collectionField(
        string $key,
        string $label,
        array $left,
        array $right,
    ): ClientDuplicateComparisonField {
        $leftNormalized = $this->sortedSet($left['normalized']);
        $rightNormalized = $this->sortedSet($right['normalized']);
        $leftOriginal = $this->sortedSet($left['original']);
        $rightOriginal = $this->sortedSet($right['original']);

        return new ClientDuplicateComparisonField(
            key: $key,
            label: $label,
            leftOriginal: $leftOriginal === [] ? null : implode('; ', $leftOriginal),
            rightOriginal: $rightOriginal === [] ? null : implode('; ', $rightOriginal),
            leftNormalized: $leftNormalized === [] ? null : implode('|', $leftNormalized),
            rightNormalized: $rightNormalized === [] ? null : implode('|', $rightNormalized),
            state: $this->setState($leftNormalized, $rightNormalized),
        );
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private function setState(array $left, array $right): ClientDuplicateComparisonFieldState
    {
        if ($left === [] && $right === []) {
            return ClientDuplicateComparisonFieldState::BothMissing;
        }

        if ($left === []) {
            return ClientDuplicateComparisonFieldState::MissingLeft;
        }

        if ($right === []) {
            return ClientDuplicateComparisonFieldState::MissingRight;
        }

        return $left === $right
            ? ClientDuplicateComparisonFieldState::Same
            : ClientDuplicateComparisonFieldState::Different;
    }

    private function state(?string $left, ?string $right): ClientDuplicateComparisonFieldState
    {
        if ($left === null && $right === null) {
            return ClientDuplicateComparisonFieldState::BothMissing;
        }

        if ($left === null) {
            return ClientDuplicateComparisonFieldState::MissingLeft;
        }

        if ($right === null) {
            return ClientDuplicateComparisonFieldState::MissingRight;
        }

        return $left === $right
            ? ClientDuplicateComparisonFieldState::Same
            : ClientDuplicateComparisonFieldState::Different;
    }

    private function comparableValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function normalizeSimple(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = mb_strtolower(trim($value));

        return $value === '' ? null : $value;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sortedSet(array $values): array
    {
        $items = [];

        foreach ($values as $value) {
            $value = trim($value);

            if ($value !== '') {
                $items[$value] = true;
            }
        }

        $items = array_keys($items);
        sort($items);

        return $items;
    }

    /**
     * @return array{normalized: list<string>, original: list<string>}
     */
    private function establishmentValues(ClientComparisonProfile $profile): array
    {
        $normalized = [];
        $original = [];

        foreach ($profile->establishments as $establishment) {
            if ($establishment->normalizedSiret === null || $establishment->normalizedSiret === '') {
                continue;
            }

            $normalized[] = $establishment->normalizedSiret;
            $original[] = $establishment->siret ?? $establishment->normalizedSiret;
        }

        return ['normalized' => $normalized, 'original' => $original];
    }

    /**
     * @return array{normalized: list<string>, original: list<string>}
     */
    private function addressValues(ClientComparisonProfile $profile): array
    {
        $normalized = [];
        $original = [];

        foreach ($profile->addresses as $address) {
            $key = $this->addressNormalizedKey($address);

            if ($key === '') {
                continue;
            }

            $normalized[] = $key;
            $original[] = $this->addressOriginalValue($address);
        }

        return ['normalized' => $normalized, 'original' => $original];
    }

    private function addressNormalizedKey(ClientComparisonAddress $address): string
    {
        $parts = [];

        foreach ([
            $address->line1Normalized,
            $address->postalCodeNormalized,
            $address->cityNormalized,
            $address->countryNormalized,
        ] as $part) {
            if ($part !== null && trim($part) !== '') {
                $parts[] = trim($part);
            }
        }

        return implode('|', $parts);
    }

    private function addressOriginalValue(ClientComparisonAddress $address): string
    {
        $locality = trim(sprintf('%s %s', (string) ($address->postalCode ?? ''), (string) ($address->city ?? '')));

        return $this->joinParts([
            $address->line1,
            $locality,
            $address->country,
        ], ', ');
    }

    /**
     * @return array{normalized: list<string>, original: list<string>}
     */
    private function contactValues(ClientComparisonProfile $profile): array
    {
        $normalized = [];
        $original = [];

        foreach ($profile->contacts as $contact) {
            $key = $this->contactNormalizedKey($contact);

            if ($key === '') {
                continue;
            }

            $normalized[] = $key;
            $original[] = $this->contactOriginalValue($contact);
        }

        return ['normalized' => $normalized, 'original' => $original];
    }

    private function contactNormalizedKey(ClientComparisonContact $contact): string
    {
        $parts = [];

        if (trim($contact->normalizedFullName) !== '') {
            $parts[] = trim($contact->normalizedFullName);
        }

        foreach ($contact->methods as $method) {
            if ($method->normalizedValue !== null && $method->normalizedValue !== '') {
                $parts[] = $method->channel.':'.$method->normalizedValue;
            }
        }

        sort($parts);

        return implode('|', $parts);
    }

    private function contactOriginalValue(ClientComparisonContact $contact): string
    {
        $name = trim(sprintf('%s %s', (string) ($contact->firstName ?? ''), (string) ($contact->lastName ?? '')));
        $methods = [];

        foreach ($contact->methods as $method) {
            $methods[] = $this->methodOriginalValue($method);
        }

        return $this->joinParts(array_merge([$name], $methods), ' — ');
    }

    private function methodOriginalValue(ClientComparisonContactMethod $method): string
    {
        return $method->channel.': '.$method->value;
    }

    /**
     * @param  list<?string>  $parts
     */
    private function joinParts(array $parts, string $separator): string
    {
        $items = [];

        foreach ($parts as $part) {
            if ($part !== null && trim($part) !== '') {
                $items[] = trim($part);
            }
        }

        return implode($separator, $items);
    }

    /**
     * @return list<ClientDuplicateIncompatibility>
     */
    private function incompatibilities(
        ClientComparisonProfile $first,
        ClientComparisonProfile $second,
    ): array {
        $incompatibilities = [];

        if ($first->clientType !== $second->clientType) {
            $incompatibilities[] = new ClientDuplicateIncompatibility(
                code: 'client_type_mismatch',
                description: 'Une société et un particulier ne peuvent pas être fusionnés.',
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    new ClientDuplicateComparedValue(
                        field: 'client_type',
                        leftOriginal: $first->clientType,
                        leftNormalized: $first->clientType,
                        rightOriginal: $second->clientType,
                        rightNormalized: $second->clientType,
                    ),
                ],
            );
        }

        if ($first->hasConflictingSirenWith($second)) {
            $incompatibilities[] = new ClientDuplicateIncompatibility(
                code: 'distinct_known_siren',
                description: 'Les deux sociétés ont des SIREN connus différents et ne sont pas fusionnables.',
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    new ClientDuplicateComparedValue(
                        field: 'siren',
                        leftOriginal: $first->siren,
                        leftNormalized: $first->normalizedSiren,
                        rightOriginal: $second->siren,
                        rightNormalized: $second->normalizedSiren,
                    ),
                ],
            );
        }

        return $incompatibilities;
    }

    private function clientReference(ClientComparisonProfile $profile): ClientDuplicateSignalReference
    {
        return new ClientDuplicateSignalReference(
            clientId: $profile->clientId,
            recordType: 'client',
            recordId: $profile->clientId,
            ownerType: 'client',
            ownerId: $profile->clientId,
        );
    }
}
