<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Actions\StoreDocument;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentVersionPresence;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

function storeDocumentAuthorizedActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    return $actor;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function storeDocumentData(array $overrides = []): array
{
    return array_merge([
        'title' => 'Contrat de travaux',
        'category_id' => storeDocumentCategory()->getKey(),
        'description' => null,
        'issued_at' => null,
    ], $overrides);
}

function storeDocumentCategory(string $code = 'contrat', string $name = 'Contrat', bool $active = true): DocumentCategory
{
    return DocumentCategory::query()->firstOrCreate(
        ['code' => $code],
        [
            'name' => $name,
            'description' => null,
            'is_active' => $active,
            'sort_order' => 0,
        ],
    );
}

function expectStoreDocumentValidationError(callable $callback, string $field): void
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);

        return;
    }

    throw new RuntimeException(sprintf('ValidationException attendue sur le champ « %s ».', $field));
}

/**
 * Simulates a root application transaction while keeping the RefreshDatabase
 * wrapper intact for cleanup. Eloquent keeps its real connection resolver, so
 * inserts still run in the test transaction.
 *
 * The Action's transaction-control failures are simulated here; they do not
 * reproduce MariaDB commit or rollback behavior.
 *
 * Fixtures that trigger DB::transaction() indirectly (Client factories) must be
 * created before this helper swaps the manager.
 *
 * @param  callable(): mixed  $callback
 */
function withRootDocumentTransaction(callable $callback, ?Connection $connection = null): mixed
{
    $originalManager = DB::getFacadeRoot();
    $manager = new RootTransactionDatabaseManager($originalManager, $connection);
    DB::swap($manager);

    try {
        return $callback();
    } finally {
        DB::swap($originalManager);
    }
}

/**
 * @param  array<string, mixed>  $data
 */
function storeDocumentAtRoot(User $actor, int $clientId, UploadedFile $file, array $data): Document
{
    return withRootDocumentTransaction(
        fn (): Document => app(StoreDocument::class)->handle($actor, $clientId, $file, $data),
    );
}

it('crée le document et sa première version avec les métadonnées du fichier', function (): void {
    $actor = storeDocumentAuthorizedActor();
    $client = Client::factory()->create();

    $document = storeDocumentAtRoot(
        $actor,
        $client->id,
        StoreDocumentFixture::pdfUpload('Contrat signé.pdf'),
        storeDocumentData([
            'title' => '  Contrat de travaux  ',
            'description' => '  Description  ',
            'issued_at' => '2026-12-12',
        ]),
    );

    $version = $document->versions()->sole();
    $pdfBytes = StoreDocumentFixture::pdfBytes();

    expect($document->client_id)->toBe($client->id)
        ->and($document->original_name)->toBe('Contrat signé.pdf')
        ->and($document->title)->toBe('Contrat de travaux')
        ->and($document->description)->toBe('Description')
        ->and($document->category_id)->toBe(storeDocumentCategory()->getKey())
        ->and($document->type)->toBe('contrat')
        ->and($document->category?->name)->toBe('Contrat')
        ->and($document->mime_type)->toBe('application/pdf')
        ->and($document->status)->toBe('draft')
        ->and($document->created_by_user_id)->toBe($actor->id)
        ->and($version->document_id)->toBe($document->id)
        ->and($version->version_number)->toBe(1)
        ->and($version->original_name)->toBe('Contrat signé.pdf')
        ->and($version->mime_type)->toBe('application/pdf')
        ->and($version->uploaded_by_user_id)->toBe($actor->id)
        ->and($version->issued_at?->toDateString())->toBe('2026-12-12')
        ->and($version->storage_operation_id)->toMatch('/^[0-9a-f-]{36}$/')
        ->and($version->storage_name)->toMatch('/^[a-f0-9]{32}\.pdf$/')
        ->and($version->storage_path)->toBe($version->storage_operation_id.'/'.$version->storage_name)
        ->and($version->size_bytes)->toBe(strlen($pdfBytes))
        ->and($version->checksum_sha256)->toBe(hash('sha256', $pdfBytes))
        ->and(Storage::disk('documents')->exists($version->storage_path))->toBeTrue();
});

it('refuse un acteur sans permission sans stocker de fichier', function (): void {
    $actor = User::factory()->create();
    $client = Client::factory()->create();

    expect(fn () => storeDocumentAtRoot(
        $actor,
        $client->id,
        StoreDocumentFixture::pdfUpload(),
        storeDocumentData(),
    ))->toThrow(AuthorizationException::class);

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

it('refuse un client inexistant sans stocker de fichier', function (): void {
    expectStoreDocumentValidationError(
        fn () => storeDocumentAtRoot(
            storeDocumentAuthorizedActor(),
            999999,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(),
        ),
        'client_id',
    );

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

it('refuse un client archivé sans stocker de fichier', function (): void {
    $client = Client::factory()->create();
    $client->archive();

    expectStoreDocumentValidationError(
        fn () => storeDocumentAtRoot(
            storeDocumentAuthorizedActor(),
            $client->id,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(),
        ),
        'client_id',
    );

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

it('refuse un client fusionné sans stocker de fichier', function (): void {
    $source = Client::factory()->create();
    $target = Client::factory()->create();
    $source->markMergedInto($target, now());

    expectStoreDocumentValidationError(
        fn () => storeDocumentAtRoot(
            storeDocumentAuthorizedActor(),
            $source->id,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(),
        ),
        'client_id',
    );

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

it('revalide le client sous verrou après le stockage et compense le fichier', function (): void {
    $actor = storeDocumentAuthorizedActor();
    $client = Client::factory()->create();
    $content = StoreDocumentFixture::pdfBytes();

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andReturnUsing(
        function (string $directory, UploadedFile $file, string $name) use ($client): string {
            $client->archive();

            return $directory.'/'.$name;
        },
    );
    $disk->shouldReceive('exists')->once()->andReturnTrue();
    $disk->shouldReceive('size')->once()->andReturn(strlen($content));
    $disk->shouldReceive('checksum')->once()->andReturn(hash('sha256', $content));
    $disk->shouldReceive('delete')->once()->andReturnTrue();
    Storage::set('documents', $disk);

    expectStoreDocumentValidationError(
        fn () => storeDocumentAtRoot(
            $actor,
            $client->id,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(),
        ),
        'client_id',
    );

    expect(Document::query()->count())->toBe(0)
        ->and($client->fresh()->archived_at)->not->toBeNull();
});

it('refuse une catégorie désactivée sans stocker de fichier', function (): void {
    $category = storeDocumentCategory('inactive', 'Inactive', false);

    expectStoreDocumentValidationError(
        fn () => storeDocumentAtRoot(
            storeDocumentAuthorizedActor(),
            Client::factory()->create()->id,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(['category_id' => $category->id]),
        ),
        'category_id',
    );

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

it('revalide la catégorie sous verrou après le stockage et compense le fichier', function (): void {
    $actor = storeDocumentAuthorizedActor();
    $client = Client::factory()->create();
    $category = storeDocumentCategory('contrat', 'Contrat', true);
    $content = StoreDocumentFixture::pdfBytes();

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andReturnUsing(
        function (string $directory, UploadedFile $file, string $name) use ($category): string {
            $category->update(['is_active' => false]);

            return $directory.'/'.$name;
        },
    );
    $disk->shouldReceive('exists')->once()->andReturnTrue();
    $disk->shouldReceive('size')->once()->andReturn(strlen($content));
    $disk->shouldReceive('checksum')->once()->andReturn(hash('sha256', $content));
    $disk->shouldReceive('delete')->once()->andReturnTrue();
    Storage::set('documents', $disk);

    expectStoreDocumentValidationError(
        fn () => storeDocumentAtRoot(
            $actor,
            $client->id,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(['category_id' => $category->id]),
        ),
        'category_id',
    );

    expect(Document::query()->count())->toBe(0)
        ->and($category->fresh()->is_active)->toBeFalse();
});

it('écrit le code de la catégorie dans type et laisse category_id nullable pour la transition', function (): void {
    $actor = storeDocumentAuthorizedActor();
    $category = storeDocumentCategory('suivi_chantier', 'Suivi de chantier', true);

    $document = storeDocumentAtRoot(
        $actor,
        Client::factory()->create()->id,
        StoreDocumentFixture::pdfUpload(),
        storeDocumentData([
            'category_id' => $category->id,
            'title' => 'Compte rendu',
        ]),
    );

    expect($document->category_id)->toBe($category->id)
        ->and($document->type)->toBe('suivi_chantier')
        ->and($document->category?->name)->toBe('Suivi de chantier');
});

it('refuse un titre absent sans le remplacer par le nom du fichier', function (): void {
    $data = storeDocumentData();
    unset($data['title']);

    expectStoreDocumentValidationError(
        fn () => storeDocumentAtRoot(
            storeDocumentAuthorizedActor(),
            Client::factory()->create()->id,
            StoreDocumentFixture::pdfUpload('contrat.pdf'),
            $data,
        ),
        'title',
    );

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

it('refuse des métadonnées invalides sans stocker de fichier', function (array $overrides, string $field): void {
    expectStoreDocumentValidationError(
        fn () => storeDocumentAtRoot(
            storeDocumentAuthorizedActor(),
            Client::factory()->create()->id,
            StoreDocumentFixture::pdfUpload(),
            array_merge(storeDocumentData(), $overrides),
        ),
        $field,
    );

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0);
})->with([
    'titre null' => [['title' => null], 'title'],
    'titre vide' => [['title' => '   '], 'title'],
    'titre trop long' => [['title' => str_repeat('a', 256)], 'title'],
    'catégorie absente' => [['category_id' => null], 'category_id'],
    'catégorie invalide' => [['category_id' => 'abc'], 'category_id'],
    'catégorie inexistante' => [['category_id' => 999999], 'category_id'],
    'type libre refusé' => [['type' => 'contrat'], 'type'],
    'description non textuelle' => [['description' => ['x']], 'description'],
    'date invalide' => [['issued_at' => 'pas-une-date'], 'issued_at'],
    'date de type invalide' => [['issued_at' => 123], 'issued_at'],
]);

it('normalise une description et une date vides en null', function (): void {
    $document = storeDocumentAtRoot(
        storeDocumentAuthorizedActor(),
        Client::factory()->create()->id,
        StoreDocumentFixture::pdfUpload(),
        storeDocumentData([
            'description' => '   ',
            'issued_at' => '   ',
        ]),
    );

    expect($document->description)->toBeNull()
        ->and($document->versions()->sole()->issued_at)->toBeNull();
});

it('accepte une date fournie comme objet', function (): void {
    $document = storeDocumentAtRoot(
        storeDocumentAuthorizedActor(),
        Client::factory()->create()->id,
        StoreDocumentFixture::pdfUpload(),
        storeDocumentData([
            'issued_at' => new DateTimeImmutable('2026-12-12 10:00:00'),
        ]),
    );

    expect($document->versions()->sole()->issued_at?->toDateString())->toBe('2026-12-12');
});

it('refuse un fichier invalide sans créer de document', function (): void {
    $upload = UploadedFile::fake()->createWithContent('contrat.pdf', 'pas un pdf');

    expect(fn () => storeDocumentAtRoot(
        storeDocumentAuthorizedActor(),
        Client::factory()->create()->id,
        $upload,
        storeDocumentData(),
    ))->toThrow(ValidationException::class);

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

it('annule le document et supprime le fichier quand la version échoue', function (): void {
    $initial = new RuntimeException('échec version');
    DocumentVersion::creating(static function () use ($initial): void {
        throw $initial;
    });

    try {
        $thrown = null;

        try {
            storeDocumentAtRoot(
                storeDocumentAuthorizedActor(),
                Client::factory()->create()->id,
                StoreDocumentFixture::pdfUpload(),
                storeDocumentData(),
            );
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBe($initial);
    } finally {
        DocumentVersion::flushEventListeners();
    }

    expect(Document::query()->count())->toBe(0)
        ->and(DocumentVersion::query()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('supprime le fichier quand la création du document échoue', function (): void {
    $initial = new RuntimeException('échec document');
    Document::creating(static function () use ($initial): void {
        throw $initial;
    });

    try {
        $thrown = null;

        try {
            storeDocumentAtRoot(
                storeDocumentAuthorizedActor(),
                Client::factory()->create()->id,
                StoreDocumentFixture::pdfUpload(),
                storeDocumentData(),
            );
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBe($initial);
    } finally {
        Document::flushEventListeners();
    }

    expect(Document::query()->count())->toBe(0)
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

    $initial = new RuntimeException('échec version');
    DocumentVersion::creating(static function () use ($initial): void {
        throw $initial;
    });

    try {
        $thrown = null;

        try {
            storeDocumentAtRoot(
                storeDocumentAuthorizedActor(),
                Client::factory()->create()->id,
                StoreDocumentFixture::pdfUpload(),
                storeDocumentData(),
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
    $actor = storeDocumentAuthorizedActor();
    $clientId = Client::factory()->create()->id;

    $thrown = null;

    try {
        withRootDocumentTransaction(fn () => app(StoreDocument::class)->handle(
            $actor,
            $clientId,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(),
        ), $connection);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBe($initial)
        ->and(Document::query()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('conserve ou supprime le fichier selon la présence constatée après un commit échoué', function (?bool $presence, bool $kept): void {
    $initial = new RuntimeException('échec commit');
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('beginTransaction')->once();
    $connection->shouldReceive('commit')->once()->andThrow($initial);
    $connection->shouldReceive('transactionLevel')->once()->andReturn(1);
    $connection->shouldReceive('rollBack')->once();
    $actor = storeDocumentAuthorizedActor();
    $clientId = Client::factory()->create()->id;

    $fakePresence = new StoreDocumentFakePresence($presence);
    app()->instance(DocumentVersionPresence::class, $fakePresence);

    $action = app(StoreDocument::class);
    $thrown = null;

    try {
        withRootDocumentTransaction(fn () => $action->handle(
            $actor,
            $clientId,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(),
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
    $initial = new RuntimeException('échec version');
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('beginTransaction')->once();
    $connection->shouldReceive('transactionLevel')->once()->andReturn(1);
    $connection->shouldReceive('rollBack')->once()->andThrow(new RuntimeException('échec rollback'));
    $actor = storeDocumentAuthorizedActor();
    $clientId = Client::factory()->create()->id;

    $fakePresence = new StoreDocumentFakePresence(true);
    app()->instance(DocumentVersionPresence::class, $fakePresence);

    DocumentVersion::creating(static function () use ($initial): void {
        throw $initial;
    });

    $action = app(StoreDocument::class);
    $thrown = null;

    try {
        withRootDocumentTransaction(fn () => $action->handle(
            $actor,
            $clientId,
            StoreDocumentFixture::pdfUpload(),
            storeDocumentData(),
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
    $actor = storeDocumentAuthorizedActor();
    $client = Client::factory()->create();
    $data = storeDocumentData();
    $file = StoreDocumentFixture::pdfUpload();

    DB::beginTransaction();

    try {
        expect(fn () => app(StoreDocument::class)->handle($actor, $client->id, $file, $data))
            ->toThrow(LogicException::class);

        expect(DB::transactionLevel())->toBe(2)
            ->and(Storage::disk('documents')->allFiles())->toBe([])
            ->and(Document::query()->count())->toBe(0);

        // The caller keeps control of its enclosing transaction.
        Client::factory()->create();
    } finally {
        DB::rollBack();
    }

    expect(DB::transactionLevel())->toBe(1);
});
