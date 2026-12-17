<?php

namespace App\Domains\Clients\Data;

use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use App\Domains\Clients\Rules\SirenRule;
use App\Domains\Clients\Rules\SiretRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * Normalized, read-only proposal mapped from an INSEE Sirene response.
 *
 * Values are suggestions only: callers must explicitly decide per field
 * whether to keep, complete or replace existing state. Persistent writes
 * remain the responsibility of the domain Actions.
 */
final readonly class InseeCompanySuggestion
{
    /** @var list<string> */
    private const ALLOWED_COMPANY_FIELDS = [
        'legal_name',
        'trade_name',
        'siren',
        'siret',
        'ape_code',
        'incorporation_date',
    ];

    /** @var list<string> */
    private const ALLOWED_ESTABLISHMENT_FIELDS = [
        'name',
        'is_head_office',
    ];

    /** @var list<string> */
    private const ALLOWED_ADDRESS_FIELDS = [
        'line_1',
        'line_2',
        'line_3',
        'postal_code',
        'city',
        'country_code',
        'country',
    ];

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
        public ?string $legalName,
        public ?string $tradeName,
        public ?string $siren,
        public ?string $siret,
        public ?string $apeCode,
        public ?string $legalFormCode,
        public ?string $legalUnitAdministrativeStatus,
        public ?string $establishmentAdministrativeStatus,
        public ?string $incorporationDate,
        public ?array $address,
        public ?bool $isHeadOffice = null,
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
            ]),
            siren: self::validSiren(self::stringValue($unit['siren'] ?? null)),
            siret: null,
            apeCode: self::stringValue($unit['activitePrincipaleUniteLegale'] ?? null),
            legalFormCode: self::stringValue($unit['categorieJuridiqueUniteLegale'] ?? null),
            legalUnitAdministrativeStatus: self::stringValue($unit['etatAdministratifUniteLegale'] ?? null),
            establishmentAdministrativeStatus: null,
            incorporationDate: self::stringValue($unit['dateCreationUniteLegale'] ?? null),
            address: null,
            isHeadOffice: null,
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

        [$siren, $siret] = self::coherentIdentifiers(
            unitSiren: $legal->siren,
            establishmentSiren: self::stringValue($establishment['siren'] ?? null),
            siret: self::stringValue($establishment['siret'] ?? null),
        );

        return new self(
            legalName: $legal->legalName,
            tradeName: self::stringValue($establishment['denominationUsuelleEtablissement'] ?? null)
                ?? $legal->tradeName,
            siren: $siren,
            siret: $siret,
            apeCode: self::stringValue($establishment['activitePrincipaleEtablissement'] ?? null)
                ?? $legal->apeCode,
            legalFormCode: $legal->legalFormCode,
            legalUnitAdministrativeStatus: $legal->legalUnitAdministrativeStatus,
            establishmentAdministrativeStatus: self::stringValue($establishment['etatAdministratifEtablissement'] ?? null),
            incorporationDate: $legal->incorporationDate,
            address: self::mapAddress($address),
            isHeadOffice: self::nullableBoolean($establishment['etablissementSiege'] ?? null),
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
            'legal_form_code' => $this->legalFormCode,
            'legal_unit_administrative_status' => $this->legalUnitAdministrativeStatus,
            'establishment_administrative_status' => $this->establishmentAdministrativeStatus,
            'incorporation_date' => $this->incorporationDate,
            'address' => $this->address,
            'is_head_office' => $this->isHeadOffice,
            'source' => $this->source,
        ];
    }

    /**
     * Apply an explicit decision for each selected company field.
     *
     * Only whitelisted company form fields can be changed. Address, statuses,
     * source and legal form code are never applied through this method.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, InseeFieldDecision|string>  $decisions
     */
    public function applySelectedFields(array $current, array $decisions): InseeSuggestionApplicationResult
    {
        return self::applyFieldDecisions(
            $current,
            $this->toArray(),
            $decisions,
            self::ALLOWED_COMPANY_FIELDS,
        );
    }

    /**
     * Apply an explicit decision for each selected establishment field.
     *
     * Only the whitelisted establishment form fields (`name` and
     * `is_head_office`) can be changed. The searched SIRET, legal unit data,
     * administrative statuses, address and source are never applied here.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, InseeFieldDecision|string>  $decisions
     */
    public function applySelectedEstablishmentFields(array $current, array $decisions): InseeSuggestionApplicationResult
    {
        return self::applyFieldDecisions(
            $current,
            [
                'name' => $this->tradeName ?? $this->legalName,
                'is_head_office' => $this->isHeadOffice,
            ],
            $decisions,
            self::ALLOWED_ESTABLISHMENT_FIELDS,
        );
    }

    /**
     * Apply an explicit decision for each selected address subfield.
     *
     * Unrelated address keys (label, types, ownership, primary flag, etc.)
     * are always preserved. A missing proposal never erases an existing value.
     *
     * @param  array<string, mixed>  $currentAddress
     * @param  array<string, InseeFieldDecision|string>  $decisions
     */
    public function applySelectedAddressFields(array $currentAddress, array $decisions): InseeSuggestionApplicationResult
    {
        return self::applyFieldDecisions(
            $currentAddress,
            $this->address ?? [],
            $decisions,
            self::ALLOWED_ADDRESS_FIELDS,
        );
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $proposals
     * @param  array<array-key, InseeFieldDecision|string>  $decisions
     * @param  list<string>  $allowedFields
     */
    private static function applyFieldDecisions(
        array $values,
        array $proposals,
        array $decisions,
        array $allowedFields,
    ): InseeSuggestionApplicationResult {
        $appliedFields = [];
        $keptFields = [];
        $ignoredFields = [];

        foreach ($decisions as $field => $decisionValue) {
            if (! is_string($field) || ! in_array($field, $allowedFields, true)) {
                if (is_string($field)) {
                    $ignoredFields[$field] = InseeSuggestionApplicationResult::REASON_FIELD_NOT_ALLOWED;
                }

                continue;
            }

            $decision = self::resolveDecision($decisionValue);

            if ($decision === null) {
                $ignoredFields[$field] = InseeSuggestionApplicationResult::REASON_DECISION_INVALID;

                continue;
            }

            if ($decision === InseeFieldDecision::Keep) {
                $keptFields[] = $field;

                continue;
            }

            $proposal = $proposals[$field] ?? null;

            if ((! is_string($proposal) && ! is_bool($proposal))
                || (is_string($proposal) && trim($proposal) === '')) {
                $ignoredFields[$field] = InseeSuggestionApplicationResult::REASON_PROPOSAL_MISSING;

                continue;
            }

            if ($decision === InseeFieldDecision::CompleteIfEmpty && self::hasExistingValue($values[$field] ?? null)) {
                $keptFields[] = $field;

                continue;
            }

            $values[$field] = $proposal;
            $appliedFields[] = $field;
        }

        return new InseeSuggestionApplicationResult(
            $values,
            $appliedFields,
            $keptFields,
            $ignoredFields,
        );
    }

    private static function resolveDecision(mixed $decision): ?InseeFieldDecision
    {
        if ($decision instanceof InseeFieldDecision) {
            return $decision;
        }

        if (! is_string($decision)) {
            return null;
        }

        return InseeFieldDecision::tryFrom($decision);
    }

    private static function hasExistingValue(mixed $value): bool
    {
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private static function coherentIdentifiers(?string $unitSiren, ?string $establishmentSiren, ?string $siret): array
    {
        $candidateSirens = array_values(array_unique(array_filter(
            [self::validSiren($unitSiren), self::validSiren($establishmentSiren)],
            static fn (?string $siren): bool => $siren !== null,
        )));

        if (count($candidateSirens) > 1) {
            return [null, null];
        }

        $siren = $candidateSirens[0] ?? null;
        $validSiret = self::validSiret($siret);

        if ($validSiret === null) {
            return [$siren, null];
        }

        if ($siren === null) {
            return [substr($validSiret, 0, 9), $validSiret];
        }

        if (! self::passesIdentifierRule(new SiretRule($siren), 'siret', $validSiret)) {
            return [null, null];
        }

        return [$siren, $validSiret];
    }

    private static function validSiren(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            $normalized = (new SirenNormalizer)->normalize($value);
        } catch (InvalidArgumentException) {
            return null;
        }

        return self::passesIdentifierRule(new SirenRule, 'siren', $normalized)
            ? $normalized
            : null;
    }

    private static function validSiret(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            $normalized = (new SiretNormalizer)->normalize($value);
        } catch (InvalidArgumentException) {
            return null;
        }

        return self::passesIdentifierRule(new SiretRule, 'siret', $normalized)
            ? $normalized
            : null;
    }

    private static function passesIdentifierRule(ValidationRule $rule, string $attribute, string $value): bool
    {
        return Validator::make(
            [$attribute => $value],
            [$attribute => [$rule]],
        )->passes();
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array{
     *     line_1: ?string,
     *     line_2: ?string,
     *     line_3: ?string,
     *     postal_code: ?string,
     *     city: ?string,
     *     country_code: ?string,
     *     country: ?string
     * }|null
     */
    private static function mapAddress(array $address): ?array
    {
        $foreignCountryCode = self::stringValue($address['codePaysEtrangerEtablissement'] ?? null);
        $foreignCountry = self::stringValue($address['libellePaysEtrangerEtablissement'] ?? null);
        $foreignCity = self::stringValue($address['libelleCommuneEtrangerEtablissement'] ?? null);
        $hasForeignIndicators = $foreignCountryCode !== null
            || $foreignCountry !== null
            || $foreignCity !== null;

        $frenchCity = self::stringValue($address['libelleCommuneEtablissement'] ?? null);
        $frenchCityCode = self::stringValue($address['codeCommuneEtablissement'] ?? null);
        $isReliablyFrench = ! $hasForeignIndicators
            && ($frenchCity !== null || $frenchCityCode !== null);

        $line1 = self::streetLine($address);
        $line2 = self::stringValue($address['complementAdresseEtablissement'] ?? null);
        $line3 = self::stringValue($address['distributionSpecialeEtablissement'] ?? null);
        $postalCode = self::stringValue($address['codePostalEtablissement'] ?? null);
        $city = $hasForeignIndicators ? $foreignCity : $frenchCity;
        $countryCode = $isReliablyFrench ? 'FR' : null;
        $country = $isReliablyFrench ? 'France' : ($hasForeignIndicators ? $foreignCountry : null);

        if ($line1 === null
            && $line2 === null
            && $line3 === null
            && $postalCode === null
            && $city === null
            && $countryCode === null
            && $country === null) {
            return null;
        }

        return [
            'line_1' => $line1,
            'line_2' => $line2,
            'line_3' => $line3,
            'postal_code' => $postalCode,
            'city' => $city,
            'country_code' => $countryCode,
            'country' => $country,
        ];
    }

    /** @param array<string, mixed> $address */
    private static function streetLine(array $address): ?string
    {
        return self::joinAddress([
            self::streetNumberPart($address),
            self::stringValue($address['typeVoieEtablissement'] ?? null),
            self::stringValue($address['libelleVoieEtablissement'] ?? null),
        ]);
    }

    /** @param array<string, mixed> $address */
    private static function streetNumberPart(array $address): ?string
    {
        $number = self::stringValue($address['numeroVoieEtablissement'] ?? null);

        if ($number === null) {
            return null;
        }

        $firstNumber = $number;
        $firstRepetition = self::stringValue($address['indiceRepetitionEtablissement'] ?? null);

        if ($firstRepetition !== null) {
            $firstNumber .= ' '.$firstRepetition;
        }

        $lastNumber = self::stringValue($address['dernierNumeroVoieEtablissement'] ?? null);

        if ($lastNumber === null) {
            return $firstNumber;
        }

        $lastNumberPart = $lastNumber;
        $lastRepetition = self::stringValue($address['indiceRepetitionDernierNumeroVoieEtablissement'] ?? null);

        if ($lastRepetition !== null) {
            $lastNumberPart .= ' '.$lastRepetition;
        }

        return $lastNumberPart === $firstNumber
            ? $firstNumber
            : $firstNumber.'-'.$lastNumberPart;
    }

    /** @param array<string, mixed> $values
     * @param  list<string>  $keys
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
        if (! is_string($value)) {
            return null;
        }

        $normalized = trim($value);

        return $normalized === '' ? null : $normalized;
    }

    private static function nullableBoolean(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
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
