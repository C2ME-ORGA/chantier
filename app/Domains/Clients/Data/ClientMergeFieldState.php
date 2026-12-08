<?php

namespace App\Domains\Clients\Data;

/**
 * Comparison state of one arbitrable client field.
 */
enum ClientMergeFieldState: string
{
    case BothMissing = 'both_missing';
    case TargetOnly = 'target_only';
    case SourceOnly = 'source_only';
    case Identical = 'identical';
    case Different = 'different';
}
