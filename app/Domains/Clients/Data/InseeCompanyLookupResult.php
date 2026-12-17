<?php

namespace App\Domains\Clients\Data;

/**
 * Typed outcome of an INSEE company search.
 *
 * The result only exposes the normalized suggestion, never the raw INSEE
 * payload or technical details of the remote call.
 */
final readonly class InseeCompanyLookupResult
{
    private function __construct(
        public string $identifier,
        public InseeCompanyLookupStatus $status,
        public ?InseeCompanySuggestion $suggestion = null,
        public ?InseeCompanyLookupReason $reason = null,
    ) {}

    public static function found(string $identifier, InseeCompanySuggestion $suggestion): self
    {
        return new self(
            identifier: $identifier,
            status: InseeCompanyLookupStatus::Found,
            suggestion: $suggestion,
        );
    }

    public static function notFound(string $identifier): self
    {
        return new self(
            identifier: $identifier,
            status: InseeCompanyLookupStatus::NotFound,
        );
    }

    public static function invalid(string $identifier, InseeCompanyLookupReason $reason): self
    {
        return new self(
            identifier: $identifier,
            status: InseeCompanyLookupStatus::Invalid,
            reason: $reason,
        );
    }

    public static function unavailable(string $identifier, InseeCompanyLookupReason $reason): self
    {
        return new self(
            identifier: $identifier,
            status: InseeCompanyLookupStatus::Unavailable,
            reason: $reason,
        );
    }

    public function isFound(): bool
    {
        return $this->status === InseeCompanyLookupStatus::Found;
    }

    public function isNotFound(): bool
    {
        return $this->status === InseeCompanyLookupStatus::NotFound;
    }

    public function isInvalid(): bool
    {
        return $this->status === InseeCompanyLookupStatus::Invalid;
    }

    public function isUnavailable(): bool
    {
        return $this->status === InseeCompanyLookupStatus::Unavailable;
    }

    public function hasSuggestion(): bool
    {
        return $this->suggestion !== null;
    }

    /**
     * Generic French explanation suitable for a future interface.
     */
    public function explanation(): string
    {
        return match ($this->status) {
            InseeCompanyLookupStatus::Found => 'Entreprise trouvée dans le répertoire Sirene de l’INSEE.',
            InseeCompanyLookupStatus::NotFound => 'Aucune entreprise trouvée dans le répertoire Sirene de l’INSEE pour cet identifiant.',
            InseeCompanyLookupStatus::Invalid => 'L’identifiant fourni est invalide.',
            InseeCompanyLookupStatus::Unavailable => $this->unavailableExplanation(),
        };
    }

    private function unavailableExplanation(): string
    {
        return match ($this->reason) {
            InseeCompanyLookupReason::NotConfigured => 'La recherche dans le répertoire Sirene de l’INSEE n’est pas configurée.',
            InseeCompanyLookupReason::ConnectionError => 'Le service de recherche Sirene de l’INSEE est temporairement injoignable.',
            InseeCompanyLookupReason::HttpError, InseeCompanyLookupReason::UnexpectedResponse => 'Le service de recherche Sirene de l’INSEE a renvoyé une réponse inexploitable.',
            InseeCompanyLookupReason::InsufficientData => 'Les informations retournées par le répertoire Sirene de l’INSEE sont insuffisantes pour proposer une entreprise.',
            InseeCompanyLookupReason::InconsistentIdentifiers => 'Les informations retournées par le répertoire Sirene de l’INSEE ne correspondent pas à l’identifiant recherché.',
            InseeCompanyLookupReason::InvalidIdentifier,
            InseeCompanyLookupReason::UnexpectedError,
            null => 'La recherche dans le répertoire Sirene de l’INSEE a échoué de manière inattendue.',
        };
    }
}
