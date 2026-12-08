<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateCandidateReasonsState: string
{
    case Available = 'available';
    case Unavailable = 'unavailable';
    case UnsupportedVersion = 'unsupported_version';
    case Invalid = 'invalid';
}
