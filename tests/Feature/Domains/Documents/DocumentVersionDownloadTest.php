<?php

use App\Domains\Documents\Data\DocumentDownload;
use App\Domains\Documents\Exceptions\DocumentFileUnavailable;
use App\Domains\Documents\Exceptions\DocumentFileUnavailableReason;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentVersionDownload;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToReadFile;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

beforeEach(function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
});

afterEach(function (): void {
    Storage::fake('documents');
});

/**
 * @return array{version: DocumentVersion, content: string}
 */
function documentVersionDownloadFixture(
    Document $document,
    bool $writeFile = true,
    ?string $content = null,
    ?int $sizeBytes = null,
    ?string $path = null,
    ?string $operationId = null,
    ?string $storageName = null,
    string $originalName = 'contrat.pdf',
): array {
    $content ??= StoreDocumentFixture::pdfBytes();
    $operationId ??= (string) Str::uuid();
    $storageName ??= bin2hex(random_bytes(16)).'.pdf';
    $path ??= $operationId.'/'.$storageName;

    $version = DocumentVersion::factory()->forDocument($document)->create([
        'original_name' => $originalName,
        'version_number' => 1,
        'storage_operation_id' => $operationId,
        'storage_name' => $storageName,
        'storage_path' => $path,
        'mime_type' => 'application/pdf',
        'size_bytes' => $sizeBytes ?? strlen($content),
        'checksum_sha256' => hash('sha256', $content),
    ]);

    if ($writeFile) {
        Storage::disk('documents')->put($path, $content);
    }

    return ['version' => $version, 'content' => $content];
}

function documentVersionDownloadActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    return $actor;
}

it('retourne le flux et les métadonnées pour un téléchargement autorisé', function (): void {
    $actor = documentVersionDownloadActor();
    $document = Document::factory()->create();
    ['version' => $version, 'content' => $content] = documentVersionDownloadFixture(
        $document,
        originalName: 'contrat-signé.pdf',
    );

    $download = app(DocumentVersionDownload::class)->read($actor, $document->id, $version->id);

    expect($download)->toBeInstanceOf(DocumentDownload::class)
        ->and($download->originalName)->toBe('contrat-signé.pdf')
        ->and($download->mimeType)->toBe('application/pdf')
        ->and($download->sizeBytes)->toBe(strlen($content))
        ->and(is_resource($download->stream))->toBeTrue()
        ->and(get_object_vars($download))->not->toHaveKey('storage_path')
        ->and(get_object_vars($download))->not->toHaveKey('storage_name')
        ->and(get_object_vars($download))->not->toHaveKey('storage_operation_id');

    try {
        expect(stream_get_contents($download->stream))->toBe($content);
    } finally {
        fclose($download->stream);
    }
});

it('refuse le téléchargement sans permission avant toute requête documentaire', function (): void {
    $actor = User::factory()->create();
    $document = Document::factory()->create();
    ['version' => $version] = documentVersionDownloadFixture($document);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        expect(fn () => app(DocumentVersionDownload::class)->read($actor, $document->id, $version->id))
            ->toThrow(AuthorizationException::class);
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $documentQueries = collect($queries)->filter(
        fn (array $query): bool => str_contains((string) $query['query'], 'from "documents"')
            || str_contains((string) $query['query'], 'from "document_versions"'),
    );

    expect($documentQueries)->toBeEmpty();
});

it('retourne null pour un document inexistant', function (): void {
    $actor = documentVersionDownloadActor();

    expect(app(DocumentVersionDownload::class)->read($actor, 999999, 1))->toBeNull();
});

it('retourne null pour une version inexistante', function (): void {
    $actor = documentVersionDownloadActor();
    $document = Document::factory()->create();

    expect(app(DocumentVersionDownload::class)->read($actor, $document->id, 999999))->toBeNull();
});

it('retourne null pour une version appartenant à un autre document', function (): void {
    $actor = documentVersionDownloadActor();
    $documentA = Document::factory()->create();
    $documentB = Document::factory()->create();
    ['version' => $versionB] = documentVersionDownloadFixture($documentB);

    expect(app(DocumentVersionDownload::class)->read($actor, $documentA->id, $versionB->id))
        ->toBeNull();
});

it('retourne null pour des identifiants non positifs', function (): void {
    $actor = documentVersionDownloadActor();
    $download = app(DocumentVersionDownload::class);

    expect($download->read($actor, 0, 1))->toBeNull()
        ->and($download->read($actor, 1, 0))->toBeNull()
        ->and($download->read($actor, -1, -1))->toBeNull();
});

it('rejette un chemin invalide comme métadonnée invalide', function (): void {
    $actor = documentVersionDownloadActor();
    $document = Document::factory()->create();
    $operationId = (string) Str::uuid();
    $storageName = 'fichier.txt';
    ['version' => $version] = documentVersionDownloadFixture(
        $document,
        writeFile: false,
        path: $operationId.'/'.$storageName,
        operationId: $operationId,
        storageName: $storageName,
    );

    try {
        app(DocumentVersionDownload::class)->read($actor, $document->id, $version->id);
    } catch (DocumentFileUnavailable $exception) {
        expect($exception->reason)->toBe(DocumentFileUnavailableReason::InvalidMetadata);

        return;
    }

    test()->fail('DocumentFileUnavailable attendue pour un chemin invalide.');
});

it('rejette un chemin incohérent avec les métadonnées de stockage', function (): void {
    $actor = documentVersionDownloadActor();
    $document = Document::factory()->create();
    $operationId = (string) Str::uuid();
    $storageName = bin2hex(random_bytes(16)).'.pdf';
    ['version' => $version] = documentVersionDownloadFixture(
        $document,
        writeFile: false,
        path: (string) Str::uuid().'/'.str_repeat('a', 32).'.pdf',
        operationId: $operationId,
        storageName: $storageName,
    );

    try {
        app(DocumentVersionDownload::class)->read($actor, $document->id, $version->id);
    } catch (DocumentFileUnavailable $exception) {
        expect($exception->reason)->toBe(DocumentFileUnavailableReason::InvalidMetadata);

        return;
    }

    test()->fail('DocumentFileUnavailable attendue pour un chemin incohérent.');
});

it('signale un fichier absent comme Missing', function (): void {
    $actor = documentVersionDownloadActor();
    $document = Document::factory()->create();
    ['version' => $version] = documentVersionDownloadFixture($document, writeFile: false);

    try {
        app(DocumentVersionDownload::class)->read($actor, $document->id, $version->id);
    } catch (DocumentFileUnavailable $exception) {
        expect($exception->reason)->toBe(DocumentFileUnavailableReason::Missing);

        return;
    }

    test()->fail('DocumentFileUnavailable attendue pour un fichier absent.');
});

it('signale une taille incohérente comme InvalidMetadata', function (): void {
    $actor = documentVersionDownloadActor();
    $document = Document::factory()->create();
    ['version' => $version] = documentVersionDownloadFixture(
        $document,
        sizeBytes: 999999,
    );

    try {
        app(DocumentVersionDownload::class)->read($actor, $document->id, $version->id);
    } catch (DocumentFileUnavailable $exception) {
        expect($exception->reason)->toBe(DocumentFileUnavailableReason::InvalidMetadata);

        return;
    }

    test()->fail('DocumentFileUnavailable attendue pour une taille incohérente.');
});

it('traduit une erreur de lecture en ReadFailure', function (): void {
    $actor = documentVersionDownloadActor();
    $document = Document::factory()->create();
    ['version' => $version] = documentVersionDownloadFixture($document, writeFile: false);

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('readStream')->once()->andThrow(
        UnableToReadFile::fromLocation('document.pdf', 'Permission denied'),
    );
    Storage::set('documents', $disk);

    try {
        app(DocumentVersionDownload::class)->read($actor, $document->id, $version->id);
    } catch (DocumentFileUnavailable $exception) {
        expect($exception->reason)->toBe(DocumentFileUnavailableReason::ReadFailure);

        return;
    }

    test()->fail('DocumentFileUnavailable attendue pour une erreur de lecture.');
});

it('ferme le flux lorsque la taille est incohérente', function (): void {
    $actor = documentVersionDownloadActor();
    $document = Document::factory()->create();
    ['version' => $version] = documentVersionDownloadFixture($document, writeFile: false);

    $stream = fopen('php://temp', 'r+');

    if ($stream === false) {
        test()->fail('Impossible de créer le flux de test.');
    }

    fwrite($stream, 'x');

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('readStream')->once()->andReturn($stream);
    Storage::set('documents', $disk);

    try {
        app(DocumentVersionDownload::class)->read($actor, $document->id, $version->id);
    } catch (DocumentFileUnavailable) {
        // Le flux doit être fermé par le service en cas d'échec.
    }

    expect(is_resource($stream))->toBeFalse();
});
