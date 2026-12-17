<?php

namespace App\Domains\Clients\Data;

/**
 * Explicit decision for one field when applying an INSEE suggestion.
 */
enum InseeFieldDecision: string
{
    case Keep = 'keep';
    case CompleteIfEmpty = 'complete_if_empty';
    case Replace = 'replace';
}
