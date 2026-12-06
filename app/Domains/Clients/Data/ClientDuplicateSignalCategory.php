<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateSignalCategory: string
{
    case LegalIdentifier = 'legal_identifier';
    case CompanyName = 'company_name';
    case TradeName = 'trade_name';
    case PersonIdentity = 'person_identity';
    case Establishment = 'establishment';
    case Address = 'address';
    case Email = 'email';
    case Phone = 'phone';
    case Website = 'website';
}
