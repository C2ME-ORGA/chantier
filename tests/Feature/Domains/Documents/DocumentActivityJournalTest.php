<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Domains\Documents\Actions\StoreDocument;
use App\Domains\Documents\Actions\StoreDocumentVersion;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domains\Documents\Support\RootTransactionDatabaseManager;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

beforeEach(function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
    ClientActivityLog::flushEventListeners();
    Storage::fake('documents');
});

function documentActivityActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    return $actor;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function createDocumentForActivityJournal(
    User $actor,
    Client $client,
    string $fileName = 'contrat.pdf',
    array $overrides = [],
): Document {
    $category = DocumentCategory::query()->firstOrCreate(
        ['code' => 'contrat'],
        [
            'name' => 'Contrat',
            'description' => null,
            'is_active' => true,
            'sort_order' => 0,
        ],
    );

    return RootTransactionDatabaseManager::withRootTransaction(
        fn (): Document => app(StoreDocument::class)->handle(
            $actor,
            (int) $client->getKey(),
            StoreDocumentFixture::pdfUpload($fileName),
            array_merge([
                'title' => 'Contrat de travaux',
                'category_id' => $category->getKey(),
                'description' => null,
                'issued_at' => null,
            ], $overrides),
        ),
    );
}

function addDocumentVersionForActivityJournal(
    User $actor,
    Document $document,
    string $fileName = 'version-2.pdf',
): DocumentVersion {
    return RootTransactionDatabaseManager::withRootTransaction(
        fn (): DocumentVersion => app(StoreDocumentVersion::class)->handle(
            $actor,
            $document,
            StoreDocumentFixture::pdfUpload($fileName),
        ),
    );
}

/**
 * @return Collection<int, ClientActivityLog>
 */
function documentActivityLogs(Client $client, ?string $action = null): Collection
{
    $query = ClientActivityLog::query()
        ->where('subject_type', $client->getMorphClass())
        ->where('subject_id', $client->getKey());

    if ($action !== null) {
        $query->where('action', $action);
    }

    return $query->get();
}

it('génère exactement un événement de création avec les informations d’affichage', function (): void {
    $actor = documentActivityActor();
    $client = Client::factory()->create();

    Carbon::setTestNow('2026-05-01 10:15:00');

    createDocumentForActivityJournal($actor, $client, 'Contrat signé.pdf', [
        'title' => 'Contrat de travaux',
    ]);

    $logs = documentActivityLogs($client, ClientActivityRecorder::ACTION_DOCUMENT_CREATED);

    expect($logs)->toHaveCount(1);

    $log = $logs->sole();

    expect($log->subject_type)->toBe($client->getMorphClass())
        ->and((int) $log->subject_id)->toBe((int) $client->getKey())
        ->and((int) $log->actor_user_id)->toBe((int) $actor->getKey())
        ->and($log->occurred_at?->format('Y-m-d H:i:s'))->toBe('2026-05-01 10:15:00')
        ->and($log->context)->toMatchArray([
            'document_title' => 'Contrat de travaux',
            'document_category_name' => 'Contrat',
            'document_type' => 'Contrat',
            'file_name' => 'Contrat signé.pdf',
        ]);

    expect(array_keys(is_array($log->context) ? $log->context : []))
        ->toEqualCanonicalizing(['document_title', 'document_category_name', 'document_type', 'file_name']);
});

it('conserve le nom de la catégorie en snapshot après un renommage ultérieur', function (): void {
    $actor = documentActivityActor();
    $client = Client::factory()->create();
    $category = DocumentCategory::factory()->create([
        'code' => 'suivi_de_chantier',
        'name' => 'Suivi de chantier',
    ]);

    $document = createDocumentForActivityJournal($actor, $client, 'suivi.pdf', [
        'title' => 'Compte rendu de chantier',
        'category_id' => $category->id,
    ]);

    $category->update(['name' => 'Suivi renommé']);

    $log = documentActivityLogs($client, ClientActivityRecorder::ACTION_DOCUMENT_CREATED)->sole();

    expect($log->context)->toMatchArray([
        'document_title' => 'Compte rendu de chantier',
        'document_category_name' => 'Suivi de chantier',
        'document_type' => 'Suivi de chantier',
    ])
        ->and($document->fresh()->category?->name)->toBe('Suivi renommé');
});

it('génère exactement un événement de version avec le numéro réellement persisté', function (): void {
    $actor = documentActivityActor();
    $client = Client::factory()->create();

    Carbon::setTestNow('2026-05-02 09:00:00');
    $document = createDocumentForActivityJournal($actor, $client, 'initial.pdf');

    Carbon::setTestNow('2026-05-03 11:30:00');
    $version = addDocumentVersionForActivityJournal($actor, $document, 'version-2.pdf');

    $logs = documentActivityLogs($client, ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED);

    expect($version->version_number)->toBe(2)
        ->and($logs)->toHaveCount(1);

    $log = $logs->sole();

    expect((int) $log->actor_user_id)->toBe((int) $actor->getKey())
        ->and($log->occurred_at?->format('Y-m-d H:i:s'))->toBe('2026-05-03 11:30:00')
        ->and($log->context)->toMatchArray([
            'document_title' => 'Contrat de travaux',
            'version_number' => 2,
            'file_name' => 'version-2.pdf',
        ]);

    expect(array_keys(is_array($log->context) ? $log->context : []))
        ->toEqualCanonicalizing(['document_title', 'version_number', 'file_name']);
});

it('ne laisse aucun événement quand la création du document échoue', function (): void {
    $actor = documentActivityActor();
    $client = Client::factory()->create();
    $initial = new RuntimeException('échec journal document');

    ClientActivityLog::creating(static function () use ($initial): void {
        throw $initial;
    });

    $thrown = null;

    try {
        createDocumentForActivityJournal($actor, $client);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBe($initial)
        ->and(Document::query()->count())->toBe(0)
        ->and(DocumentVersion::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('ne laisse aucun événement quand l’ajout de version échoue', function (): void {
    $actor = documentActivityActor();
    $client = Client::factory()->create();
    $document = createDocumentForActivityJournal($actor, $client, 'initial.pdf');
    $initial = new RuntimeException('échec journal version');

    ClientActivityLog::creating(static function () use ($initial): void {
        throw $initial;
    });

    $thrown = null;

    try {
        addDocumentVersionForActivityJournal($actor, $document, 'version-2.pdf');
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBe($initial)
        ->and(DocumentVersion::query()->where('document_id', $document->getKey())->count())->toBe(1)
        ->and(documentActivityLogs($client, ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED))->toBeEmpty()
        ->and(documentActivityLogs($client))->toHaveCount(1)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
});

it('ne crée aucun doublon ni aucune donnée interne de stockage', function (): void {
    $actor = documentActivityActor();
    $client = Client::factory()->create();

    $document = createDocumentForActivityJournal($actor, $client, 'initial.pdf');
    addDocumentVersionForActivityJournal($actor, $document, 'version-2.pdf');

    $logs = documentActivityLogs($client);

    expect($logs)->toHaveCount(2)
        ->and(documentActivityLogs($client, ClientActivityRecorder::ACTION_DOCUMENT_CREATED))->toHaveCount(1)
        ->and(documentActivityLogs($client, ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED))->toHaveCount(1);

    foreach ($logs as $log) {
        $context = is_array($log->context) ? $log->context : [];

        expect($context)->not->toHaveKey('storage_path')
            ->and($context)->not->toHaveKey('storage_name')
            ->and($context)->not->toHaveKey('storage_operation_id')
            ->and($context)->not->toHaveKey('client_id')
            ->and($context)->not->toHaveKey('uploaded_by_user_id');
    }
});
