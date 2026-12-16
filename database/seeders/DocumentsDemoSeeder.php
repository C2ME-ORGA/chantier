<?php

namespace Database\Seeders;

use App\Domains\Documents\Actions\StoreDocument;
use App\Domains\Documents\Actions\StoreDocumentVersion;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Database\Seeders\Support\DemoSeedClock;
use Database\Seeders\Support\DemoSeedRegistry;
use Database\Seeders\Support\DemoSeedReport;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

class DocumentsDemoSeeder extends Seeder
{
    /**
     * @param  array<string, array{id: int, reference: string, label: string}>  $clients
     */
    public function runFor(User $actor, array $clients): DemoSeedReport
    {
        if (app()->isProduction()) {
            throw new LogicException('DocumentsDemoSeeder is disabled in production.');
        }

        $registry = app(DemoSeedRegistry::class);
        $report = new DemoSeedReport;
        $categories = $this->ensureCategories();

        foreach ($this->documentDefinitions() as $definition) {
            try {
                $this->seedDocument($actor, $definition, $clients, $categories, $registry, $report);
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    sprintf('Échec du document de démonstration « %s » : %s', $definition['key'], $exception->getMessage()),
                    0,
                    $exception,
                );
            }
        }

        return $report;
    }

    /**
     * @param  array{key: string, client_key: string, title: string, type: string, description: string, file_name: string, created_at: string, issued_at: string, expires_at: string|null, versions: list<array{key: string, file_name: string, created_at: string, issued_at: string, expires_at: string|null}>}  $definition
     * @param  array<string, array{id: int, reference: string, label: string}>  $clients
     * @param  array<string, int>  $categories
     */
    private function seedDocument(
        User $actor,
        array $definition,
        array $clients,
        array $categories,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
    ): void {
        $client = $clients[$definition['client_key']] ?? null;

        if (! is_array($client)) {
            throw new LogicException(sprintf('Le client de démonstration [%s] est introuvable pour le document [%s].', $definition['client_key'], $definition['key']));
        }

        $registryKey = 'document.'.$definition['key'];
        $id = $registry->subjectId($registryKey);
        $document = $id === null ? null : Document::query()->find($id);

        if ($id !== null && ! $document instanceof Document) {
            throw new RuntimeException(sprintf('Le document de démonstration [%s] est introuvable.', $registryKey));
        }

        if (! $document instanceof Document) {
            $file = UploadedFile::fake()->createWithContent($definition['file_name'], $this->pdfBytes($definition['title']));

            $document = DemoSeedClock::at(
                $definition['created_at'],
                fn (): Document => app(StoreDocument::class)->handle($actor, (int) $client['id'], $file, [
                    'title' => $definition['title'],
                    'category_id' => $categories[$definition['type']],
                    'description' => $definition['description'],
                    'issued_at' => $definition['issued_at'],
                    'expires_at' => $definition['expires_at'],
                ]),
            );

            $registry->register($registryKey, 'document', (int) $document->getKey(), Document::class, [
                'key' => $definition['key'],
                'client_key' => $definition['client_key'],
            ]);
            $report->created('documents');

            $initialVersion = $document->versions()->where('version_number', 1)->first();

            if (! $initialVersion instanceof DocumentVersion) {
                throw new RuntimeException(sprintf('La version initiale du document [%s] est introuvable.', $definition['key']));
            }

            $registry->register($this->initialVersionKey($definition['key']), 'document_version', (int) $initialVersion->getKey(), DocumentVersion::class, [
                'document_key' => $definition['key'],
                'key' => 'v1',
            ]);
            $report->created('document_versions');
        } else {
            if (! $document->versions()->exists()) {
                throw new RuntimeException(sprintf('Le document de démonstration [%s] ne possède aucune version.', $definition['key']));
            }

            $this->ensureInitialVersionRegistered($document, $definition['key'], $registry, $report);
            $report->skipped('documents');
        }

        foreach ($definition['versions'] as $version) {
            $versionRegistryKey = 'document-version.'.$definition['key'].'.'.$version['key'];
            $versionId = $registry->subjectId($versionRegistryKey);

            if ($versionId !== null) {
                if (! DocumentVersion::query()->whereKey($versionId)->exists()) {
                    throw new RuntimeException(sprintf('La version documentaire de démonstration [%s] est introuvable.', $versionRegistryKey));
                }

                $report->skipped('document_versions');

                continue;
            }

            if ($document->status === 'archived') {
                throw new RuntimeException(sprintf('Le document [%s] est archivé : aucune version supplémentaire ne peut être créée.', $definition['key']));
            }

            $file = UploadedFile::fake()->createWithContent($version['file_name'], $this->pdfBytes($definition['title'].' — révision'));

            $storedVersion = DemoSeedClock::at(
                $version['created_at'],
                fn (): DocumentVersion => app(StoreDocumentVersion::class)->handle(
                    $actor,
                    $document,
                    $file,
                    DemoSeedClock::date($version['issued_at']),
                    $version['expires_at'],
                ),
            );

            $registry->register($versionRegistryKey, 'document_version', (int) $storedVersion->getKey(), DocumentVersion::class, [
                'document_key' => $definition['key'],
                'key' => $version['key'],
            ]);
            $report->created('document_versions');
        }
    }

    /**
     * @return array<string, int>
     */
    private function ensureCategories(): array
    {
        $categories = [];

        foreach ($this->documentDefinitions() as $definition) {
            $code = $definition['type'];

            if (isset($categories[$code])) {
                continue;
            }

            $category = DocumentCategory::query()->firstOrCreate(
                ['code' => $code],
                [
                    'name' => Str::headline($code),
                    'description' => null,
                    'is_active' => true,
                    'sort_order' => 0,
                ],
            );

            $categories[$code] = (int) $category->getKey();
        }

        return $categories;
    }

    private function ensureInitialVersionRegistered(
        Document $document,
        string $documentKey,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
    ): void {
        $registryKey = $this->initialVersionKey($documentKey);
        $versionId = $registry->subjectId($registryKey);

        if ($versionId !== null) {
            if (! DocumentVersion::query()->whereKey($versionId)->exists()) {
                throw new RuntimeException(sprintf('La version documentaire de démonstration [%s] est introuvable.', $registryKey));
            }

            $report->skipped('document_versions');

            return;
        }

        $initialVersion = $document->versions()->where('version_number', 1)->first();

        if (! $initialVersion instanceof DocumentVersion) {
            throw new RuntimeException(sprintf('La version initiale du document [%s] est introuvable.', $documentKey));
        }

        $registry->register($registryKey, 'document_version', (int) $initialVersion->getKey(), DocumentVersion::class, [
            'document_key' => $documentKey,
            'key' => 'v1',
        ]);
        $report->skipped('document_versions');
    }

    private function initialVersionKey(string $documentKey): string
    {
        return 'document-version.'.$documentKey.'.v1';
    }

    /**
     * @return list<array{key: string, client_key: string, title: string, type: string, description: string, file_name: string, created_at: string, issued_at: string, expires_at: string|null, versions: list<array{key: string, file_name: string, created_at: string, issued_at: string, expires_at: string|null}>}>
     */
    private function documentDefinitions(): array
    {
        return [
            [
                'key' => 'batir-ouest-plan',
                'client_key' => 'batir-ouest',
                'title' => '[DÉMO] Plan de coffrage — Bâtir Ouest',
                'type' => 'plan',
                'description' => 'Plan fictif de démonstration pour le chantier nantais.',
                'file_name' => 'DEMO-Plan-coffrage-Batir-Ouest.pdf',
                'created_at' => '2026-02-10 09:00:00',
                'issued_at' => '2026-02-10',
                'expires_at' => '2027-02-10',
                'versions' => [],
            ],
            [
                'key' => 'batir-ouest-contrat',
                'client_key' => 'batir-ouest',
                'title' => '[DÉMO] Contrat de travaux — Bâtir Ouest',
                'type' => 'contrat',
                'description' => 'Contrat fictif de démonstration, révisé une fois.',
                'file_name' => 'DEMO-Contrat-Batir-Ouest.pdf',
                'created_at' => '2026-03-05 10:00:00',
                'issued_at' => '2026-03-05',
                'expires_at' => '2027-03-05',
                'versions' => [
                    [
                        'key' => 'v2',
                        'file_name' => 'DEMO-Contrat-Batir-Ouest-revise.pdf',
                        'created_at' => '2026-04-12 11:00:00',
                        'issued_at' => '2026-04-12',
                        'expires_at' => '2027-04-12',
                    ],
                ],
            ],
            [
                'key' => 'atlantique-metallerie-plan',
                'client_key' => 'atlantique-metallerie',
                'title' => '[DÉMO] Plan d’atelier — Atlantique Métallerie',
                'type' => 'plan',
                'description' => 'Plan fictif d’implantation de l’atelier de préfabrication.',
                'file_name' => 'DEMO-Plan-atelier-Atlantique.pdf',
                'created_at' => '2026-03-20 09:00:00',
                'issued_at' => '2026-03-20',
                'expires_at' => null,
                'versions' => [],
            ],
            [
                'key' => 'ville-montaigu-commande',
                'client_key' => 'ville-montaigu',
                'title' => '[DÉMO] Bon de commande — Ville de Montaigu',
                'type' => 'commande',
                'description' => 'Bon de commande fictif pour la passerelle piétonne.',
                'file_name' => 'DEMO-Commande-Montaigu.pdf',
                'created_at' => '2026-04-02 09:00:00',
                'issued_at' => '2026-04-02',
                'expires_at' => '2026-12-31',
                'versions' => [],
            ],
            [
                'key' => 'entreprise-generale-loire-certificat',
                'client_key' => 'entreprise-generale-loire',
                'title' => '[DÉMO] Certificat de conformité — EGL',
                'type' => 'certificat',
                'description' => 'Certificat fictif de conformité du lot métallerie.',
                'file_name' => 'DEMO-Certificat-EGL.pdf',
                'created_at' => '2026-06-15 09:00:00',
                'issued_at' => '2026-06-15',
                'expires_at' => '2026-12-10',
                'versions' => [],
            ],
        ];
    }

    /**
     * Build a small but structurally valid PDF with fictitious content.
     */
    private function pdfBytes(string $title): string
    {
        $safeTitle = Str::ascii($title);
        $safeTitle = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $safeTitle);
        $content = "BT\n/F1 14 Tf\n50 780 Td\n(DEMO - Document fictif C2ME) Tj\n0 -24 Td\n(".$safeTitle.") Tj\nET\n";

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            4 => '<< /Length '.strlen($content).">>\nstream\n".$content.'endstream',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$body."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxObject = max(array_keys($objects));
        $pdf .= "xref\n0 ".($maxObject + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($number = 1; $number <= $maxObject; $number++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$number]);
        }

        $pdf .= "trailer\n<< /Size ".($maxObject + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n".$xrefOffset."\n%%EOF\n";

        return $pdf;
    }
}
