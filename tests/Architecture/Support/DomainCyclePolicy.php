<?php

namespace Tests\Architecture\Support;

/**
 * Classifies dependency cycles by application domain without hiding graph edges.
 *
 * Cycles that span several domains, or that involve Core, are always forbidden.
 * A cycle entirely contained in one domain is accepted only when that domain is
 * explicitly documented below.
 */
final class DomainCyclePolicy
{
    /**
     * Documented intra-domain cycles, keyed by domain with their justification.
     *
     * @var array<string, string>
     */
    public const DOCUMENTED_INTRA_DOMAIN_CYCLES = [
        'Documents' => 'Relations Eloquent bidirectionnelles Document <-> DocumentVersion au sein du même agrégat documentaire.',
    ];

    /**
     * @var array<string, string>
     */
    private array $documentedIntraDomainCycles;

    private string $domainPrefix;

    /**
     * @param  array<string, string>|null  $documentedIntraDomainCycles
     */
    public function __construct(
        string $domainsNamespace = 'App\\Domains',
        ?array $documentedIntraDomainCycles = null,
    ) {
        $this->domainPrefix = rtrim($domainsNamespace, '\\').'\\';
        $this->documentedIntraDomainCycles = $documentedIntraDomainCycles ?? self::DOCUMENTED_INTRA_DOMAIN_CYCLES;
    }

    /**
     * Returns the cycles that violate the architecture boundary.
     *
     * @param  list<string>  $cycles
     * @return list<string>
     */
    public function violations(array $cycles): array
    {
        return array_values(array_filter(
            $cycles,
            fn (string $cycle): bool => ! $this->isDocumentedIntraDomainCycle($cycle),
        ));
    }

    private function isDocumentedIntraDomainCycle(string $cycle): bool
    {
        $domain = $this->singleDomainOf($cycle);

        return $domain !== null && array_key_exists($domain, $this->documentedIntraDomainCycles);
    }

    /**
     * Returns the domain when every class in the cycle belongs to the same one.
     */
    private function singleDomainOf(string $cycle): ?string
    {
        $domains = [];

        foreach (explode(' -> ', $cycle) as $class) {
            if (! str_starts_with($class, $this->domainPrefix)) {
                return null;
            }

            $relative = substr($class, strlen($this->domainPrefix));
            $segments = explode('\\', $relative, 2);

            if ($segments[0] === '') {
                return null;
            }

            $domains[$segments[0]] = true;
        }

        if (count($domains) !== 1) {
            return null;
        }

        return (string) array_key_first($domains);
    }
}
