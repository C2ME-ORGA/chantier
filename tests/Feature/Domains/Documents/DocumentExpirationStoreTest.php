<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Actions\StoreDocument;
use App\Domains\Documents\Actions\StoreDocumentVersion;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Domains\Documents\Support\RootTransactionDatabaseManager;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

beforeEach(function (): void {
    Storage::fake('documents');
    $this->seed(RbacCatalogSeeder::class);
});

function chan102ExpirationActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    return $actor;
}

function chan102ExpirationCategory(): DocumentCategory
{
    return DocumentCategory::query()->firstOrCreate(
        ['code' => 'contrat'],
        [
            'name' => 'Contrat',
            'description' => null,
            'is_active' => true,
            'sort_order' => 0,
        ],
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function chan102ExpirationCreate(User $actor, Client $client, array $overrides = []): Document
{
    return RootTransactionDatabaseManager::withRootTransaction(
        fn (): Document => app(StoreDocument::class)->handle(
            $actor,
            $client->id,
            StoreDocumentFixture::pdfUpload(),
            array_merge([
                'title' => 'Contrat de travaux',
                'category_id' => chan102ExpirationCategory()->id,
                'description' => null,
                'issued_at' => '2026-12-01',
                'expires_at' => null,
            ], $overrides),
        ),
    );
}

function chan102ExpirationAddVersion(
    User $actor,
    Document|int $document,
    ?string $expiresAt,
): DocumentVersion {
    return RootTransactionDatabaseManager::withRootTransaction(
        fn (): DocumentVersion => app(StoreDocumentVersion::class)->handle(
            $actor,
            $document,
            StoreDocumentFixture::pdfUpload('version.pdf'),
            null,
            $expiresAt,
        ),
    );
}

it('déclare expires_at comme date nullable sur les versions uniquement', function (): void {
    $columns = collect(Schema::getColumns('document_versions'))->keyBy('name');

    expect(Schema::hasColumn('document_versions', 'expires_at'))->toBeTrue()
        ->and($columns['expires_at']['type_name'])->toBe('date')
        ->and($columns['expires_at']['nullable'])->toBeTrue()
        ->and(Schema::hasColumn('documents', 'expires_at'))->toBeFalse();

    $version = DocumentVersion::factory()->create(['expires_at' => '2027-01-15']);
    $legacy = DocumentVersion::factory()->create(['expires_at' => null]);

    expect($version->fresh()?->expires_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($version->fresh()?->expires_at?->toDateString())->toBe('2027-01-15')
        ->and($legacy->fresh()?->expires_at)->toBeNull()
        ->and(DB::table('document_versions')->where('id', $legacy->id)->exists())->toBeTrue();
});

it('applique et rétablit la migration additive', function (): void {
    $migration = require database_path('migrations/2026_12_16_100300_add_expires_at_to_document_versions.php');

    $migration->down();

    expect(Schema::hasColumn('document_versions', 'expires_at'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn('document_versions', 'expires_at'))->toBeTrue();
});

it('enregistre une date d expiration sur la version initiale', function (): void {
    $actor = chan102ExpirationActor();
    $client = Client::factory()->create();

    $document = chan102ExpirationCreate($actor, $client, [
        'expires_at' => '2027-01-15',
    ]);
    $version = $document->versions()->sole();

    expect($version->version_number)->toBe(1)
        ->and($version->expires_at?->toDateString())->toBe('2027-01-15');
});

it('laisse la date d expiration nulle quand elle est absente ou vide', function (): void {
    $actor = chan102ExpirationActor();
    $client = Client::factory()->create();

    foreach ([null, '   '] as $value) {
        $document = chan102ExpirationCreate($actor, $client, ['expires_at' => $value]);

        expect($document->versions()->sole()->expires_at)->toBeNull();
    }
});

it('valide et conserve au format DATE les affectations directes du modèle', function (): void {
    $version = DocumentVersion::factory()
        ->forDocument(Document::factory()->create())
        ->create(['expires_at' => null]);

    $version->expires_at = '';
    $version->save();

    expect(DB::table('document_versions')->where('id', $version->id)->value('expires_at'))->toBeNull();

    $version->expires_at = '2027-01-15';
    $version->save();

    expect($version->fresh()?->expires_at?->toDateString())->toBe('2027-01-15')
        ->and(DB::table('document_versions')->where('id', $version->id)->value('expires_at'))->toBe('2027-01-15');

    $version->expires_at = null;
    $version->save();

    expect($version->fresh()?->expires_at)->toBeNull();
});

it('refuse une date invalide lors d une affectation directe au modèle', function (string $invalid): void {
    $version = DocumentVersion::factory()
        ->forDocument(Document::factory()->create())
        ->create(['expires_at' => '2027-01-10']);

    try {
        $version->expires_at = $invalid;
        $this->fail('ValidationException attendue.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('expires_at');
    }

    expect($version->fresh()?->expires_at?->toDateString())->toBe('2027-01-10');
})->with([
    'date impossible' => '2026-02-30',
    'format non ISO' => '31/12/2026',
    'chaîne libre' => 'demain',
    'date non zéro-paddée' => '2026-2-3',
]);

it('accepte une expiration antérieure à la date d émission sans contrainte artificielle', function (): void {
    $actor = chan102ExpirationActor();
    $client = Client::factory()->create();

    $document = chan102ExpirationCreate($actor, $client, [
        'issued_at' => '2027-02-01',
        'expires_at' => '2026-01-01',
    ]);

    expect($document->versions()->sole()->issued_at?->toDateString())->toBe('2027-02-01')
        ->and($document->versions()->sole()->expires_at?->toDateString())->toBe('2026-01-01');
});

it('rejette une date d expiration invalide avant tout stockage physique', function (string $invalid): void {
    $actor = chan102ExpirationActor();
    $client = Client::factory()->create();

    try {
        chan102ExpirationCreate($actor, $client, ['expires_at' => $invalid]);
        $this->fail('ValidationException attendue.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('expires_at');
    }

    expect(Storage::disk('documents')->allFiles())->toBe([])
        ->and(Document::query()->count())->toBe(0)
        ->and(DocumentVersion::query()->count())->toBe(0);
})->with(['date impossible' => '2026-02-30', 'format invalide' => '31/12/2026', 'texte libre' => 'demain']);

it('ajoute une nouvelle version avec sa propre expiration sans modifier l ancienne', function (): void {
    $actor = chan102ExpirationActor();
    $client = Client::factory()->create();
    $document = chan102ExpirationCreate($actor, $client, ['expires_at' => '2027-01-10']);
    $initial = $document->versions()->sole();

    $next = chan102ExpirationAddVersion($actor, $document->id, '2027-02-20');

    expect($next->version_number)->toBe(2)
        ->and($next->expires_at?->toDateString())->toBe('2027-02-20')
        ->and($initial->fresh()?->expires_at?->toDateString())->toBe('2027-01-10');
});

it('rejette une date invalide lors du remplacement avant stockage et sans nouvelle version', function (): void {
    $actor = chan102ExpirationActor();
    $client = Client::factory()->create();
    $document = chan102ExpirationCreate($actor, $client, ['expires_at' => '2027-01-10']);

    try {
        chan102ExpirationAddVersion($actor, $document, '2026-02-30');
        $this->fail('ValidationException attendue.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('expires_at');
    }

    expect($document->versions()->count())->toBe(1)
        ->and($document->versions()->sole()->expires_at?->toDateString())->toBe('2027-01-10')
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
});
