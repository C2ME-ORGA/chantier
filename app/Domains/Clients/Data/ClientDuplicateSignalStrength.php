<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateSignalStrength: string
{
    case Strong = 'strong';
    case Moderate = 'moderate';
    case Weak = 'weak';
}
