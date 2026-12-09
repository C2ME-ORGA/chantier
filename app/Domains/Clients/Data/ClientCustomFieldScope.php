<?php

namespace App\Domains\Clients\Data;

/**
 * Client types a custom field definition applies to.
 */
enum ClientCustomFieldScope: string
{
    case All = 'all';
    case Company = 'company';
    case Individual = 'individual';

    public function label(): string
    {
        return match ($this) {
            self::All => 'Tous les clients',
            self::Company => 'Entreprises',
            self::Individual => 'Particuliers',
        };
    }

    public function matches(string $clientType): bool
    {
        return $this === self::All || $this->value === $clientType;
    }
}
