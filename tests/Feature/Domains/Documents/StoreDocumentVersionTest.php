<?php

use App\Domains\Documents\Actions\StoreDocumentVersion;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentVersionPresence;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Domains\Documents\Support\RootTransactionDatabaseManager;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFakePresence;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

beforeEach(function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
});

afterEach(function (): void {
    Storage::fake('documents');
});

function storeDocumentVersionActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    return $actor;
}

function storeDocumentVersionTarget(): Document
{
    return Document::factory()->active()->create();
}

function storeDocumentVersionAtRoot(
    User $actor,
    Document $document,
    UploadedFile $file,
    ?DateTimeInterface $issuedAt = null,
): DocumentVersion {
    return RootTransactionDatabaseManager::withRootTransaction(
        fn (): DocumentVersion => app(StoreDocumentVersion::class)->handle(
            $actor,
            $document,
            $file,
            $issuedAt,
        ),
    );
}

function expectStoreDocumentVersionValidationError(callable $callback, string $field): void
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);

        return;
    }

    throw new RuntimeException(sprintf('ValidationException attendue sur le champ « %s ».', $field));
}

it('crée la version 2 après une version initiale', function (): void {
    $actor = storeDocumentVersionActor();
    $document = storeDocumentVersionTarget();
    $initial = DocumentVersion::factory()
        ->forDocument($document)
        ->create(['original_name' => 'initial.pdf']);

    $before = $document->fresh()->only([
        'client_id',
        'original_name',
        'title',
        'description',
        'type',
        'mime_type',
        'status',
    ]);

    $pdfBytes = StoreDocumentFixture::pdfBytes();

    $version = storeDocumentVersionAtRoot(
        $actor,
        $document,
        StoreDocumentFixture::pdfUpload('version-2.pdf'),
        new DateTimeImmutable('2026-12-20 09:30:00'),
    );

    expect($version->document_id)->toBe($document->id)
        ->and($version->version_number)->toBe(2)
        ->and($version->original_name)->toBe('version-2.pdf')
        ->and($version->storage_operation_id)->toMatch('/^[0-9a-f-]{36}$/')
        ->and($version->storage_name)->toMatch('/^[a-f0-9]{32}\.pdf$/')
        ->and($version->storage_path)->toBe($version->storage_operation_id.'/'.$version->storage_name)
        ->and($version->mime_type)->toBe('application/pdf')
        ->and($version->size_bytes)->toBe(strlen($pdfBytes))
        ->and($version->checksum_sha256)->toBe(hash('sha256', $pdfBytes))
        ->and($version->uploaded_by_user_id)->toBe($actor->id)
        ->and($version->issued_at?->toDateString())->toBe('2026-12-20')
        ->and(Storage::disk('documents')->exists($version->storage_path))->toBeTrue();

    expect($initial->fresh()->version_number)->toBe(1)
        ->and($document->fresh()->only(array_keys($before)))->toBe($before);
});

it('incrémente après plusieurs versions existantes', function (): void {
    $actor = storeDocumentVersionActor();
    $document = storeDocumentVersionTarget();

    DocumentVersion::factory()->forDocument($document)->create(['version_number' => 1]);
    DocumentVersion::factory()->forDocument($document)->create(['version_number' => 2]);
    DocumentVersion::factory()->forDocument($document)->create(['version_number' => 3]);

    $version = storeDocumentVersionAtRoot(
        $actor,
        $document,
        StoreDocumentFixture::pdfUpload('version-4.pdf'),
    );

    expect($version->version_number)->toBe(4);
});

it('laisse issued_at null quand aucune date n est fournie', function (): void {
    $version = storeDocumentVersionAtRoot(
        storeDocumentVersionActor(),
        storeDocumentVersionTarget(),
        StoreDocumentFixture::pdfUpload(),
    );

    expect($version->issued_at)->toBeNull();
});

it('refuse un acteur sans permission sans stocker de fichier', function (): void {
    $document = storeDocumentVersionTarget();
    $actor = User::factory()->create();

    expect(fn () => app(StoreDocumentVersion::class)->handle(
        $actor,
        $document,
        StoreDocumentFixture::pdfUpload(),
    ))->toThrow(AuthorizationException::class);

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(DocumentVersion::query()->count())->toBe(0);
});

it('refuse un document inexistant', function (): void {
    $document = storeDocumentVersionTarget();
    $document->delete();

    expectStoreDocumentVersionValidationError(
        fn () => app(StoreDocumentVersion::class)->handle(
            storeDocumentVersionActor(),
            $document,
            StoreDocumentFixture::pdfUpload(),
        ),
        'document_id',
    );

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(DocumentVersion::query()->count())->toBe(0);
});

it('refuse un document archivé', function (): void {
    $document = Document::factory()->archived()->create();

    expectStoreDocumentVersionValidationError(
        fn () => app(StoreDocumentVersion::class)->handle(
            storeDocumentVersionActor(),
            $document,
            StoreDocumentFixture::pdfUpload(),
        ),
        'document_id',
    );

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(DocumentVersion::query()->count())->toBe(0);
});

it('revérifie le statut du document sous verrou', function (): void {
    $document = storeDocumentVersionTarget();
    $updated = false;

    DB::listen(function (QueryExecuted $query) use ($document, &$updated): void {
        if ($updated || ! str_contains($query->sql, 'from "documents"')) {
            return;
        }

        $updated = true;
        DB::table('documents')->where('id', $document->id)->update(['status' => 'archived']);
    });

    expectStoreDocumentVersionValidationError(
        fn () => storeDocumentVersionAtRoot(
            storeDocumentVersionActor(),
            $document,
            StoreDocumentFixture::pdfUpload(),
        ),
        'document_id',
    );

    expect($updated)->toBeTrue()
        ->and(DocumentVersion::query()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('annule la version et supprime le fichier quand l insertion échoue', function (): void {
    $actor = storeDocumentVersionActor();
    $document = storeDocumentVersionTarget();
    DocumentVersion::factory()->forDocument($document)->create();

    $initial = new RuntimeException('échec insertion version');
    DocumentVersion::creating(static function () use ($initial): void {
        throw $initial;
    });

    try {
        $thrown = null;

        try {
            storeDocumentVersionAtRoot(
                $actor,
                $document,
                StoreDocumentFixture::pdfUpload(),
            );
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBe($initial);
    } finally {
        DocumentVersion::flushEventListeners();
    }

    expect(DocumentVersion::query()->where('document_id', $document->id)->count())->toBe(1)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('compense une collision de numéro de version', function (): void {
    $actor = storeDocumentVersionActor();
    $document = storeDocumentVersionTarget();
    DocumentVersion::factory()->forDocument($document)->create();

    $collisionInserted = false;

    DocumentVersion::creating(function () use ($document, &$collisionInserted): void {
        if ($collisionInserted) {
            return;
        }

        $collisionInserted = true;

        DB::table('document_versions')->insert([
            'document_id' => $document->id,
            'original_name' => 'collision.pdf',
            'version_number' => 2,
            'storage_operation_id' => (string) Str::uuid(),
            'storage_name' => 'collision.pdf',
            'storage_path' => 'collision/collision.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1,
            'checksum_sha256' => hash('sha256', 'collision'),
            'uploaded_by_user_id' => null,
            'issued_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        $thrown = null;

        try {
            storeDocumentVersionAtRoot(
                $actor,
                $document,
                StoreDocumentFixture::pdfUpload(),
            );
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBeInstanceOf(QueryException::class);
    } finally {
        DocumentVersion::flushEventListeners();
    }

    expect($collisionInserted)->toBeTrue()
        ->and(DocumentVersion::query()->where('document_id', $document->id)->count())->toBe(1)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('préserve l exception initiale quand la suppression du fichier échoue', function (): void {
    $content = StoreDocumentFixture::pdfBytes();
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andReturnUsing(
        static fn (string $directory, UploadedFile $file, string $name): string => $directory.'/'.$name,
    );
    $disk->shouldReceive('exists')->once()->andReturnTrue();
    $disk->shouldReceive('size')->once()->andReturn(strlen($content));
    $disk->shouldReceive('checksum')->once()->andReturn(hash('sha256', $content));
    $disk->shouldReceive('delete')->once()->andThrow(new RuntimeException('échec suppression'));
    Storage::set('documents', $disk);

    $document = storeDocumentVersionTarget();
    $initial = new RuntimeException('échec insertion version');
    DocumentVersion::creating(static function () use ($initial): void {
        throw $initial;
    });

    try {
        $thrown = null;

        try {
            storeDocumentVersionAtRoot(
                storeDocumentVersionActor(),
                $document,
                StoreDocumentFixture::pdfUpload(),
            );
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBe($initial);
    } finally {
        DocumentVersion::flushEventListeners();
    }
});

it('supprime le fichier quand beginTransaction échoue', function (): void {
    $initial = new RuntimeException('échec begin');
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('beginTransaction')->once()->andThrow($initial);
    $actor = storeDocumentVersionActor();
    $document = storeDocumentVersionTarget();

    $thrown = null;

    try {
        RootTransactionDatabaseManager::withRootTransaction(fn () => app(StoreDocumentVersion::class)->handle(
            $actor,
            $document,
            StoreDocumentFixture::pdfUpload(),
        ), $connection);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBe($initial)
        ->and(DocumentVersion::query()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('conserve ou supprime le fichier selon la présence constatée après un commit échoué', function (?bool $presence, bool $kept): void {
    $initial = new RuntimeException('échec commit');
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('beginTransaction')->once();
    $connection->shouldReceive('commit')->once()->andThrow($initial);
    $connection->shouldReceive('transactionLevel')->once()->andReturn(1);
    $connection->shouldReceive('rollBack')->once();
    $actor = storeDocumentVersionActor();
    $document = storeDocumentVersionTarget();

    $fakePresence = new StoreDocumentFakePresence($presence);
    app()->instance(DocumentVersionPresence::class, $fakePresence);

    $action = app(StoreDocumentVersion::class);
    $thrown = null;

    try {
        RootTransactionDatabaseManager::withRootTransaction(fn () => $action->handle(
            $actor,
            $document,
            StoreDocumentFixture::pdfUpload(),
        ), $connection);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBe($initial)
        ->and($fakePresence->calls)->toBe(1)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount($kept ? 1 : 0);
})->with([
    'version présente' => [true, true],
    'version absente' => [false, false],
    'vérification impossible' => [null, true],
]);

it('traite un rollback échoué comme ambigu et conserve le fichier', function (): void {
    $initial = new RuntimeException('échec insertion version');
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('beginTransaction')->once();
    $connection->shouldReceive('transactionLevel')->once()->andReturn(1);
    $connection->shouldReceive('rollBack')->once()->andThrow(new RuntimeException('échec rollback'));
    $actor = storeDocumentVersionActor();
    $document = storeDocumentVersionTarget();

    $fakePresence = new StoreDocumentFakePresence(true);
    app()->instance(DocumentVersionPresence::class, $fakePresence);

    DocumentVersion::creating(static function () use ($initial): void {
        throw $initial;
    });

    $action = app(StoreDocumentVersion::class);
    $thrown = null;

    try {
        RootTransactionDatabaseManager::withRootTransaction(fn () => $action->handle(
            $actor,
            $document,
            StoreDocumentFixture::pdfUpload(),
        ), $connection);
    } catch (Throwable $exception) {
        $thrown = $exception;
    } finally {
        DocumentVersion::flushEventListeners();
    }

    expect($thrown)->toBe($initial)
        ->and($fakePresence->calls)->toBe(1)
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
});

it('refuse une transaction englobante avant tout stockage', function (): void {
    $actor = storeDocumentVersionActor();
    $document = storeDocumentVersionTarget();

    DB::beginTransaction();

    try {
        expect(fn () => app(StoreDocumentVersion::class)->handle(
            $actor,
            $document,
            StoreDocumentFixture::pdfUpload(),
        ))->toThrow(LogicException::class);

        expect(DB::transactionLevel())->toBe(2)
            ->and(DocumentVersion::query()->count())->toBe(0)
            ->and(Storage::disk('documents')->allFiles())->toBe([]);

        // The caller keeps control of its enclosing transaction.
        DocumentVersion::factory()->forDocument($document)->create();
    } finally {
        DB::rollBack();
    }

    expect(DB::transactionLevel())->toBe(1);
});
