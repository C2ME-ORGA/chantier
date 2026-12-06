<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateCandidateStatus: string
{
    case Open = 'open';
    case Dismissed = 'dismissed';
}
