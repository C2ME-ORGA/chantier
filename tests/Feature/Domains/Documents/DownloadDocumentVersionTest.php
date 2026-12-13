<?php

use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Http\Middleware\TrackAuthenticatedDevice;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

/**
 * Flux de test qui échoue à la lecture tout en restant valide pour fstat().
 */
final class DownloadDocumentVersionFailingStream
{
    public static bool $closed = false;

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return true;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [
            'dev' => 0,
            'ino' => 0,
            'mode' => 0100444,
            'nlink' => 1,
            'uid' => 0,
            'gid' => 0,
            'rdev' => 0,
            'size' => 4,
            'atime' => 0,
            'mtime' => 0,
            'ctime' => 0,
            'blksize' => -1,
            'blocks' => -1,
        ];
    }

    public function stream_close(): void
    {
        self::$closed = true;
    }
}

beforeEach(function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
});

afterEach(function (): void {
    Storage::fake('documents');

    if (in_array('download-failing', stream_get_wrappers(), true)) {
        stream_wrapper_unregister('download-failing');
    }
});

/**
 * @return array{version: DocumentVersion, content: string}
 */
function downloadDocumentVersionHttpFixture(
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

function downloadDocumentVersionHttpActor(string $role = 'DIR', bool $withMfa = true): User
{
    $actor = User::factory()->create();
    $actor->assignRole($role);

    if ($withMfa) {
        $provider = AppAuthentication::make();
        $provider->saveSecret($actor, $provider->generateSecret());
    }

    return $actor;
}

function downloadDocumentVersionHttpUrl(Document $document, DocumentVersion $version): string
{
    return route('filament.admin.documents.versions.download', [
        'document' => $document->getKey(),
        'version' => $version->getKey(),
    ]);
}

it('enregistre la route avec le nom et le middleware attendus', function (): void {
    $route = Route::getRoutes()->getByName('filament.admin.documents.versions.download');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('admin/documents/{document}/versions/{version}/download')
        ->and($route->gatherMiddleware())->toContain(TrackAuthenticatedDevice::class);
});

it('redirige un invité vers la connexion du panel', function (): void {
    $this->get('/admin/documents/1/versions/1/download')
        ->assertRedirect('/admin/login');
});

it('retourne 401 à un invité JSON', function (): void {
    $this->getJson('/admin/documents/1/versions/1/download')
        ->assertUnauthorized();
});

it('refuse un utilisateur sans accès au panel', function (): void {
    $actor = User::factory()->create();

    $this->actingAs($actor)
        ->get('/admin/documents/1/versions/1/download')
        ->assertForbidden();
});

it('refuse un utilisateur du panel sans permission documentaire', function (): void {
    $actor = downloadDocumentVersionHttpActor('ADM');
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture($document);

    $this->actingAs($actor)
        ->get(downloadDocumentVersionHttpUrl($document, $version))
        ->assertForbidden();
});

it('télécharge le contenu exact avec les en-têtes attendus', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version, 'content' => $content] = downloadDocumentVersionHttpFixture($document);

    $response = $this->actingAs($actor)
        ->get(downloadDocumentVersionHttpUrl($document, $version));

    $response->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('content-length', (string) strlen($content))
        ->assertHeader('x-content-type-options', 'nosniff')
        ->assertHeaderContains('cache-control', 'no-store')
        ->assertHeaderContains('cache-control', 'private')
        ->assertDownload('contrat.pdf');

    expect($response->baseResponse)->toBeInstanceOf(StreamedResponse::class)
        ->and($response->streamedContent())->toBe($content)
        ->and($response->headers->__toString())->not->toContain($version->storage_path)
        ->not->toContain($version->storage_name)
        ->not->toContain($version->storage_operation_id);
});

it('retourne 404 pour un document inexistant', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture($document);

    $this->actingAs($actor)
        ->getJson('/admin/documents/999999/versions/'.$version->getKey().'/download')
        ->assertNotFound();
});

it('retourne 404 pour une version inexistante', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();

    $this->actingAs($actor)
        ->getJson('/admin/documents/'.$document->getKey().'/versions/999999/download')
        ->assertNotFound();
});

it('retourne 404 pour une version appartenant à un autre document', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $documentA = Document::factory()->create();
    $documentB = Document::factory()->create();
    ['version' => $versionB] = downloadDocumentVersionHttpFixture($documentB);

    $this->actingAs($actor)
        ->getJson(downloadDocumentVersionHttpUrl($documentA, $versionB))
        ->assertNotFound();
});

it('retourne 404 pour un identifiant non numérique', function (): void {
    $actor = downloadDocumentVersionHttpActor();

    $this->actingAs($actor)
        ->getJson('/admin/documents/not-a-number/versions/1/download')
        ->assertNotFound();
});

it('retourne 404 lorsque le fichier est absent', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture($document, writeFile: false);

    $this->actingAs($actor)
        ->getJson(downloadDocumentVersionHttpUrl($document, $version))
        ->assertNotFound();
});

it('retourne 404 et journalise sans données de stockage pour un chemin incohérent', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    $mismatchedPath = (string) Str::uuid().'/'.str_repeat('a', 32).'.pdf';

    ['version' => $version] = downloadDocumentVersionHttpFixture(
        $document,
        writeFile: false,
        path: $mismatchedPath,
    );

    Log::spy();

    $response = $this->actingAs($actor)
        ->getJson(downloadDocumentVersionHttpUrl($document, $version));

    $response->assertNotFound();

    expect($response->getContent())
        ->not->toContain($mismatchedPath)
        ->not->toContain($version->storage_name)
        ->not->toContain($version->storage_operation_id);

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(function (string $message, array $context) use ($document, $version, $mismatchedPath): bool {
            expect($message)->toBe('documents.download.unavailable')
                ->and($context['reason'])->toBe('invalid_metadata')
                ->and($context['document_id'])->toBe($document->getKey())
                ->and($context['version_id'])->toBe($version->getKey())
                ->and((string) json_encode($context))->not->toContain($mismatchedPath)
                ->not->toContain($version->storage_name)
                ->not->toContain($version->storage_operation_id);

            return true;
        });
});

it('retourne 404 et journalise sans données de stockage pour une taille incohérente', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture(
        $document,
        sizeBytes: strlen(StoreDocumentFixture::pdfBytes()) + 1,
    );

    Log::spy();

    $response = $this->actingAs($actor)
        ->getJson(downloadDocumentVersionHttpUrl($document, $version));

    $response->assertNotFound();

    expect($response->getContent())
        ->not->toContain($version->storage_path)
        ->not->toContain($version->storage_name)
        ->not->toContain($version->storage_operation_id);

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(function (string $message, array $context) use ($document, $version): bool {
            expect($message)->toBe('documents.download.unavailable')
                ->and($context['reason'])->toBe('invalid_metadata')
                ->and($context['document_id'])->toBe($document->getKey())
                ->and($context['version_id'])->toBe($version->getKey())
                ->and((string) json_encode($context))->not->toContain($version->storage_path)
                ->not->toContain($version->storage_name)
                ->not->toContain($version->storage_operation_id);

            return true;
        });
});

it('retourne 500 et journalise sans données de stockage pour une erreur de lecture', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture($document, writeFile: false);

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('readStream')->once()->andThrow(
        UnableToReadFile::fromLocation('document.pdf', 'Permission denied'),
    );

    Storage::set('documents', $disk);
    Log::spy();

    $response = $this->actingAs($actor)
        ->getJson(downloadDocumentVersionHttpUrl($document, $version));

    $response->assertStatus(500);

    expect($response->getContent())
        ->not->toContain('Permission denied')
        ->not->toContain($version->storage_path)
        ->not->toContain($version->storage_name)
        ->not->toContain($version->storage_operation_id);

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(function (string $message, array $context) use ($document, $version): bool {
            expect($message)->toBe('documents.download.unavailable')
                ->and($context['reason'])->toBe('read_failure')
                ->and($context['document_id'])->toBe($document->getKey())
                ->and($context['version_id'])->toBe($version->getKey())
                ->and($context['exception'])->toBe(UnableToReadFile::class)
                ->and((string) json_encode($context))->not->toContain('Permission denied')
                ->not->toContain($version->storage_path)
                ->not->toContain($version->storage_name)
                ->not->toContain($version->storage_operation_id);

            return true;
        });
});

it('produit un Content-Disposition sûr pour un nom original complexe', function (string $originalName): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture(
        $document,
        originalName: $originalName,
    );

    $response = $this->actingAs($actor)
        ->get(downloadDocumentVersionHttpUrl($document, $version));

    $response->assertOk()
        ->assertHeaderContains('content-disposition', 'attachment;')
        ->assertHeaderContains('content-disposition', "filename*=utf-8''".rawurlencode($originalName));

    expect($response->streamedContent())->not->toBeEmpty();
})->with([
    'accentué' => ['Contrat été.pdf'],
    'espaces et guillemets' => ['Contrat "final" été.pdf'],
]);

it('utilise un nom générique sûr pour un nom original invalide', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture(
        $document,
        originalName: '../secret.pdf',
    );

    Log::spy();

    $response = $this->actingAs($actor)
        ->get(downloadDocumentVersionHttpUrl($document, $version));

    $response->assertOk()
        ->assertHeaderContains('content-disposition', 'attachment;')
        ->assertHeaderContains('content-disposition', 'filename=document.pdf');

    expect($response->headers->get('content-disposition'))->not->toContain('secret.pdf')
        ->and($response->streamedContent())->not->toBeEmpty();

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context) use ($version): bool {
            expect($message)->toBe('documents.download.filename_fallback')
                ->and((string) json_encode($context))->not->toContain('secret.pdf')
                ->not->toContain($version->storage_path)
                ->not->toContain($version->storage_name)
                ->not->toContain($version->storage_operation_id);

            return true;
        });
});

it('ferme le flux après un téléchargement réussi', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture($document);

    $before = count(get_resources('stream'));

    $response = $this->actingAs($actor)
        ->get(downloadDocumentVersionHttpUrl($document, $version));

    $response->assertOk();

    $during = count(get_resources('stream'));
    $response->streamedContent();
    $after = count(get_resources('stream'));

    expect($during)->toBeGreaterThan($before)
        ->and($after)->toBe($before);
});

it('ferme le flux pour une requête HEAD', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version, 'content' => $content] = downloadDocumentVersionHttpFixture($document);

    $before = count(get_resources('stream'));

    $response = $this->actingAs($actor)
        ->head(downloadDocumentVersionHttpUrl($document, $version));

    $after = count(get_resources('stream'));

    $response->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('content-length', (string) strlen($content))
        ->assertHeaderContains('content-disposition', 'attachment;');

    expect($response->baseResponse)->not->toBeInstanceOf(StreamedResponse::class)
        ->and((string) $response->getContent())->toBe('')
        ->and($after)->toBe($before);
});

it('applique les contrôles du service pour une requête HEAD', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture($document, writeFile: false);

    $this->actingAs($actor)
        ->head(downloadDocumentVersionHttpUrl($document, $version))
        ->assertNotFound();
});

it('ferme le flux lorsqu’une erreur survient pendant le callback', function (): void {
    $actor = downloadDocumentVersionHttpActor();
    $document = Document::factory()->create();
    ['version' => $version] = downloadDocumentVersionHttpFixture(
        $document,
        writeFile: false,
        content: 'abcd',
        sizeBytes: 4,
    );

    DownloadDocumentVersionFailingStream::$closed = false;
    stream_wrapper_register('download-failing', DownloadDocumentVersionFailingStream::class);

    $stream = fopen('download-failing://document', 'rb');

    if (! is_resource($stream)) {
        test()->fail('Impossible de créer le flux de test.');
    }

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('readStream')->once()->andReturn($stream);

    Storage::set('documents', $disk);
    Log::spy();

    $response = $this->actingAs($actor)
        ->get(downloadDocumentVersionHttpUrl($document, $version));

    $response->assertOk();

    expect($response->streamedContent())->toBe('')
        ->and(DownloadDocumentVersionFailingStream::$closed)->toBeTrue();

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(function (string $message, array $context) use ($document, $version): bool {
            expect($message)->toBe('documents.download.stream_failed')
                ->and($context['document_id'])->toBe($document->getKey())
                ->and($context['version_id'])->toBe($version->getKey())
                ->and((string) json_encode($context))->not->toContain($version->storage_path)
                ->not->toContain($version->storage_name)
                ->not->toContain($version->storage_operation_id);

            return true;
        });
});
