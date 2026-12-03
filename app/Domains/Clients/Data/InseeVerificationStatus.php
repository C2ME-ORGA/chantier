<?php

namespace App\Domains\Clients\Data;

enum InseeVerificationStatus: string
{
    case VERIFIED = 'verified';
    case NOT_FOUND = 'not_found';
    case UNAVAILABLE = 'unavailable';
}
