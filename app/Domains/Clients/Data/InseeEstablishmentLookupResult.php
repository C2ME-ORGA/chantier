<?php

namespace App\Domains\Clients\Data;

/**
 * Typed outcome of an INSEE establishment search for a SIREN.
 *
 * Only normalized establishment suggestions are exposed, never the raw INSEE payload.
 */
final readonly class InseeEstablishmentLookupResult
{
    /**
     * @param  list<InseeEstablishmentSuggestion>  $establishments
     */
    private function __construct(
        public string $identifier,
        public InseeCompanyLookupStatus $status,
        public array $establishments = [],
        public ?InseeCompanyLookupReason $reason = null,
        public int $total = 0,
        public bool $truncated = false,
    ) {}

    /**
     * @param  list<InseeEstablishmentSuggestion>  $establishments
     * @param  int  $total  Total reported by INSEE, or the retained suggestion count when unavailable.
     * @param  bool  $truncated  True only when INSEE pagination proves more records exist than received.
     */
    public static function found(string $identifier, array $establishments, int $total = 0, bool $truncated = false): self
    {
        return new self(
            identifier: $identifier,
            status: InseeCompanyLookupStatus::Found,
            establishments: $establishments,
            total: $total,
            truncated: $truncated,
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

    public function hasEstablishments(): bool
    {
        return $this->establishments !== [];
    }
}
