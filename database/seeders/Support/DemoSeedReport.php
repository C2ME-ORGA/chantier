<?php

namespace Database\Seeders\Support;

/**
 * Aggregated report for one demonstration seeding run.
 */
final class DemoSeedReport
{
    /**
     * Ordered domain labels used by the console report.
     *
     * @var array<string, string>
     */
    public const DOMAINS = [
        'address_types' => 'Types d’adresse',
        'contact_functions' => 'Fonctions contact',
        'clients' => 'Clients',
        'establishments' => 'Établissements',
        'contacts' => 'Contacts',
        'addresses' => 'Adresses',
        'notes' => 'Notes',
        'commercial_conditions' => 'Conditions commerciales',
        'documents' => 'Documents',
        'document_versions' => 'Versions documentaires',
    ];

    /** @var array<string, array{created: int, skipped: int}> */
    private array $counts = [];

    /** @var array<string, array{id: int, reference: string, label: string}> */
    private array $clients = [];

    public function __construct()
    {
        foreach (array_keys(self::DOMAINS) as $domain) {
            $this->counts[$domain] = ['created' => 0, 'skipped' => 0];
        }
    }

    public function created(string $domain, int $count = 1): void
    {
        $this->counts[$domain] ??= ['created' => 0, 'skipped' => 0];
        $this->counts[$domain]['created'] += $count;
    }

    public function skipped(string $domain, int $count = 1): void
    {
        $this->counts[$domain] ??= ['created' => 0, 'skipped' => 0];
        $this->counts[$domain]['skipped'] += $count;
    }

    public function addClient(string $key, int $id, string $reference, string $label): void
    {
        $this->clients[$key] = [
            'id' => $id,
            'reference' => $reference,
            'label' => $label,
        ];
    }

    public function merge(self $other): void
    {
        foreach ($other->counts as $domain => $count) {
            $this->counts[$domain] ??= ['created' => 0, 'skipped' => 0];
            $this->counts[$domain]['created'] += $count['created'];
            $this->counts[$domain]['skipped'] += $count['skipped'];
        }

        foreach ($other->clients as $key => $client) {
            $this->clients[$key] = $client;
        }
    }

    /**
     * @return array<string, array{created: int, skipped: int}>
     */
    public function counts(): array
    {
        $ordered = [];

        foreach (array_keys(self::DOMAINS) as $domain) {
            $ordered[$domain] = $this->counts[$domain] ?? ['created' => 0, 'skipped' => 0];
        }

        foreach ($this->counts as $domain => $count) {
            $ordered[$domain] ??= $count;
        }

        return $ordered;
    }

    /**
     * @return array<string, string>
     */
    public function domains(): array
    {
        return self::DOMAINS;
    }

    /**
     * @return array<string, array{id: int, reference: string, label: string}>
     */
    public function clients(): array
    {
        return $this->clients;
    }

    public function totalCreated(): int
    {
        return array_sum(array_column($this->counts, 'created'));
    }

    public function totalSkipped(): int
    {
        return array_sum(array_column($this->counts, 'skipped'));
    }
}
