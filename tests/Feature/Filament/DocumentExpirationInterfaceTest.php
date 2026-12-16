<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Filament\Pages\DocumentsPage;
use App\Filament\Pages\ViewDocumentPage;
use Carbon\Carbon;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Domains\Documents\Support\RootTransactionDatabaseManager;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;
use Tests\Feature\Filament\Support\DocumentsFilamentFixture;

beforeEach(function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
    Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function chan102ExpirationInterfacePayload(Client $client, DocumentCategory $category, array $overrides = []): array
{
    return array_merge([
        'client_id' => $client->id,
        'category_id' => $category->id,
        'title' => 'Nouveau contrat',
        'description' => 'Contrat de prestation',
        'issued_at' => '2026-12-01',
        'expires_at' => '2027-01-31',
        'file' => StoreDocumentFixture::pdfUpload('nouveau-contrat.pdf'),
    ], $overrides);
}

function chan102ExpirationInRootTransaction(callable $callback): mixed
{
    return RootTransactionDatabaseManager::withRootTransaction($callback);
}

it('expose les champs de création et d ajout de version dans les formulaires', function (): void {
    $director = DocumentsFilamentFixture::director();
    $document = DocumentsFilamentFixture::document(Client::factory()->create());

    Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->mountAction('createDocument')
        ->assertFormFieldExists('client_id')
        ->assertFormFieldExists('category_id')
        ->assertFormFieldExists('title')
        ->assertFormFieldExists('description')
        ->assertFormFieldExists('file')
        ->assertFormFieldExists('expires_at');

    Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->mountAction('addDocumentVersion')
        ->assertFormFieldExists('file')
        ->assertFormFieldExists('issued_at')
        ->assertFormFieldExists('expires_at');
});

it('crée un document avec sa date d expiration depuis la liste', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $category = DocumentCategory::factory()->create(['is_active' => true]);

    chan102ExpirationInRootTransaction(fn () => Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->assertActionVisible('createDocument')
        ->callAction('createDocument', data: chan102ExpirationInterfacePayload($client, $category))
        ->assertHasNoActionErrors()
        ->assertNotified('Document créé'));

    $document = Document::query()->sole();
    $version = $document->versions()->sole();

    expect($document->title)->toBe('Nouveau contrat')
        ->and($document->client_id)->toBe($client->id)
        ->and($version->version_number)->toBe(1)
        ->and($version->issued_at?->toDateString())->toBe('2026-12-01')
        ->and($version->expires_at?->toDateString())->toBe('2027-01-31')
        ->and(Storage::disk('documents')->exists($version->storage_path))->toBeTrue();
});

it('crée un document sans date d expiration', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $category = DocumentCategory::factory()->create(['is_active' => true]);

    chan102ExpirationInRootTransaction(fn () => Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->callAction('createDocument', data: chan102ExpirationInterfacePayload($client, $category, [
            'expires_at' => null,
        ]))
        ->assertHasNoActionErrors());

    expect(Document::query()->sole()->versions()->sole()->expires_at)->toBeNull();
});

it('refuse une date d expiration invalide avant stockage du fichier', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $category = DocumentCategory::factory()->create(['is_active' => true]);

    chan102ExpirationInRootTransaction(fn () => Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->callAction('createDocument', data: chan102ExpirationInterfacePayload($client, $category, [
            'expires_at' => '31/12/2026',
        ]))
        ->assertHasActionErrors(['expires_at']));

    expect(Document::query()->count())->toBe(0)
        ->and(DocumentVersion::query()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('refuse un fichier au contenu invalide sans créer de document', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $category = DocumentCategory::factory()->create(['is_active' => true]);

    chan102ExpirationInRootTransaction(fn () => Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->callAction('createDocument', data: chan102ExpirationInterfacePayload($client, $category, [
            'file' => UploadedFile::fake()->createWithContent('faux.pdf', 'pas un pdf'),
        ]))
        ->assertHasActionErrors(['file']));

    expect(Document::query()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('masque la création sans permission et ne crée rien si elle est révoquée après montage', function (): void {
    $viewer = DocumentsFilamentFixture::user('documents.documents.view');

    Livewire::actingAs($viewer)
        ->test(DocumentsPage::class)
        ->assertActionHidden('createDocument');

    $creator = DocumentsFilamentFixture::user(
        'documents.documents.view',
        'documents.documents.create',
        'clients.clients.view',
    );
    $client = Client::factory()->create();
    $category = DocumentCategory::factory()->create(['is_active' => true]);

    $component = Livewire::actingAs($creator)
        ->test(DocumentsPage::class)
        ->mountAction('createDocument')
        ->fillForm(chan102ExpirationInterfacePayload($client, $category));

    $creator->revokePermissionTo('documents.documents.create');

    $component->callMountedAction();

    expect(Document::query()->count())->toBe(0);
});

it('refuse une catégorie inactive et un client archivé côté serveur', function (): void {
    $director = DocumentsFilamentFixture::director();
    $archivedClient = Client::factory()->create();
    $archivedClient->archive();
    $category = DocumentCategory::factory()->create(['is_active' => true]);

    chan102ExpirationInRootTransaction(fn () => Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->callAction('createDocument', data: chan102ExpirationInterfacePayload($archivedClient, $category))
        ->assertHasActionErrors(['client_id']));

    $activeClient = Client::factory()->create();
    $inactiveCategory = DocumentCategory::factory()->create(['is_active' => false]);

    chan102ExpirationInRootTransaction(fn () => Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->callAction('createDocument', data: chan102ExpirationInterfacePayload($activeClient, $inactiveCategory))
        ->assertHasActionErrors(['category_id']));

    expect(Document::query()->count())->toBe(0);
});

it('ajoute une version avec sa date d expiration depuis le détail', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $initial = DocumentsFilamentFixture::version($document, 1, [
        'expires_at' => '2027-01-10',
    ]);

    chan102ExpirationInRootTransaction(fn () => Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertActionVisible('addDocumentVersion')
        ->callAction('addDocumentVersion', data: [
            'file' => StoreDocumentFixture::pdfUpload('version-2.pdf'),
            'issued_at' => '2026-12-10',
            'expires_at' => '2027-06-30',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Version ajoutée'));

    $next = DocumentVersion::query()->where('document_id', $document->id)->where('version_number', 2)->sole();

    expect($next->issued_at?->toDateString())->toBe('2026-12-10')
        ->and($next->expires_at?->toDateString())->toBe('2027-06-30')
        ->and($initial->fresh()?->expires_at?->toDateString())->toBe('2027-01-10')
        ->and(Storage::disk('documents')->exists($next->storage_path))->toBeTrue();
});

it('refuse une date d expiration invalide lors de l ajout de version', function (): void {
    $director = DocumentsFilamentFixture::director();
    $document = DocumentsFilamentFixture::document(Client::factory()->create());
    $initial = DocumentsFilamentFixture::version($document, 1);

    chan102ExpirationInRootTransaction(fn () => Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->callAction('addDocumentVersion', data: [
            'file' => StoreDocumentFixture::pdfUpload('version-2.pdf'),
            'issued_at' => null,
            'expires_at' => '2026-02-30',
        ])
        ->assertHasActionErrors(['expires_at']));

    expect($document->versions()->count())->toBe(1)
        ->and($initial->fresh()?->expires_at)->toBeNull()
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('masque l ajout de version sur un document archivé ou sans permission', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $archived = DocumentsFilamentFixture::document($client, ['status' => 'archived']);
    $viewer = DocumentsFilamentFixture::user('documents.documents.view');

    Livewire::actingAs($viewer)
        ->test(ViewDocumentPage::class, ['document' => $archived->id])
        ->assertActionHidden('addDocumentVersion');

    Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $archived->id])
        ->assertActionHidden('addDocumentVersion');
});

it('ne crée aucune version si la permission est révoquée après montage', function (): void {
    $creator = DocumentsFilamentFixture::user(
        'documents.documents.view',
        'documents.versions.create',
    );
    $document = DocumentsFilamentFixture::document(Client::factory()->create());

    $component = Livewire::actingAs($creator)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->mountAction('addDocumentVersion')
        ->fillForm([
            'file' => StoreDocumentFixture::pdfUpload('version-2.pdf'),
            'issued_at' => null,
            'expires_at' => '2027-06-30',
        ]);

    $creator->revokePermissionTo('documents.versions.create');

    $component->callMountedAction();

    expect(DocumentVersion::query()->where('document_id', $document->id)->count())->toBe(0);
});

it('affiche les dates et badges d échéance dans la liste et le détail', function (): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client, ['title' => 'Dossier avec échéance']);
    $old = DocumentsFilamentFixture::version($document, 1, [
        'issued_at' => '2026-11-01',
        'expires_at' => '2026-11-30',
    ]);
    $latest = DocumentsFilamentFixture::version($document, 2, [
        'issued_at' => '2026-12-01',
        'expires_at' => '2027-01-31',
    ]);

    $list = Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->assertTableColumnFormattedStateSet('expiration_state', 'Valide', $document->id);

    expect($list->html())->toContain('Expire le 31/01/2027');

    $this->actingAs($director)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk()
        ->assertSee('Valide')
        ->assertSee('Date d’expiration')
        ->assertSee('31/01/2027')
        ->assertSee('01/12/2026');

    Livewire::actingAs($director)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertCanSeeTableRecords([$latest->id, $old->id], inOrder: true)
        ->assertTableColumnFormattedStateSet('expires_at', '31/01/2027', $latest->id)
        ->assertTableColumnFormattedStateSet('expiration_state', 'Valide', $latest->id)
        ->assertTableColumnFormattedStateSet('expires_at', '30/11/2026', $old->id)
        ->assertTableColumnFormattedStateSet('expiration_state', 'Expiré', $old->id);
});

it('filtre la liste par état d échéance', function (string $filter, array $visibleTitles, array $hiddenTitles): void {
    $director = DocumentsFilamentFixture::director();
    $client = Client::factory()->create();

    $byTitle = [];

    $expired = DocumentsFilamentFixture::document($client, ['title' => 'Expiré']);
    DocumentsFilamentFixture::version($expired, 1, ['expires_at' => '2026-12-15']);
    $byTitle['Expiré'] = $expired->id;

    $due = DocumentsFilamentFixture::document($client, ['title' => 'Bientôt']);
    DocumentsFilamentFixture::version($due, 1, ['expires_at' => '2027-01-15']);
    $byTitle['Bientôt'] = $due->id;

    $valid = DocumentsFilamentFixture::document($client, ['title' => 'Valide']);
    DocumentsFilamentFixture::version($valid, 1, ['expires_at' => '2027-02-01']);
    $byTitle['Valide'] = $valid->id;

    $none = DocumentsFilamentFixture::document($client, ['title' => 'Sans échéance']);
    DocumentsFilamentFixture::version($none, 1, ['expires_at' => null]);
    $byTitle['Sans échéance'] = $none->id;

    $visibleIds = array_map(static fn (string $title): int => $byTitle[$title], $visibleTitles);
    $hiddenIds = array_map(static fn (string $title): int => $byTitle[$title], $hiddenTitles);

    $component = Livewire::actingAs($director)
        ->test(DocumentsPage::class)
        ->filterTable('expiration_filter', $filter)
        ->assertCanSeeTableRecords($visibleIds);

    if ($hiddenIds !== []) {
        $component->assertCanNotSeeTableRecords($hiddenIds);
    }
})->with([
    'expirés' => ['expired', ['Expiré'], ['Bientôt', 'Valide', 'Sans échéance']],
    'arrivent à échéance' => ['due_soon', ['Bientôt'], ['Expiré', 'Valide', 'Sans échéance']],
    'valides' => ['valid', ['Valide'], ['Expiré', 'Bientôt', 'Sans échéance']],
    'sans échéance' => ['without_expiration', ['Sans échéance'], ['Expiré', 'Bientôt', 'Valide']],
    'tous' => ['all', ['Expiré', 'Bientôt', 'Valide', 'Sans échéance'], []],
]);
