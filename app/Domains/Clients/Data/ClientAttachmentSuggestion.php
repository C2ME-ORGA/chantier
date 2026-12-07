<?php

namespace App\Domains\Clients\Data;

/**
 * Read-only proposal to reuse an existing client instead of creating a new one.
 *
 * The suggestion never links or merges records. It only exposes the identity
 * fields required to make an informed choice in the creation form.
 */
final readonly class ClientAttachmentSuggestion
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public int $clientId,
        public string $reference,
        public ?string $legalName,
        public ?string $tradeName,
        public ?string $siren,
        public ?string $siret,
        public ?string $address,
        public array $reasons,
        public int $score,
        public ClientDuplicateLevel $level,
        public bool $sirenMatch,
        public bool $hasIncompatibleSiren,
    ) {}

    public function displayName(): string
    {
        if ($this->legalName !== null && $this->legalName !== '') {
            return $this->legalName;
        }

        if ($this->tradeName !== null && $this->tradeName !== '') {
            return $this->tradeName;
        }

        return $this->reference;
    }
}
