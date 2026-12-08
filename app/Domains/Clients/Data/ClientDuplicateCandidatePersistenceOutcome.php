<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateCandidatePersistenceOutcome: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Unchanged = 'unchanged';
    case Failed = 'failed';
}
