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
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Domains\Documents\Support\RootTransactionDatabaseManager;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

afterEach(function (): void {
    ClientActivityLog::flushEventListeners();
    Storage::fake('documents');
});

function mariaDbDocumentActivityActor(): User
{
    $actor = User::factory()->create();
    $actor->givePermissionTo([
        Permission::findOrCreate('documents.documents.create', 'web'),
        Permission::findOrCreate('documents.versions.create', 'web'),
    ]);

    return $actor;
}

function mariaDbCreateDocument(User $actor, Client $client): Document
{
    $category = DocumentCategory::factory()->create([
        'code' => 'contrat',
        'name' => 'Contrat',
        'is_active' => true,
    ]);

    return RootTransactionDatabaseManager::withRootTransaction(
        fn (): Document => app(StoreDocument::class)->handle(
            $actor,
            (int) $client->getKey(),
            StoreDocumentFixture::pdfUpload('initial.pdf'),
            [
                'title' => 'Document MariaDB',
                'category_id' => $category->id,
                'description' => null,
                'issued_at' => null,
            ],
        ),
    );
}

it('valide le journal documentaire dans la même transaction MariaDB que le document', function (): void {
    Storage::fake('documents');

    $actor = mariaDbDocumentActivityActor();
    $client = Client::factory()->create();

    $document = mariaDbCreateDocument($actor, $client);

    $log = ClientActivityLog::query()
        ->where('subject_type', $client->getMorphClass())
        ->where('subject_id', $client->getKey())
        ->where('action', ClientActivityRecorder::ACTION_DOCUMENT_CREATED)
        ->sole();

    expect($document->client_id)->toBe($client->id)
        ->and($log->context)->toMatchArray([
            'document_title' => 'Document MariaDB',
            'document_category_name' => 'Contrat',
            'document_type' => 'Contrat',
            'file_name' => 'initial.pdf',
        ])
        ->and(Document::query()->count())->toBe(1)
        ->and(ClientActivityLog::query()->count())->toBe(1);
});

it('annule la version MariaDB et son journal quand l écriture du journal échoue', function (): void {
    Storage::fake('documents');

    $actor = mariaDbDocumentActivityActor();
    $client = Client::factory()->create();
    $document = mariaDbCreateDocument($actor, $client);
    $initial = new RuntimeException('échec journal MariaDB');

    ClientActivityLog::creating(static function () use ($initial): void {
        throw $initial;
    });

    $thrown = null;

    try {
        RootTransactionDatabaseManager::withRootTransaction(
            fn (): DocumentVersion => app(StoreDocumentVersion::class)->handle(
                $actor,
                $document,
                StoreDocumentFixture::pdfUpload('version-2.pdf'),
            ),
        );
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBe($initial)
        ->and(DocumentVersion::query()->where('document_id', $document->getKey())->count())->toBe(1)
        ->and(ClientActivityLog::query()
            ->where('action', ClientActivityRecorder::ACTION_DOCUMENT_VERSION_ADDED)
            ->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
});
