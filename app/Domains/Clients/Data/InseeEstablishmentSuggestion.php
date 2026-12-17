<?php

namespace App\Domains\Clients\Data;

/**
 * Normalized, read-only proposal for one establishment returned by the INSEE Sirene API.
 */
final readonly class InseeEstablishmentSuggestion
{
    /**
     * @param  array{
     *     line_1: ?string,
     *     line_2: ?string,
     *     line_3: ?string,
     *     postal_code: ?string,
     *     city: ?string,
     *     country_code: ?string,
     *     country: ?string
     * }|null  $address
     */
    public function __construct(
        public string $siret,
        public ?string $name,
        public ?string $apeCode,
        public ?string $administrativeStatus,
        public bool $isHeadOffice,
        public ?array $address,
    ) {}

    /**
     * Map a raw Sirene establishment record through the validated company mapping.
     *
     * Returns null when the record does not provide a valid, coherent SIRET.
     *
     * @param  array<string, mixed>  $establishment
     */
    public static function fromEstablishment(array $establishment): ?self
    {
        $company = InseeCompanySuggestion::fromEstablishment($establishment);

        if ($company->siret === null) {
            return null;
        }

        return new self(
            siret: $company->siret,
            name: $company->tradeName ?? $company->legalName,
            apeCode: $company->apeCode,
            administrativeStatus: $company->establishmentAdministrativeStatus,
            isHeadOffice: ($establishment['etablissementSiege'] ?? false) === true,
            address: $company->address,
        );
    }
}
