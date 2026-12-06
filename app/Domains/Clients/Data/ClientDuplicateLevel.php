<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateLevel: string
{
    case Certain = 'certain';
    case Probable = 'probable';
    case Possible = 'possible';
    case Weak = 'weak';

    public function label(): string
    {
        return match ($this) {
            self::Certain => 'Certain',
            self::Probable => 'Probable',
            self::Possible => 'Possible',
            self::Weak => 'Faible',
        };
    }
}
