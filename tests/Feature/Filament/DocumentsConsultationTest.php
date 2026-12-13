<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Services\DocumentVersionHistoryReader;
use App\Filament\Pages\DocumentsPage;
use App\Filament\Pages\ViewDocumentPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Livewire\Livewire;
use Tests\Feature\Filament\Support\DocumentsFilamentFixture;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

it('affiche la liste des documents avec les informations attendues', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client, [
        'title' => 'Contrat principal',
        'original_name' => 'contrat.pdf',
        'type' => 'contrat',
        'status' => 'active',
    ]);
    DocumentsFilamentFixture::version($document, 1);
    DocumentsFilamentFixture::version($document, 2);

    $component = Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->assertCanSeeTableRecords([$document->id])
        ->assertTableColumnStateSet('versions_count', 2, $document->id)
        ->assertTableColumnStateSet('latest_version_number', 2, $document->id)
        ->assertTableColumnFormattedStateSet('client_id', 'Client #'.$client->id, $document->id)
        ->assertTableColumnFormattedStateSet('status', 'Actif', $document->id);

    expect($component->html())
        ->toContain('Contrat principal')
        ->toContain('contrat.pdf')
        ->toContain('application/pdf')
        ->toContain(ViewDocumentPage::getUrl(['document' => $document->id]));
});

it('affiche les documents archivés par défaut', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client, [
        'title' => 'Document archivé',
        'status' => 'archived',
    ]);

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->assertCanSeeTableRecords([$document->id])
        ->assertTableColumnFormattedStateSet('status', 'Archivé', $document->id);
});

it('recherche dans les champs pris en charge par le lecteur', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $byDescription = DocumentsFilamentFixture::document($client, [
        'title' => 'Rapport Gamma',
        'description' => 'Contenu confidentiel Delta',
    ]);
    $other = DocumentsFilamentFixture::document($client, [
        'title' => 'Rapport Beta',
    ]);

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->searchTable('Delta')
        ->assertCanSeeTableRecords([$byDescription->id])
        ->assertCanNotSeeTableRecords([$other->id]);
});

it('filtre la liste par statut', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $active = DocumentsFilamentFixture::document($client, [
        'title' => 'Document actif',
        'status' => 'active',
    ]);
    $archived = DocumentsFilamentFixture::document($client, [
        'title' => 'Document archivé',
        'status' => 'archived',
    ]);

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->filterTable('status', 'archived')
        ->assertCanSeeTableRecords([$archived->id])
        ->assertCanNotSeeTableRecords([$active->id]);
});

it('filtre la liste par type exact', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $plan = DocumentsFilamentFixture::document($client, [
        'title' => 'Plan de coffrage',
        'type' => 'plan',
    ]);
    $contract = DocumentsFilamentFixture::document($client, [
        'title' => 'Contrat fournisseur',
        'type' => 'contrat',
    ]);

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->filterTable('type', ['type' => 'plan'])
        ->assertCanSeeTableRecords([$plan->id])
        ->assertCanNotSeeTableRecords([$contract->id]);
});

it('filtre la liste par identifiant client', function (): void {
    $director = DocumentsFilamentFixture::director();
    $clientA = Client::factory()->create();
    $clientB = Client::factory()->create();
    $documentA = DocumentsFilamentFixture::document($clientA, [
        'title' => 'Document client A',
    ]);
    $documentB = DocumentsFilamentFixture::document($clientB, [
        'title' => 'Document client B',
    ]);

    $component = Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->assertCanSeeTableRecords([$documentA->id, $documentB->id]);

    $component
        ->filterTable('client_id', ['client_id' => (string) $clientA->id])
        ->assertCanSeeTableRecords([$documentA->id])
        ->assertCanNotSeeTableRecords([$documentB->id]);
});

it('trie la liste selon les colonnes prises en charge par le lecteur', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $beta = DocumentsFilamentFixture::document($client, [
        'title' => 'Beta',
    ]);
    $alpha = DocumentsFilamentFixture::document($client, [
        'title' => 'Alpha',
    ]);

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->sortTable('title', 'asc')
        ->assertCanSeeTableRecords([$alpha->id, $beta->id], inOrder: true);
});

it('pagine la liste avec la page courante de la table Filament', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $alpha = DocumentsFilamentFixture::document($client, [
        'title' => 'Alpha',
    ]);
    $beta = DocumentsFilamentFixture::document($client, [
        'title' => 'Beta',
    ]);

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->set('tableRecordsPerPage', '1')
        ->sortTable('title', 'asc')
        ->assertCanSeeTableRecords([$alpha->id])
        ->assertCanNotSeeTableRecords([$beta->id])
        ->set('paginators.page', 2)
        ->assertCanSeeTableRecords([$beta->id])
        ->assertCanNotSeeTableRecords([$alpha->id]);
});

it('n expose pas les données de stockage dans la liste', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $version = DocumentsFilamentFixture::version($document, 1);

    $component = Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->assertCanSeeTableRecords([$document->id]);

    expect($component->html())
        ->not->toContain($version->storage_path)
        ->not->toContain($version->storage_name)
        ->not->toContain($version->storage_operation_id);
});

it('affiche le détail du document et sa dernière version', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $user = DocumentsFilamentFixture::director();
    $document = DocumentsFilamentFixture::document($client, [
        'title' => 'Dossier principal',
        'description' => 'Description du dossier',
        'original_name' => 'dossier.pdf',
        'type' => 'contrat',
        'status' => 'active',
        'created_by_user_id' => $user->id,
    ]);
    DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'dossier-v1.pdf',
        'size_bytes' => 512,
    ]);
    $latest = DocumentsFilamentFixture::version($document, 2, [
        'original_name' => 'dossier-v2.pdf',
        'size_bytes' => 2048,
        'issued_at' => now(),
        'uploaded_by_user_id' => $user->id,
    ]);

    $latestUrl = route('filament.admin.documents.versions.download', [
        'document' => $document->id,
        'version' => $latest->id,
    ]);

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertSee('Document #'.$document->id)
        ->assertSee('Dossier principal')
        ->assertSee('Description du dossier')
        ->assertSee('Client #'.$client->id)
        ->assertSee('Actif')
        ->assertSee('dossier.pdf')
        ->assertSee('application/pdf')
        ->assertSee('Dernière version')
        ->assertSee('dossier-v2.pdf')
        ->assertSee(Number::fileSize(2048, precision: 1, maxPrecision: 1))
        ->assertSee('Télécharger la dernière version')
        ->assertSee($latestUrl)
        ->assertDontSee($latest->checksum_sha256)
        ->assertDontSee($latest->storage_path)
        ->assertDontSee($latest->storage_name)
        ->assertDontSee($latest->storage_operation_id)
        ->assertDontSee('Utilisateur #'.$user->id);
});

it('affiche un état sans version pour un document sans version', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertSee('Aucune version disponible.')
        ->assertSee('Historique des versions')
        ->assertDontSee('Télécharger la dernière version');
});

it('retourne 404 pour un document inexistant', function (): void {
    $director = DocumentsFilamentFixture::director();

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => 999999]))
        ->assertNotFound();
});

it('affiche l historique des versions dans l ordre décroissant', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $first = DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'version-1.pdf',
    ]);
    $second = DocumentsFilamentFixture::version($document, 2, [
        'original_name' => 'version-2.pdf',
    ]);
    $third = DocumentsFilamentFixture::version($document, 3, [
        'original_name' => 'version-3.pdf',
        'uploaded_by_user_id' => $director->id,
    ]);

    $component = Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertSee('Historique des versions')
        ->assertCanSeeTableRecords([$third->id, $second->id, $first->id], inOrder: true)
        ->assertTableColumnStateSet('version_number', 3, $third->id);

    expect($component->html())
        ->not->toContain($third->checksum_sha256)
        ->not->toContain($third->storage_path)
        ->not->toContain($third->storage_name)
        ->not->toContain($third->storage_operation_id)
        ->not->toContain('Utilisateur #'.$director->id);
});

it('pagine l historique avec la page courante de la table Filament', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $first = DocumentsFilamentFixture::version($document, 1);
    $second = DocumentsFilamentFixture::version($document, 2);

    Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->set('tableRecordsPerPage', '1')
        ->assertCanSeeTableRecords([$second->id])
        ->assertCanNotSeeTableRecords([$first->id])
        ->set('paginators.page', 2)
        ->assertCanSeeTableRecords([$first->id])
        ->assertCanNotSeeTableRecords([$second->id]);
});

it('affiche l action de téléchargement d une version avec l URL attendue', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $version = DocumentsFilamentFixture::version($document, 1);
    $url = route('filament.admin.documents.versions.download', [
        'document' => $document->id,
        'version' => $version->id,
    ]);

    Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertActionVisible(TestAction::make('download')->table($version->id))
        ->assertActionHasUrl(TestAction::make('download')->table($version->id), $url);
});

it('ne sollicite pas le lecteur d historique sans permission de versions', function (): void {
    $user = DocumentsFilamentFixture::user('documents.documents.view');
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $oldVersion = DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'version-ancienne.pdf',
    ]);
    $latest = DocumentsFilamentFixture::version($document, 2, [
        'original_name' => 'version-recente.pdf',
    ]);

    $reader = new class
    {
        public bool $called = false;

        public function read(User $actor, int $documentId, int $perPage = 25): ?LengthAwarePaginator
        {
            $this->called = true;

            throw new RuntimeException('Le Reader d’historique ne doit pas être appelé sans permission.');
        }
    };

    app()->instance(DocumentVersionHistoryReader::class, $reader);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        Livewire::actingAs($user)
            ->test(ViewDocumentPage::class, ['document' => $document->id])
            ->assertSee($latest->original_name)
            ->assertDontSee('Historique des versions')
            ->assertDontSee($oldVersion->original_name);
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $historyQueries = collect($queries)->filter(function (array $query): bool {
        $sql = (string) $query['query'];

        return str_starts_with($sql, 'select count(*) as aggregate from "document_versions"')
            || (str_starts_with($sql, 'select * from "document_versions"') && ! str_contains($sql, 'limit 1'));
    });

    expect($reader->called)->toBeFalse()
        ->and($historyQueries)->toBeEmpty();
});

it('ne charge pas l historique lors d une mise a jour Livewire sans permission de versions', function (): void {
    $user = DocumentsFilamentFixture::user('documents.documents.view');
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $oldVersion = DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'version-ancienne.pdf',
    ]);
    $latest = DocumentsFilamentFixture::version($document, 2, [
        'original_name' => 'version-recente.pdf',
    ]);

    $reader = new class
    {
        public bool $called = false;

        public function read(User $actor, int $documentId, int $perPage = 25): ?LengthAwarePaginator
        {
            $this->called = true;

            throw new RuntimeException('Le Reader d’historique ne doit pas être appelé sans permission.');
        }
    };

    app()->instance(DocumentVersionHistoryReader::class, $reader);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        Livewire::actingAs($user)
            ->test(ViewDocumentPage::class, ['document' => $document->id])
            ->set('tableRecordsPerPage', '10')
            ->call('setPage', 2)
            ->call('sortTable', 'version_number')
            ->assertSet('tableRecordsPerPage', '10')
            ->assertSet('tableSort', 'version_number:asc')
            ->assertSee($latest->original_name)
            ->assertDontSee('Historique des versions')
            ->assertDontSee($oldVersion->original_name);
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $historyQueries = collect($queries)->filter(function (array $query): bool {
        $sql = (string) $query['query'];

        return str_starts_with($sql, 'select count(*) as aggregate from "document_versions"')
            || (str_starts_with($sql, 'select * from "document_versions"') && ! str_contains($sql, 'limit 1'));
    });

    expect($reader->called)->toBeFalse()
        ->and($historyQueries)->toBeEmpty();
});
