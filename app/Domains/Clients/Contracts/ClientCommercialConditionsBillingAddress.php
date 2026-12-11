<?php

namespace App\Domains\Clients\Contracts;

/**
 * Active billing address exposed by the client commercial conditions contract.
 *
 * The address is always owned by the queried client, directly or through one
 * of its active establishments.
 */
final readonly class ClientCommercialConditionsBillingAddress
{
    public function __construct(
        public int $id,
        public ?string $label,
        public ?string $line1,
        public ?string $line2,
        public ?string $line3,
        public ?string $postalCode,
        public ?string $city,
        public ?string $region,
        public ?string $countryCode,
        public ?string $country,
        public ?int $establishmentId,
    ) {}
}
