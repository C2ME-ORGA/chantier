<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientComparisonAddress;
use App\Domains\Clients\Data\ClientComparisonContact;
use App\Domains\Clients\Data\ClientComparisonContactMethod;
use App\Domains\Clients\Data\ClientComparisonEstablishment;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Data\ClientDuplicateComparedValue;
use App\Domains\Clients\Data\ClientDuplicateIncompatibility;
use App\Domains\Clients\Data\ClientDuplicatePair;
use App\Domains\Clients\Data\ClientDuplicatePreselection;
use App\Domains\Clients\Data\ClientDuplicateSignal;
use App\Domains\Clients\Data\ClientDuplicateSignalCategory;
use App\Domains\Clients\Data\ClientDuplicateSignalReference;
use App\Domains\Clients\Data\ClientDuplicateSignalStrength;
use App\Domains\Clients\Normalizers\WebsiteNormalizer;
use InvalidArgumentException;

/**
 * Produces explainable signals and merge incompatibilities for one candidate pair.
 *
 * The analyser never computes a score, a weight, a threshold or a final level.
 */
final class ClientDuplicateSignalAnalyzer
{
    public function __construct(
        private readonly WebsiteNormalizer $websiteNormalizer,
    ) {}

    public function analyze(ClientDuplicatePreselection $preselection): ClientDuplicatePair
    {
        [$first, $second] = $this->orderedProfiles($preselection);

        if ($first->clientType !== $second->clientType) {
            return new ClientDuplicatePair(
                firstClientId: $first->clientId,
                secondClientId: $second->clientId,
                firstProfile: $first,
                secondProfile: $second,
                signals: [],
                incompatibilities: [
                    new ClientDuplicateIncompatibility(
                        code: 'client_type_mismatch',
                        description: 'Une société et un particulier ne peuvent pas être fusionnés.',
                        left: $this->clientReference($first),
                        right: $this->clientReference($second),
                        values: [
                            $this->comparedValue('client_type', $first->clientType, $first->clientType, $second->clientType, $second->clientType),
                        ],
                    ),
                ],
            );
        }

        $signals = [];

        if ($first->isCompany()) {
            $this->addCompanySignals($signals, $first, $second);
        }

        if ($first->isIndividual()) {
            $this->addPersonSignals($signals, $first, $second);
        }

        $this->addEstablishmentSignals($signals, $first, $second);
        $this->addAddressSignals($signals, $first, $second);
        $this->addContactSignals($signals, $first, $second);
        $this->addWebsiteSignal($signals, $first, $second);

        $incompatibilities = $this->incompatibilities($first, $second);

        return new ClientDuplicatePair(
            firstClientId: $first->clientId,
            secondClientId: $second->clientId,
            firstProfile: $first,
            secondProfile: $second,
            signals: $signals,
            incompatibilities: $incompatibilities,
        );
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function addCompanySignals(array &$signals, ClientComparisonProfile $first, ClientComparisonProfile $second): void
    {
        if ($this->same($first->normalizedSiren, $second->normalizedSiren)) {
            $signals[] = $this->signal(
                code: 'legal_identifier.siren.same',
                category: ClientDuplicateSignalCategory::LegalIdentifier,
                description: 'Les deux sociétés ont le même SIREN.',
                strength: ClientDuplicateSignalStrength::Strong,
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('siren', $first->siren, $first->normalizedSiren, $second->siren, $second->normalizedSiren),
                ],
            );
        }

        if ($this->same($first->normalizedVatNumber, $second->normalizedVatNumber)) {
            $signals[] = $this->signal(
                code: 'legal_identifier.vat_number.same',
                category: ClientDuplicateSignalCategory::LegalIdentifier,
                description: 'Les deux sociétés ont le même numéro de TVA.',
                strength: ClientDuplicateSignalStrength::Strong,
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('vat_number', $first->vatNumber, $first->normalizedVatNumber, $second->vatNumber, $second->normalizedVatNumber),
                ],
            );
        }

        $this->addSiretSignals($signals, $first, $second);

        if ($this->same($first->legalNameNormalized, $second->legalNameNormalized)) {
            $signals[] = $this->signal(
                code: 'company_name.legal_name.same',
                category: ClientDuplicateSignalCategory::CompanyName,
                description: 'Les deux sociétés ont la même raison sociale normalisée.',
                strength: ClientDuplicateSignalStrength::Strong,
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('legal_name', $first->legalName, $first->legalNameNormalized, $second->legalName, $second->legalNameNormalized),
                ],
            );
        }

        if ($this->same($first->legalNameWithoutLegalForm, $second->legalNameWithoutLegalForm)) {
            $signals[] = $this->signal(
                code: 'company_name.legal_name_without_legal_form.same',
                category: ClientDuplicateSignalCategory::CompanyName,
                description: 'Les deux sociétés ont la même dénomination sans forme juridique.',
                strength: ClientDuplicateSignalStrength::Strong,
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('legal_name_without_legal_form', $first->legalName, $first->legalNameWithoutLegalForm, $second->legalName, $second->legalNameWithoutLegalForm),
                ],
            );
        }

        if ($this->same($first->tradeNameNormalized, $second->tradeNameNormalized)) {
            $signals[] = $this->signal(
                code: 'trade_name.same',
                category: ClientDuplicateSignalCategory::TradeName,
                description: 'Les deux sociétés ont le même nom commercial normalisé.',
                strength: ClientDuplicateSignalStrength::Moderate,
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('trade_name', $first->tradeName, $first->tradeNameNormalized, $second->tradeName, $second->tradeNameNormalized),
                ],
            );
        }
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function addSiretSignals(array &$signals, ClientComparisonProfile $first, ClientComparisonProfile $second): void
    {
        foreach ($first->establishments as $firstEstablishment) {
            foreach ($second->establishments as $secondEstablishment) {
                if (! $this->same($firstEstablishment->normalizedSiret, $secondEstablishment->normalizedSiret)) {
                    continue;
                }

                $signals[] = $this->signal(
                    code: 'legal_identifier.siret.same',
                    category: ClientDuplicateSignalCategory::LegalIdentifier,
                    description: 'Deux établissements ont le même SIRET.',
                    strength: ClientDuplicateSignalStrength::Strong,
                    left: $this->establishmentReference($first, $firstEstablishment),
                    right: $this->establishmentReference($second, $secondEstablishment),
                    values: [
                        $this->comparedValue('siret', $firstEstablishment->siret, $firstEstablishment->normalizedSiret, $secondEstablishment->siret, $secondEstablishment->normalizedSiret),
                    ],
                );
            }
        }
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function addPersonSignals(array &$signals, ClientComparisonProfile $first, ClientComparisonProfile $second): void
    {
        if ($this->same($first->firstNameNormalized, $second->firstNameNormalized)) {
            $signals[] = $this->signal(
                code: 'person_identity.first_name.same',
                category: ClientDuplicateSignalCategory::PersonIdentity,
                description: 'Les deux particuliers ont le même prénom normalisé.',
                strength: ClientDuplicateSignalStrength::Moderate,
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('first_name', $first->firstName, $first->firstNameNormalized, $second->firstName, $second->firstNameNormalized),
                ],
            );
        }

        if ($this->same($first->lastNameNormalized, $second->lastNameNormalized)) {
            $signals[] = $this->signal(
                code: 'person_identity.last_name.same',
                category: ClientDuplicateSignalCategory::PersonIdentity,
                description: 'Les deux particuliers ont le même nom normalisé.',
                strength: ClientDuplicateSignalStrength::Moderate,
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('last_name', $first->lastName, $first->lastNameNormalized, $second->lastName, $second->lastNameNormalized),
                ],
            );
        }

        $firstFullName = $this->personFullName($first);
        $secondFullName = $this->personFullName($second);

        if ($this->same($firstFullName, $secondFullName)) {
            $signals[] = $this->signal(
                code: 'person_identity.full_name.same',
                category: ClientDuplicateSignalCategory::PersonIdentity,
                description: 'Les deux particuliers ont la même identité complète normalisée.',
                strength: ClientDuplicateSignalStrength::Strong,
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('full_name', $this->personFullNameOriginal($first), $firstFullName, $this->personFullNameOriginal($second), $secondFullName),
                ],
            );
        }
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function addEstablishmentSignals(array &$signals, ClientComparisonProfile $first, ClientComparisonProfile $second): void
    {
        foreach ($first->establishments as $firstEstablishment) {
            foreach ($second->establishments as $secondEstablishment) {
                if (! $this->same($firstEstablishment->normalizedName, $secondEstablishment->normalizedName)) {
                    continue;
                }

                $signals[] = $this->signal(
                    code: 'establishment.name.same',
                    category: ClientDuplicateSignalCategory::Establishment,
                    description: 'Deux établissements ont le même nom normalisé.',
                    strength: ClientDuplicateSignalStrength::Moderate,
                    left: $this->establishmentReference($first, $firstEstablishment),
                    right: $this->establishmentReference($second, $secondEstablishment),
                    values: [
                        $this->comparedValue('name', $firstEstablishment->name, $firstEstablishment->normalizedName, $secondEstablishment->name, $secondEstablishment->normalizedName),
                    ],
                );
            }
        }
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function addAddressSignals(array &$signals, ClientComparisonProfile $first, ClientComparisonProfile $second): void
    {
        foreach ($first->addresses as $firstAddress) {
            foreach ($second->addresses as $secondAddress) {
                $sameLine1 = $firstAddress->line1Normalized !== ''
                    && $firstAddress->line1Normalized === $secondAddress->line1Normalized;
                $samePostalCode = $firstAddress->postalCodeNormalized === $secondAddress->postalCodeNormalized;
                $sameCity = $firstAddress->cityNormalized === $secondAddress->cityNormalized;
                $sameCountry = $firstAddress->countryNormalized === $secondAddress->countryNormalized;

                $hasLocality = $firstAddress->postalCodeNormalized !== null
                    || $firstAddress->cityNormalized !== null
                    || $secondAddress->postalCodeNormalized !== null
                    || $secondAddress->cityNormalized !== null;

                if ($sameLine1 && $samePostalCode && $sameCity && $sameCountry && $hasLocality) {
                    $signals[] = $this->signal(
                        code: 'address.full.same',
                        category: ClientDuplicateSignalCategory::Address,
                        description: 'Les deux clients partagent une adresse complète identique.',
                        strength: ClientDuplicateSignalStrength::Strong,
                        left: $this->addressReference($first, $firstAddress),
                        right: $this->addressReference($second, $secondAddress),
                        values: $this->addressValues($firstAddress, $secondAddress),
                    );

                    continue;
                }

                if ($samePostalCode && $sameCity && $sameCountry && $hasLocality) {
                    $signals[] = $this->signal(
                        code: 'address.locality.same',
                        category: ClientDuplicateSignalCategory::Address,
                        description: 'Les deux clients partagent le même code postal et la même ville.',
                        strength: ClientDuplicateSignalStrength::Weak,
                        left: $this->addressReference($first, $firstAddress),
                        right: $this->addressReference($second, $secondAddress),
                        values: [
                            $this->comparedValue('postal_code', $firstAddress->postalCode, $firstAddress->postalCodeNormalized, $secondAddress->postalCode, $secondAddress->postalCodeNormalized),
                            $this->comparedValue('city', $firstAddress->city, $firstAddress->cityNormalized, $secondAddress->city, $secondAddress->cityNormalized),
                            $this->comparedValue('country', $firstAddress->country, $firstAddress->countryNormalized, $secondAddress->country, $secondAddress->countryNormalized),
                        ],
                    );

                    continue;
                }

                if ($sameLine1) {
                    $signals[] = $this->signal(
                        code: 'address.line1.same',
                        category: ClientDuplicateSignalCategory::Address,
                        description: 'Les deux clients partagent la même première ligne d’adresse normalisée.',
                        strength: ClientDuplicateSignalStrength::Weak,
                        left: $this->addressReference($first, $firstAddress),
                        right: $this->addressReference($second, $secondAddress),
                        values: [
                            $this->comparedValue('line_1', $firstAddress->line1, $firstAddress->line1Normalized, $secondAddress->line1, $secondAddress->line1Normalized),
                        ],
                    );
                }
            }
        }
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function addContactSignals(array &$signals, ClientComparisonProfile $first, ClientComparisonProfile $second): void
    {
        foreach ($first->contacts as $firstContact) {
            foreach ($second->contacts as $secondContact) {
                foreach ($firstContact->methods as $firstMethod) {
                    foreach ($secondContact->methods as $secondMethod) {
                        if ($firstMethod->channel !== $secondMethod->channel) {
                            continue;
                        }

                        if (! $this->same($firstMethod->normalizedValue, $secondMethod->normalizedValue)) {
                            continue;
                        }

                        if ($firstMethod->channel === 'email') {
                            $signals[] = $this->contactSignal(
                                code: 'email.same',
                                category: ClientDuplicateSignalCategory::Email,
                                description: 'Deux moyens de contact partagent le même e-mail normalisé.',
                                first: $first,
                                second: $second,
                                firstContact: $firstContact,
                                secondContact: $secondContact,
                                firstMethod: $firstMethod,
                                secondMethod: $secondMethod,
                            );
                        }

                        if ($firstMethod->channel === 'phone') {
                            $signals[] = $this->contactSignal(
                                code: 'phone.same',
                                category: ClientDuplicateSignalCategory::Phone,
                                description: 'Deux moyens de contact partagent le même téléphone normalisé.',
                                first: $first,
                                second: $second,
                                firstContact: $firstContact,
                                secondContact: $secondContact,
                                firstMethod: $firstMethod,
                                secondMethod: $secondMethod,
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     */
    private function addWebsiteSignal(array &$signals, ClientComparisonProfile $first, ClientComparisonProfile $second): void
    {
        $firstWebsite = $this->websiteNormalizer->normalize($first->website);
        $secondWebsite = $this->websiteNormalizer->normalize($second->website);

        if (! $this->same($firstWebsite, $secondWebsite)) {
            return;
        }

        $signals[] = $this->signal(
            code: 'website.same',
            category: ClientDuplicateSignalCategory::Website,
            description: 'Les deux clients partagent le même site internet normalisé.',
            strength: ClientDuplicateSignalStrength::Moderate,
            left: $this->clientReference($first),
            right: $this->clientReference($second),
            values: [
                $this->comparedValue('website', $first->website, $firstWebsite, $second->website, $secondWebsite),
            ],
        );
    }

    private function contactSignal(
        string $code,
        ClientDuplicateSignalCategory $category,
        string $description,
        ClientComparisonProfile $first,
        ClientComparisonProfile $second,
        ClientComparisonContact $firstContact,
        ClientComparisonContact $secondContact,
        ClientComparisonContactMethod $firstMethod,
        ClientComparisonContactMethod $secondMethod,
    ): ClientDuplicateSignal {
        return $this->signal(
            code: $code,
            category: $category,
            description: $description,
            strength: ClientDuplicateSignalStrength::Strong,
            left: $this->contactMethodReference($first, $firstContact, $firstMethod),
            right: $this->contactMethodReference($second, $secondContact, $secondMethod),
            values: [
                $this->comparedValue('value', $firstMethod->value, $firstMethod->normalizedValue, $secondMethod->value, $secondMethod->normalizedValue),
            ],
        );
    }

    /**
     * @return list<ClientDuplicateIncompatibility>
     */
    private function incompatibilities(ClientComparisonProfile $first, ClientComparisonProfile $second): array
    {
        if (
            ! $first->isCompany()
            || ! $second->isCompany()
            || $first->normalizedSiren === null
            || $second->normalizedSiren === null
            || $first->normalizedSiren === $second->normalizedSiren
        ) {
            return [];
        }

        return [
            new ClientDuplicateIncompatibility(
                code: 'distinct_known_siren',
                description: 'Les deux sociétés ont des SIREN connus différents et ne sont pas fusionnables.',
                left: $this->clientReference($first),
                right: $this->clientReference($second),
                values: [
                    $this->comparedValue('siren', $first->siren, $first->normalizedSiren, $second->siren, $second->normalizedSiren),
                ],
            ),
        ];
    }

    /**
     * @param  list<ClientDuplicateComparedValue>  $values
     */
    private function signal(
        string $code,
        ClientDuplicateSignalCategory $category,
        string $description,
        ClientDuplicateSignalStrength $strength,
        ClientDuplicateSignalReference $left,
        ClientDuplicateSignalReference $right,
        array $values,
    ): ClientDuplicateSignal {
        return new ClientDuplicateSignal(
            code: $code,
            category: $category,
            description: $description,
            strength: $strength,
            left: $left,
            right: $right,
            values: $values,
        );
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

    private function establishmentReference(ClientComparisonProfile $profile, ClientComparisonEstablishment $establishment): ClientDuplicateSignalReference
    {
        return new ClientDuplicateSignalReference(
            clientId: $profile->clientId,
            recordType: 'client_establishment',
            recordId: $establishment->establishmentId,
            ownerType: 'client',
            ownerId: $profile->clientId,
        );
    }

    private function addressReference(ClientComparisonProfile $profile, ClientComparisonAddress $address): ClientDuplicateSignalReference
    {
        return new ClientDuplicateSignalReference(
            clientId: $profile->clientId,
            recordType: 'client_address',
            recordId: $address->addressId,
            ownerType: $address->ownerType,
            ownerId: $address->ownerId,
        );
    }

    private function contactMethodReference(
        ClientComparisonProfile $profile,
        ClientComparisonContact $contact,
        ClientComparisonContactMethod $method,
    ): ClientDuplicateSignalReference {
        return new ClientDuplicateSignalReference(
            clientId: $profile->clientId,
            recordType: 'client_contact_method',
            recordId: $method->contactMethodId,
            ownerType: 'client_contact',
            ownerId: $contact->contactId,
        );
    }

    /**
     * @return list<ClientDuplicateComparedValue>
     */
    private function addressValues(ClientComparisonAddress $first, ClientComparisonAddress $second): array
    {
        return [
            $this->comparedValue('line_1', $first->line1, $first->line1Normalized, $second->line1, $second->line1Normalized),
            $this->comparedValue('postal_code', $first->postalCode, $first->postalCodeNormalized, $second->postalCode, $second->postalCodeNormalized),
            $this->comparedValue('city', $first->city, $first->cityNormalized, $second->city, $second->cityNormalized),
            $this->comparedValue('country', $first->country, $first->countryNormalized, $second->country, $second->countryNormalized),
        ];
    }

    private function comparedValue(
        string $field,
        ?string $leftOriginal,
        ?string $leftNormalized,
        ?string $rightOriginal,
        ?string $rightNormalized,
    ): ClientDuplicateComparedValue {
        return new ClientDuplicateComparedValue(
            field: $field,
            leftOriginal: $leftOriginal,
            leftNormalized: $leftNormalized,
            rightOriginal: $rightOriginal,
            rightNormalized: $rightNormalized,
        );
    }

    private function personFullName(ClientComparisonProfile $profile): ?string
    {
        $parts = array_filter(
            [$profile->firstNameNormalized, $profile->lastNameNormalized],
            static fn (?string $value): bool => $value !== null && $value !== '',
        );

        return $parts === [] ? null : implode(' ', $parts);
    }

    private function personFullNameOriginal(ClientComparisonProfile $profile): ?string
    {
        $parts = array_filter(
            [$profile->firstName, $profile->lastName],
            static fn (?string $value): bool => $value !== null && trim($value) !== '',
        );

        return $parts === [] ? null : trim(implode(' ', $parts));
    }

    private function same(?string $left, ?string $right): bool
    {
        return $left !== null && $right !== null && $left !== '' && $left === $right;
    }

    /**
     * @return array{0: ClientComparisonProfile, 1: ClientComparisonProfile}
     */
    private function orderedProfiles(ClientDuplicatePreselection $preselection): array
    {
        $first = $preselection->firstProfile;
        $second = $preselection->secondProfile;

        if ($first->clientId === $second->clientId) {
            throw new InvalidArgumentException('Une paire de doublons ne peut pas contenir deux fois le même client.');
        }

        return $first->clientId < $second->clientId
            ? [$first, $second]
            : [$second, $first];
    }
}
