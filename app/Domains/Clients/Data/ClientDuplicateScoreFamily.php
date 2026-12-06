<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateScoreFamily: string
{
    case LegalIdentifier = 'legal_identifier';
    case CompanyName = 'company_name';
    case PersonIdentity = 'person_identity';
    case Address = 'address';
    case Email = 'email';
    case Phone = 'phone';
    case Website = 'website';

    public function label(): string
    {
        return match ($this) {
            self::LegalIdentifier => 'Identifiants légaux',
            self::CompanyName => 'Noms de société',
            self::PersonIdentity => 'Identité du particulier',
            self::Address => 'Adresses',
            self::Email => 'E-mails',
            self::Phone => 'Téléphones',
            self::Website => 'Sites internet',
        };
    }
}
