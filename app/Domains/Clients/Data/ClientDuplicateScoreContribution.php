<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateScoreContribution
{
    /**
     * @param  list<string>  $includedSignalCodes
     * @param  list<string>  $ignoredSignalCodes
     */
    public function __construct(
        public ClientDuplicateScoreFamily $family,
        public int $rawScore,
        public int $score,
        public int $cap,
        public array $includedSignalCodes,
        public array $ignoredSignalCodes,
        public string $explanation,
    ) {}
}
