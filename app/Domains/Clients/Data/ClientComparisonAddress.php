<?php

namespace App\Domains\Clients\Data;

final readonly class ClientComparisonAddress
{
    public function __construct(
        public int $addressId,
        public string $line1,
        public string $line1Normalized,
        public ?string $postalCode,
        public ?string $postalCodeNormalized,
        public ?string $city,
        public ?string $cityNormalized,
        public ?string $countryCode,
        public ?string $countryCodeNormalized,
        public ?string $country,
        public ?string $countryNormalized,
        public ?string $ownerType,
        public ?int $ownerId,
    ) {}
}
