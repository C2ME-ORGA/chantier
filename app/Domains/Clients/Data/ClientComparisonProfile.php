<?php

namespace App\Domains\Clients\Data;

final readonly class ClientComparisonProfile
{
    /**
     * @param  list<ClientComparisonEstablishment>  $establishments
     * @param  list<ClientComparisonAddress>  $addresses
     * @param  list<ClientComparisonContact>  $contacts
     */
    public function __construct(
        public int $clientId,
        public string $clientType,
        public string $reference,
        public bool $archived,
        public bool $merged,
        public ?int $mergedIntoClientId,
        public ?string $legalName,
        public ?string $legalNameNormalized,
        public ?string $legalNameWithoutLegalForm,
        public ?string $tradeName,
        public ?string $tradeNameNormalized,
        public ?string $legalForm,
        public ?string $siren,
        public ?string $normalizedSiren,
        public ?string $vatNumber,
        public ?string $normalizedVatNumber,
        public ?string $website,
        public ?string $firstName,
        public ?string $firstNameNormalized,
        public ?string $lastName,
        public ?string $lastNameNormalized,
        public array $establishments,
        public array $addresses,
        public array $contacts,
    ) {}

    public function isCompany(): bool
    {
        return $this->clientType === 'company';
    }

    public function isIndividual(): bool
    {
        return $this->clientType === 'individual';
    }

    public function isArchived(): bool
    {
        return $this->archived;
    }

    public function isMerged(): bool
    {
        return $this->merged;
    }

    public function hasSameClientTypeAs(self $other): bool
    {
        return $this->clientType === $other->clientType;
    }

    /**
     * Two companies with two different known SIREN cannot be merged.
     */
    public function hasConflictingSirenWith(self $other): bool
    {
        if (! $this->isCompany() || ! $other->isCompany()) {
            return false;
        }

        return $this->normalizedSiren !== null
            && $other->normalizedSiren !== null
            && $this->normalizedSiren !== $other->normalizedSiren;
    }
}
