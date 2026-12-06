<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientComparisonAddress;
use App\Domains\Clients\Data\ClientComparisonContact;
use App\Domains\Clients\Data\ClientComparisonEstablishment;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Data\ClientDuplicatePreselection;
use App\Domains\Clients\Normalizers\WebsiteNormalizer;

/**
 * Builds a deduplicated, canonically ordered list of candidate pairs.
 *
 * Preselection keys only decide which pairs are worth analysing. They are not
 * duplicate proofs and never authorize a merge.
 */
final class ClientDuplicateCandidateSelector
{
    public function __construct(
        private readonly WebsiteNormalizer $websiteNormalizer,
    ) {}

    /**
     * @param  iterable<ClientComparisonProfile>  $profiles
     * @return list<ClientDuplicatePreselection>
     */
    public function select(iterable $profiles): array
    {
        $profilesById = [];

        foreach ($profiles as $profile) {
            if ($profile->isMerged()) {
                continue;
            }

            $profilesById[$profile->clientId] ??= $profile;
        }

        ksort($profilesById);

        $clientIdsByKey = [];

        foreach ($profilesById as $clientId => $profile) {
            foreach ($this->keysForProfile($profile) as $key) {
                $clientIdsByKey[$key][$clientId] = true;
            }
        }

        $pairs = [];

        foreach ($clientIdsByKey as $key => $clientIds) {
            $ids = array_map(static fn (int|string $id): int => (int) $id, array_keys($clientIds));
            sort($ids, SORT_NUMERIC);
            $count = count($ids);

            for ($index = 0; $index < $count; $index++) {
                for ($candidateIndex = $index + 1; $candidateIndex < $count; $candidateIndex++) {
                    $first = $profilesById[$ids[$index]];
                    $second = $profilesById[$ids[$candidateIndex]];

                    if ($first->clientType !== $second->clientType) {
                        continue;
                    }

                    $pairKey = $first->clientId.':'.$second->clientId;

                    if (! isset($pairs[$pairKey])) {
                        $pairs[$pairKey] = [
                            'first' => $first,
                            'second' => $second,
                            'keys' => [],
                        ];
                    }

                    $pairs[$pairKey]['keys'][$key] = true;
                }
            }
        }

        $preselections = [];

        foreach ($pairs as $pair) {
            $keys = array_keys($pair['keys']);
            sort($keys);

            $preselections[] = new ClientDuplicatePreselection(
                firstProfile: $pair['first'],
                secondProfile: $pair['second'],
                keys: $keys,
            );
        }

        usort(
            $preselections,
            static fn (ClientDuplicatePreselection $left, ClientDuplicatePreselection $right): int => [
                $left->firstProfile->clientId,
                $left->secondProfile->clientId,
            ] <=> [
                $right->firstProfile->clientId,
                $right->secondProfile->clientId,
            ],
        );

        return $preselections;
    }

    /**
     * @return list<string>
     */
    private function keysForProfile(ClientComparisonProfile $profile): array
    {
        $keys = [];

        $this->addKey($keys, 'siren', $profile->normalizedSiren);
        $this->addKey($keys, 'vat', $profile->normalizedVatNumber);
        $this->addKey($keys, 'company_name', $profile->legalNameNormalized);
        $this->addKey($keys, 'company_name_base', $profile->legalNameWithoutLegalForm);
        $this->addKey($keys, 'trade_name', $profile->tradeNameNormalized);

        if ($profile->isIndividual()) {
            $this->addKey($keys, 'person_full_name', $this->personFullName($profile));
        }

        foreach ($profile->establishments as $establishment) {
            $this->addEstablishmentKeys($keys, $establishment);
        }

        foreach ($profile->addresses as $address) {
            $this->addAddressKeys($keys, $address);
        }

        foreach ($profile->contacts as $contact) {
            $this->addContactKeys($keys, $contact);
        }

        $this->addKey($keys, 'website', $this->websiteNormalizer->normalize($profile->website));

        return array_keys($keys);
    }

    /**
     * @param  array<string, true>  $keys
     */
    private function addEstablishmentKeys(array &$keys, ClientComparisonEstablishment $establishment): void
    {
        $this->addKey($keys, 'siret', $establishment->normalizedSiret);
        $this->addKey($keys, 'establishment_name', $establishment->normalizedName);
    }

    /**
     * @param  array<string, true>  $keys
     */
    private function addAddressKeys(array &$keys, ClientComparisonAddress $address): void
    {
        if ($address->line1Normalized !== '') {
            $this->addKey(
                $keys,
                'address',
                implode('|', [
                    $address->line1Normalized,
                    $address->postalCodeNormalized ?? '',
                    $address->cityNormalized ?? '',
                    $address->countryNormalized ?? '',
                ]),
            );
        }

        if ($address->postalCodeNormalized !== null || $address->cityNormalized !== null) {
            $this->addKey(
                $keys,
                'locality',
                implode('|', [
                    $address->postalCodeNormalized ?? '',
                    $address->cityNormalized ?? '',
                ]),
            );
        }
    }

    /**
     * @param  array<string, true>  $keys
     */
    private function addContactKeys(array &$keys, ClientComparisonContact $contact): void
    {
        foreach ($contact->methods as $method) {
            if ($method->channel === 'email') {
                $this->addKey($keys, 'email', $method->normalizedValue);
            }

            if ($method->channel === 'phone') {
                $this->addKey($keys, 'phone', $method->normalizedValue);
            }
        }
    }

    private function personFullName(ClientComparisonProfile $profile): ?string
    {
        $parts = array_filter(
            [$profile->firstNameNormalized, $profile->lastNameNormalized],
            static fn (?string $value): bool => $value !== null && $value !== '',
        );

        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * @param  array<string, true>  $keys
     */
    private function addKey(array &$keys, string $prefix, ?string $value): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $keys[$prefix.':'.$value] = true;
    }
}
