<?php

namespace App\Domains\Clients\Data;

final readonly class InseeVerificationResult
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    private function __construct(
        public string $identifier,
        public InseeVerificationStatus $status,
        public ?array $data = null,
        public ?string $reason = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function verified(string $identifier, array $data): self
    {
        return new self($identifier, InseeVerificationStatus::VERIFIED, $data);
    }

    public static function notFound(string $identifier): self
    {
        return new self($identifier, InseeVerificationStatus::NOT_FOUND);
    }

    public static function unavailable(string $identifier, string $reason): self
    {
        return new self($identifier, InseeVerificationStatus::UNAVAILABLE, reason: $reason);
    }

    public function isVerified(): bool
    {
        return $this->status === InseeVerificationStatus::VERIFIED;
    }

    public function wasFound(): bool
    {
        return $this->isVerified();
    }

    public function isUnavailable(): bool
    {
        return $this->status === InseeVerificationStatus::UNAVAILABLE;
    }
}
