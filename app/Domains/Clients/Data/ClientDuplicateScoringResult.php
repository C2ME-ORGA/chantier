<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateScoringResult
{
    /**
     * @param  list<ClientDuplicateScoreContribution>  $contributions
     * @param  list<ClientDuplicateSignal>  $retainedSignals
     * @param  list<ClientDuplicateSignal>  $ignoredSignals
     * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
     * @param  list<string>  $blockingReasons
     * @param  list<string>  $explanations
     */
    public function __construct(
        public int $firstClientId,
        public int $secondClientId,
        public int $score,
        public ClientDuplicateLevel $level,
        public array $contributions,
        public array $retainedSignals,
        public array $ignoredSignals,
        public array $incompatibilities,
        public ClientDuplicateFusionability $fusionability,
        public array $blockingReasons,
        public array $explanations,
    ) {}
}
