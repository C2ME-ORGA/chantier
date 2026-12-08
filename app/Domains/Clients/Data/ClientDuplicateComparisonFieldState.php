<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateComparisonFieldState: string
{
    case Same = 'same';
    case Different = 'different';
    case MissingLeft = 'missing_left';
    case MissingRight = 'missing_right';
    case BothMissing = 'both_missing';
}
