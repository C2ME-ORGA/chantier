<?php

namespace App\\Domains\\Clients\\Data;

/**
 * Normalized, read-only proposal mapped from an INSEE Sirene response.
 *
 * Values are suggestions only: callers must never apply them over existing
 * form state without an explicit user decision.
 */
final readonly class InseeCompanySuggestion
{
    /**
     * @param  array{line_1: ?string, postal_code: ?string, city: ?string, country_code: string, country: string}|null  $address
     */
    public function __construct(
        public ?string $legalName,
        public ?string $tradeName,
        public ?string $siren,
        public ?string $siret,
        public ?string $apeCode,
        public ?string $legalForm,
        public ?string $administrativeStatus,
        public ?string $incorporationDate,
        public ?array $address,
        public string $source = 'INSEE',
    ) {}

    /** @param array<string, mixed> $unit */
    public static function fromLegalUnit(array $unit): self
    {
        return new self(
            legalName: self::stringValue($unit['denominationUniteLegale'] ?? null),
            tradeName: self::firstString($unit, [
                'denominationUsuelle1UniteLegale',
                'denominationUsuelle2UniteLegale',
                'denominationUsuelle3UniteLegale',
                'nomUsageUniteLegale',
            ]),
            siren: self::stringValue($unit['siren'] ?? null),
            siret: null,
            apeCode: self::stringValue($unit['activitePrincipaleUniteLegale'] ?? null),
            legalForm: self::stringValue($unit['categorieJuridiqueUniteLegale'] ?? null),
            administrativeStatus: self::stringValue($unit['etatAdministratifUniteLegale'] ?? null),
            incorporationDate: self::stringValue($unit['dateCreationUniteLegale'] ?? null),
            address: null,
        );
    }

    /** @param array<string, mixed> $establishment */
    public static function fromEstablishment(array $establishment): self
    {
        $unit = is_array($establishment['uniteLegale'] ?? null)
            ? $establishment['uniteLegale']
            : [];

        $address = is_array($establishment['adresseEtablissement'] ?? null)
            ? $establishment['adresseEtablissement']
            : [];

        $legal = self::fromLegalUnit($unit);
        $street = self::joinAddress([
            $address['numeroVoieEtablissement'] ?? null,
            $address['indiceRepetitionEtablissement'] ?? null,
            $address['typeVoieEtablissement'] ?? null,
            $address['libelleVoieEtablissement'] ?? null,
        ]);

        $addressData = ($street !== null
            || self::stringValue($address['codePostalEtablissement'] ?? null) !== null
            || self::stringValue($address['libelleCommuneEtablissement'] ?? null) !== null)
            ? [
                'line_1' => $street,
                'postal_code' => self::stringValue($address['codePostalEtablissement'] ?? null),
                'city' => self::stringValue($address['libelleCommuneEtablissement'] ?? null),
                'country_code' => 'FR',
                'country' => 'France',
            ]
            : null;

        return new self(
            legalName: $legal->legalName,
            tradeName: self::firstString($establishment, [
                'enseigne1Etablissement',
                'enseigne2Etablissement',
                'enseigne3Etablissement',
            ]) ?? $legal->tradeName,
            siren: self::stringValue($establishment['siren'] ?? $unit['siren'] ?? null),
            siret: self::stringValue($establishment['siret'] ?? null),
            apeCode: self::stringValue($establishment['activitePrincipaleEtablissement'] ?? null)
                ?? $legal->apeCode,
            legalForm: $legal->legalForm,
            administrativeStatus: self::stringValue($establishment['etatAdministratifEtablissement'] ?? null),
            incorporationDate: $legal->incorporationDate,
            address: $addressData,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'legal_name' => $this->legalName,
            'trade_name' => $this->tradeName,
            'siren' => $this->siren,
            'siret' => $this->siret,
            'ape_code' => $this->apeCode,
            'legal_form' => $this->legalForm,
            'administrative_status' => $this->administrativeStatus,
            'incorporation_date' => $this->incorporationDate,
            'address' => $this->address,
            'source' => $this->source,
        ];
    }

    /**
     * Apply only fields explicitly selected by the user.
     *
     * Existing non-empty values are preserved unless the caller separately
     * confirms that those fields may be overwritten.
     *
     * @param array<string, mixed> $current
     * @param list<string> $selectedFields
     * @param list<string> $confirmedOverwriteFields
     * @return array<string, mixed>
     */
    public function applySelectedFields(
        array $current,
        array $selectedFields,
        array $confirmedOverwriteFields = [],
    ): array {
        $proposals = $this->toArray();
        $allowedFields = [
            'legal_name',
            'trade_name',
            'siren',
            'siret',
            'ape_code',
            'legal_form',
            'incorporation_date',
        ];

        foreach ($selectedFields as $field) {
            if (! in_array($field, $allowedFields, true)) {
                continue;
            }

            $proposal = $proposals[$field] ?? null;

            if ($proposal === null) {
                continue;
            }

            $existing = $current[$field] ?? null;
            $hasExistingValue = is_string($existing)
                ? trim($existing) !== ''
                : $existing !== null;

            if ($hasExistingValue && ! in_array($field, $confirmedOverwriteFields, true)) {
                continue;
            }

            $current[$field] = $proposal;
        }

        return $current;
    }

    /** @param array<string, mixed> $values
     *  @param list<string> $keys
     */
    private static function firstString(array $values, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = self::stringValue($values[$key] ?? null);

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private static function stringValue(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    /** @param list<mixed> $parts */
    private static function joinAddress(array $parts): ?string
    {
        $parts = array_values(array_filter(
            array_map(self::stringValue(...), $parts),
            static fn (?string $part): bool => $part !== null,
        ));

        return $parts === [] ? null : implode(' ', $parts);
    }
}
