<?php

namespace App\Domains\Clients\Data;

enum ClientDuplicateFusionability: string
{
    case EligibleForReview = 'eligible_for_review';
    case Blocked = 'blocked';
    case NotEvaluated = 'not_evaluated';
}
