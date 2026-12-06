<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateCandidateComparisonState: string
{
    case Comparable = 'comparable';
    case NotComparableMerged = 'not_comparable_merged';
    case NotComparableArchived = 'not_comparable_archived';
    case Unavailable = 'unavailable';
}
