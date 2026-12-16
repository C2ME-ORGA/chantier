<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Services\DocumentVersionHistoryReader;
use App\Filament\Pages\DocumentsPage;
use App\Filament\Pages\ViewClientPage;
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
    $client->companyDetails()->create([
        'legal_name' => 'Bâtir Ouest Construction',
    ]);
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
        ->assertSee('Documents')
        ->assertSee('Référentiel documentaire')
        ->assertSee('Tous les statuts sont affichés par défaut')
        ->assertSee('Filtres')
        ->assertSee('Rechercher un document', false)
        ->assertCanSeeTableRecords([$document->id])
        ->assertTableColumnStateSet('versions_count', 2, $document->id)
        ->assertTableColumnFormattedStateSet('client_name', 'Bâtir Ouest Construction', $document->id)
        ->assertTableColumnFormattedStateSet('category_name', 'Contrat', $document->id)
        ->assertTableColumnFormattedStateSet('status', 'Actif', $document->id);

    expect($component->html())
        ->toContain('Contrat principal')
        ->toContain('contrat.pdf')
        ->toContain($client->reference)
        ->toContain(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->toContain(ViewClientPage::getUrl(['client' => $client->id]))
        ->not->toContain('Documents Page')
        ->not->toContain('Client #'.$client->id)
        ->not->toContain('application/pdf');
});

it('affiche le nom d’une catégorie désactivée et le fallback type sans catégorie', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $inactive = DocumentCategory::factory()->create([
        'code' => 'ancien_type',
        'name' => 'Ancien type',
        'is_active' => false,
    ]);
    $historical = DocumentsFilamentFixture::document($client, [
        'title' => 'Document historique',
        'category_id' => $inactive->id,
        'type' => $inactive->code,
    ]);
    $legacy = DocumentsFilamentFixture::document($client, [
        'title' => 'Document sans catégorie',
        'type' => 'legacy_type',
    ]);
    $legacy->forceFill(['category_id' => null])->save();

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->assertTableColumnFormattedStateSet('category_name', 'Ancien type', $historical->id)
        ->assertTableColumnFormattedStateSet('category_name', 'Legacy Type', $legacy->id);

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => $historical->id]))
        ->assertOk()
        ->assertSee('Ancien type');

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => $legacy->id]))
        ->assertOk()
        ->assertSee('Legacy Type');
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

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertSee('Document archivé')
        ->assertSee('Archivé');
});

it('affiche un état vide explicite sans document', function (): void {
    $director = DocumentsFilamentFixture::director();

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->assertSee('Aucun document')
        ->assertSee('Aucun document ne correspond à votre recherche ou à vos filtres.');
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

it('filtre la liste par catégorie et identifie les catégories désactivées', function (): void {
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
    $oldCategory = DocumentCategory::factory()->create([
        'code' => 'ancien_type',
        'name' => 'Ancien type',
        'is_active' => false,
    ]);
    $historical = DocumentsFilamentFixture::document($client, [
        'title' => 'Document historique',
        'category_id' => $oldCategory->id,
        'type' => $oldCategory->code,
    ]);

    $component = Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->filterTable('category_id', (string) $plan->category_id)
        ->assertSee('Catégorie: Plan')
        ->assertCanSeeTableRecords([$plan->id])
        ->assertCanNotSeeTableRecords([$contract->id, $historical->id]);

    $component
        ->resetTableFilters()
        ->filterTable('category_id', (string) $oldCategory->id)
        ->assertSee('Ancien type (désactivée)')
        ->assertCanSeeTableRecords([$historical->id])
        ->assertCanNotSeeTableRecords([$plan->id, $contract->id]);

    $component
        ->resetTableFilters()
        ->assertDontSee('Catégorie: Plan')
        ->assertCanSeeTableRecords([$plan->id, $contract->id, $historical->id]);
});

it('filtre la liste par identifiant client', function (): void {
    $director = DocumentsFilamentFixture::director();
    $clientA = Client::factory()->create();
    $clientA->companyDetails()->create(['legal_name' => 'Client Alpha']);
    $clientB = Client::factory()->create();
    $clientB->companyDetails()->create(['legal_name' => 'Client Beta']);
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
        ->assertSee('Client : '.$clientA->reference.' — Client Alpha')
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

it('ne charge les résumés clients qu une fois par page de liste', function (): void {
    $director = DocumentsFilamentFixture::director();
    $documentIds = [];

    foreach (range(1, 4) as $index) {
        $client = Client::factory()->create();
        $client->companyDetails()->create(['legal_name' => 'Client '.$index]);
        $documentIds[] = DocumentsFilamentFixture::document($client, [
            'title' => 'Document '.$index,
        ])->id;
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        Livewire::actingAs($director)
            ->test(DocumentsPage::class)
            ->assertCanSeeTableRecords($documentIds);
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $clientQueries = collect($queries)->filter(
        fn (array $query): bool => preg_match(
            '/from "(clients|client_company_details|client_individual_details)"/',
            (string) $query['query'],
        ) === 1,
    );

    expect($clientQueries->count())->toBeLessThanOrEqual(3);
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
    $director = User::factory()->create(['name' => 'Camille Durand']);
    $director->assignRole('DIR');
    $director->saveAppAuthenticationSecret('test-totp-secret');
    $uploader = User::factory()->create(['name' => 'Jean Martin']);

    $client = Client::factory()->create();
    $client->companyDetails()->create([
        'legal_name' => 'Bâtir Ouest Construction',
    ]);
    $document = DocumentsFilamentFixture::document($client, [
        'title' => 'Dossier principal',
        'description' => 'Description du dossier',
        'original_name' => 'dossier.pdf',
        'type' => 'contrat',
        'status' => 'active',
        'created_by_user_id' => $director->id,
    ]);
    DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'dossier-v1.pdf',
        'size_bytes' => 512,
    ]);
    $latest = DocumentsFilamentFixture::version($document, 2, [
        'original_name' => 'dossier-v2.pdf',
        'size_bytes' => 2048,
        'issued_at' => now(),
        'uploaded_by_user_id' => $uploader->id,
    ]);

    $latestUrl = route('filament.admin.documents.versions.download', [
        'document' => $document->id,
        'version' => $latest->id,
    ]);
    $clientUrl = ViewClientPage::getUrl(['client' => $client->id]);

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertDontSee('Document #'.$document->id)
        ->assertSee('Dossier principal')
        ->assertSee('Description du dossier')
        ->assertSee('Bâtir Ouest Construction')
        ->assertSee($client->reference)
        ->assertDontSee('Client #'.$client->id)
        ->assertSee('Contrat')
        ->assertSee('Actif')
        ->assertSeeInOrder([
            'Nom original',
            'dossier.pdf',
            'Nom du fichier de la dernière version',
            'dossier-v2.pdf',
        ])
        ->assertSee('PDF')
        ->assertDontSee('application/pdf')
        ->assertSee(Number::fileSize(2048, precision: 1, maxPrecision: 1))
        ->assertSee('Version courante')
        ->assertSee('Version 2')
        ->assertSee('Historique des versions')
        ->assertSee('Télécharger la dernière version')
        ->assertSee($latestUrl)
        ->assertSee('Retour à la liste')
        ->assertSee('Voir la fiche client')
        ->assertSee($clientUrl, false)
        ->assertSee('Entreprise')
        ->assertSeeInOrder([
            'Créateur',
            'Camille Durand',
            'Auteur de la dernière modification',
            'Non disponible',
            'Auteur du dernier dépôt',
            'Jean Martin',
        ])
        ->assertDontSee($latest->checksum_sha256)
        ->assertDontSee($latest->storage_path)
        ->assertDontSee($latest->storage_name)
        ->assertDontSee($latest->storage_operation_id)
        ->assertDontSee('Utilisateur #'.$director->id)
        ->assertDontSee('Utilisateur #'.$uploader->id);
});

it('affiche le dernier déposant sans confondre avec la dernière modification ni exposer l historique sans permission', function (): void {
    $viewer = DocumentsFilamentFixture::user('documents.documents.view');
    $creator = User::factory()->create(['name' => 'Camille Durand']);
    $previousDepositor = User::factory()->create(['name' => 'Ancien Déposant']);
    $lastDepositor = User::factory()->create(['name' => 'Jean Martin']);
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client, [
        'original_name' => 'contrat-initial.pdf',
        'created_by_user_id' => $creator->id,
    ]);
    DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'contrat-v1.pdf',
        'uploaded_by_user_id' => $previousDepositor->id,
    ]);
    DocumentsFilamentFixture::version($document, 2, [
        'original_name' => 'contrat-revise.pdf',
        'uploaded_by_user_id' => $lastDepositor->id,
    ]);

    $this->actingAs($viewer)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertSeeInOrder([
            'Nom original',
            'contrat-initial.pdf',
            'Nom du fichier de la dernière version',
            'contrat-revise.pdf',
        ])
        ->assertSeeInOrder([
            'Créateur',
            'Camille Durand',
            'Auteur de la dernière modification',
            'Non disponible',
            'Auteur du dernier dépôt',
            'Jean Martin',
        ])
        ->assertDontSee('Historique des versions')
        ->assertDontSee('Ancien Déposant');
});

it('gère l absence d auteur du dernier dépôt sans créer de doublon de nom de fichier', function (): void {
    $viewer = DocumentsFilamentFixture::user('documents.documents.view');
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client, [
        'original_name' => 'plan.pdf',
    ]);
    DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'plan.pdf',
        'uploaded_by_user_id' => null,
    ]);

    $this->actingAs($viewer)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertSee('Nom original')
        ->assertDontSee('Nom du fichier de la dernière version')
        ->assertSeeInOrder([
            'Auteur de la dernière modification',
            'Non disponible',
            'Auteur du dernier dépôt',
            'Non renseigné',
        ]);
});

it('affiche un état sans version pour un document sans version', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertSee('Aucune version disponible')
        ->assertSee('Aucune version')
        ->assertSee('Ce document ne possède aucune version enregistrée.')
        ->assertSee('Historique des versions')
        ->assertSeeInOrder(['Auteur de la dernière modification', 'Non disponible', 'Auteur du dernier dépôt', 'Non renseigné'])
        ->assertDontSee('Télécharger la dernière version');
});

it('retourne 404 pour un document inexistant', function (): void {
    $director = DocumentsFilamentFixture::director();

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => 999999]))
        ->assertNotFound();
});

it('affiche l historique des versions dans l ordre décroissant avec auteurs et version courante', function (): void {
    $director = User::factory()->create(['name' => 'Camille Durand']);
    $director->assignRole('DIR');
    $director->saveAppAuthenticationSecret('test-totp-secret');

    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $first = DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'version-1.pdf',
        'uploaded_by_user_id' => null,
    ]);
    $second = DocumentsFilamentFixture::version($document, 2, [
        'original_name' => 'version-2.pdf',
        'uploaded_by_user_id' => null,
    ]);
    $third = DocumentsFilamentFixture::version($document, 3, [
        'original_name' => 'version-3.pdf',
        'uploaded_by_user_id' => $director->id,
    ]);

    $component = Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertSee('Historique des versions')
        ->assertCanSeeTableRecords([$third->id, $second->id, $first->id], inOrder: true)
        ->assertTableColumnStateSet('version_number', 3, $third->id)
        ->assertTableColumnFormattedStateSet('version_number', 'v3', $third->id)
        ->assertTableColumnFormattedStateSet('is_current', 'Version courante', $third->id)
        ->assertTableColumnFormattedStateSet('is_current', 'Historique', $first->id)
        ->assertTableColumnStateSet('uploaded_by_name', 'Camille Durand', $third->id)
        ->assertTableColumnStateSet('uploaded_by_name', 'Non renseigné', $first->id);

    expect($component->html())
        ->not->toContain($third->checksum_sha256)
        ->not->toContain($third->storage_path)
        ->not->toContain($third->storage_name)
        ->not->toContain($third->storage_operation_id)
        ->not->toContain('application/pdf')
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

it('ne divulgue pas le client sans permission de consultation client', function (): void {
    $user = DocumentsFilamentFixture::user('documents.documents.view');
    $client = Client::factory()->create();
    $client->companyDetails()->create([
        'legal_name' => 'Client Confidentiel',
    ]);
    $document = DocumentsFilamentFixture::document($client);

    Livewire::actingAs($user)
        ->test(DocumentsPage::class)
        ->assertCanSeeTableRecords([$document->id])
        ->assertSee('Non consultable')
        ->assertDontSee('Client Confidentiel')
        ->assertDontSee($client->reference)
        ->assertDontSee('Client #'.$client->id);

    $this->actingAs($user)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertSee('Non consultable avec vos permissions')
        ->assertSee('Les informations du client associé ne sont pas consultables avec vos permissions actuelles.')
        ->assertDontSee('Client Confidentiel')
        ->assertDontSee($client->reference)
        ->assertDontSee('Client #'.$client->id)
        ->assertDontSee('Voir la fiche client');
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
