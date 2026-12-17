<?php

namespace App\Domains\Clients\Data;

/**
 * Business outcome of an INSEE company search.
 */
enum InseeCompanyLookupStatus: string
{
    case Found = 'found';
    case NotFound = 'not_found';
    case Invalid = 'invalid';
    case Unavailable = 'unavailable';
}
