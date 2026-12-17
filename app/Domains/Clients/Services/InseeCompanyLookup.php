<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\InseeCompanyLookupReason;
use App\Domains\Clients\Data\InseeCompanyLookupResult;
use App\Domains\Clients\Data\InseeCompanySuggestion;
use App\Domains\Clients\Data\InseeEstablishmentLookupResult;
use App\Domains\Clients\Data\InseeEstablishmentSuggestion;
use App\Domains\Clients\Data\InseeVerificationResult;
use App\Domains\Clients\Data\InseeVerificationStatus;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Searches a company through the INSEE Sirene verifier and exposes typed,
 * interface-ready results without ever returning the raw INSEE payload.
 */
final class InseeCompanyLookup
{
    private const MAX_ESTABLISHMENTS = 100;

    public function __construct(
        private readonly InseeSireneVerifier $verifier,
    ) {}

    public function searchBySiren(string $siren): InseeCompanyLookupResult
    {
        try {
            $verification = $this->verifier->verifySiren($siren);
        } catch (InvalidArgumentException|ValidationException) {
            return InseeCompanyLookupResult::invalid(
                trim($siren),
                InseeCompanyLookupReason::InvalidIdentifier,
            );
        }

        $identifier = $verification->identifier;
        $statusResult = $this->resultFromStatus($verification, $identifier);

        if ($statusResult !== null) {
            return $statusResult;
        }

        return $this->resolveSirenSuggestion($verification, $identifier);
    }

    public function searchBySiret(string $siret, ?string $siren = null): InseeCompanyLookupResult
    {
        try {
            $verification = $this->verifier->verifySiret($siret, $siren);
        } catch (InvalidArgumentException|ValidationException) {
            return InseeCompanyLookupResult::invalid(
                trim($siret),
                InseeCompanyLookupReason::InvalidIdentifier,
            );
        }

        $identifier = $verification->identifier;
        $statusResult = $this->resultFromStatus($verification, $identifier);

        if ($statusResult !== null) {
            return $statusResult;
        }

        return $this->resolveSiretSuggestion($verification, $identifier);
    }

    public function searchEstablishmentsBySiren(string $siren): InseeEstablishmentLookupResult
    {
        try {
            $verification = $this->verifier->searchEstablishmentsBySiren($siren, self::MAX_ESTABLISHMENTS);
        } catch (InvalidArgumentException|ValidationException) {
            return InseeEstablishmentLookupResult::invalid(
                trim($siren),
                InseeCompanyLookupReason::InvalidIdentifier,
            );
        }

        $identifier = $verification->identifier;

        $statusResult = match ($verification->status) {
            InseeVerificationStatus::NOT_FOUND => InseeEstablishmentLookupResult::notFound($identifier),
            InseeVerificationStatus::UNAVAILABLE => InseeEstablishmentLookupResult::unavailable(
                $identifier,
                $this->mapUnavailableReason($verification->reason),
            ),
            InseeVerificationStatus::VERIFIED => null,
        };

        if ($statusResult !== null) {
            return $statusResult;
        }

        $data = $verification->data;

        if ($data === null || ! is_array($data['etablissements'] ?? null)) {
            return InseeEstablishmentLookupResult::unavailable(
                $identifier,
                InseeCompanyLookupReason::UnexpectedResponse,
            );
        }

        $receivedCount = count($data['etablissements']);
        $establishments = [];
        $seenSirets = [];

        foreach ($data['etablissements'] as $record) {
            if (! is_array($record)) {
                continue;
            }

            $suggestion = InseeEstablishmentSuggestion::fromEstablishment($record);

            if (! $suggestion instanceof InseeEstablishmentSuggestion) {
                continue;
            }

            if (! str_starts_with($suggestion->siret, $identifier) || isset($seenSirets[$suggestion->siret])) {
                continue;
            }

            $seenSirets[$suggestion->siret] = true;
            $establishments[] = $suggestion;
        }

        $apiTotal = $data['total'] ?? null;

        return InseeEstablishmentLookupResult::found(
            $identifier,
            $establishments,
            is_int($apiTotal) ? $apiTotal : count($establishments),
            is_int($apiTotal) && $apiTotal > $receivedCount,
        );
    }

    private function resultFromStatus(
        InseeVerificationResult $verification,
        string $identifier,
    ): ?InseeCompanyLookupResult {
        return match ($verification->status) {
            InseeVerificationStatus::NOT_FOUND => InseeCompanyLookupResult::notFound($identifier),
            InseeVerificationStatus::UNAVAILABLE => InseeCompanyLookupResult::unavailable(
                $identifier,
                $this->mapUnavailableReason($verification->reason),
            ),
            InseeVerificationStatus::VERIFIED => null,
        };
    }

    private function resolveSirenSuggestion(
        InseeVerificationResult $verification,
        string $identifier,
    ): InseeCompanyLookupResult {
        $data = $verification->data;

        if ($data === null) {
            return InseeCompanyLookupResult::unavailable(
                $identifier,
                InseeCompanyLookupReason::UnexpectedResponse,
            );
        }

        $suggestion = InseeCompanySuggestion::fromLegalUnit($data);

        if ($suggestion->siren === null) {
            return InseeCompanyLookupResult::unavailable(
                $identifier,
                $this->wasIdentifierProvided($data['siren'] ?? null)
                    ? InseeCompanyLookupReason::InconsistentIdentifiers
                    : InseeCompanyLookupReason::InsufficientData,
            );
        }

        if ($suggestion->siren !== $identifier) {
            return InseeCompanyLookupResult::unavailable(
                $identifier,
                InseeCompanyLookupReason::InconsistentIdentifiers,
            );
        }

        if (! $this->hasUsefulLegalUnitData($suggestion)) {
            return InseeCompanyLookupResult::unavailable(
                $identifier,
                InseeCompanyLookupReason::InsufficientData,
            );
        }

        return InseeCompanyLookupResult::found($identifier, $suggestion);
    }

    private function resolveSiretSuggestion(
        InseeVerificationResult $verification,
        string $identifier,
    ): InseeCompanyLookupResult {
        $data = $verification->data;

        if ($data === null) {
            return InseeCompanyLookupResult::unavailable(
                $identifier,
                InseeCompanyLookupReason::UnexpectedResponse,
            );
        }

        $suggestion = InseeCompanySuggestion::fromEstablishment($data);

        if ($suggestion->siret === null) {
            return InseeCompanyLookupResult::unavailable(
                $identifier,
                $this->wasIdentifierProvided($data['siret'] ?? null)
                    ? InseeCompanyLookupReason::InconsistentIdentifiers
                    : InseeCompanyLookupReason::InsufficientData,
            );
        }

        if (
            $suggestion->siret !== $identifier
            || $suggestion->siren === null
            || $suggestion->siren !== substr($identifier, 0, 9)
        ) {
            return InseeCompanyLookupResult::unavailable(
                $identifier,
                InseeCompanyLookupReason::InconsistentIdentifiers,
            );
        }

        if (! $this->hasUsefulEstablishmentData($suggestion)) {
            return InseeCompanyLookupResult::unavailable(
                $identifier,
                InseeCompanyLookupReason::InsufficientData,
            );
        }

        return InseeCompanyLookupResult::found($identifier, $suggestion);
    }

    private function wasIdentifierProvided(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private function hasUsefulLegalUnitData(InseeCompanySuggestion $suggestion): bool
    {
        return $suggestion->legalName !== null
            || $suggestion->tradeName !== null
            || $suggestion->apeCode !== null
            || $suggestion->legalFormCode !== null
            || $suggestion->legalUnitAdministrativeStatus !== null
            || $suggestion->incorporationDate !== null;
    }

    private function hasUsefulEstablishmentData(InseeCompanySuggestion $suggestion): bool
    {
        return $this->hasUsefulLegalUnitData($suggestion)
            || $suggestion->establishmentAdministrativeStatus !== null
            || $this->hasAddressData($suggestion->address);
    }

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
    private function hasAddressData(?array $address): bool
    {
        if ($address === null) {
            return false;
        }

        foreach ($address as $value) {
            if ($value !== null && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    private function mapUnavailableReason(?string $reason): InseeCompanyLookupReason
    {
        if ($reason === null) {
            return InseeCompanyLookupReason::UnexpectedError;
        }

        if (str_starts_with($reason, 'http_')) {
            return InseeCompanyLookupReason::HttpError;
        }

        return match ($reason) {
            'not_configured' => InseeCompanyLookupReason::NotConfigured,
            'connection_error' => InseeCompanyLookupReason::ConnectionError,
            'unexpected_response' => InseeCompanyLookupReason::UnexpectedResponse,
            default => InseeCompanyLookupReason::UnexpectedError,
        };
    }
}
