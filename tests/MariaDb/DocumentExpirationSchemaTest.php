<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Data\DocumentExpirationFilter;
use App\Domains\Documents\Data\DocumentListCriteria;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentListReader;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * @return array<string, object>
 */
function chan102ExpirationMariaDbColumns(string $table): array
{
    $columns = DB::select(
        'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT '
        .'FROM information_schema.COLUMNS '
        .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table],
    );

    return collect($columns)->keyBy(static fn (object $column): string => $column->COLUMN_NAME)->all();
}

it('déclare expires_at en DATE NULL sur document_versions uniquement', function (): void {
    $versions = chan102ExpirationMariaDbColumns('document_versions');
    $documents = chan102ExpirationMariaDbColumns('documents');

    expect(Schema::hasColumn('document_versions', 'expires_at'))->toBeTrue()
        ->and($versions['expires_at']->COLUMN_TYPE)->toBe('date')
        ->and($versions['expires_at']->DATA_TYPE)->toBe('date')
        ->and($versions['expires_at']->IS_NULLABLE)->toBe('YES')
        ->and($versions['expires_at']->COLUMN_DEFAULT)->toBeIn([null, 'NULL'])
        ->and($documents)->not->toHaveKey('expires_at');
});

it('conserve les versions sans date et accepte une date civile sur MariaDB', function (): void {
    $clientId = DB::table('clients')->insertGetId([
        'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
        'type' => 'company',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $documentId = DB::table('documents')->insertGetId([
        'client_id' => $clientId,
        'category_id' => null,
        'original_name' => 'historique.pdf',
        'title' => 'Document historique',
        'description' => null,
        'type' => 'plan',
        'mime_type' => 'application/pdf',
        'status' => 'draft',
        'created_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $versionIds = [];

    foreach ([null, '2027-01-15'] as $expiresAt) {
        $versionIds[] = DB::table('document_versions')->insertGetId([
            'document_id' => $documentId,
            'original_name' => 'historique.pdf',
            'version_number' => count($versionIds) + 1,
            'storage_name' => '1-'.Str::random(32).'.pdf',
            'storage_path' => $documentId.'/1-'.Str::random(32).'.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1024,
            'checksum_sha256' => hash('sha256', 'document'),
            'storage_operation_id' => (string) Str::uuid(),
            'uploaded_by_user_id' => null,
            'issued_at' => now(),
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $legacy = DocumentVersion::query()->findOrFail($versionIds[0]);
    $expiring = DocumentVersion::query()->findOrFail($versionIds[1]);

    expect($legacy->expires_at)->toBeNull()
        ->and($expiring->expires_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($expiring->expires_at?->toDateString())->toBe('2027-01-15');
});

it('filtre les échéances de la dernière version en SQL sur MariaDB', function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'UTC'));

    try {
        $actor = User::factory()->create();
        $actor->assignRole('DIR');
        $client = Client::factory()->create();

        $valid = Document::factory()->forClient($client->id)->create(['title' => 'Valide']);
        DocumentVersion::factory()->forDocument($valid)->create(['version_number' => 1, 'expires_at' => '2026-01-01']);
        DocumentVersion::factory()->forDocument($valid)->create(['version_number' => 2, 'expires_at' => '2027-02-01']);

        $expired = Document::factory()->forClient($client->id)->create([
            'title' => 'Expiré',
            'status' => 'archived',
        ]);
        DocumentVersion::factory()->forDocument($expired)->create(['version_number' => 1, 'expires_at' => '2026-12-15']);

        $withoutExpiration = Document::factory()->forClient($client->id)->create(['title' => 'Sans échéance']);

        $reader = app(DocumentListReader::class);
        $readIds = static fn (DocumentExpirationFilter $filter): array => collect(
            $reader->read($actor, new DocumentListCriteria(
                clientId: $client->id,
                expirationFilter: $filter,
            ))->items(),
        )->pluck('id')->all();

        expect($readIds(DocumentExpirationFilter::Valid))->toBe([$valid->id])
            ->and($readIds(DocumentExpirationFilter::Expired))->toBe([$expired->id])
            ->and($readIds(DocumentExpirationFilter::WithoutExpiration))->toBe([$withoutExpiration->id]);
    } finally {
        Carbon::setTestNow();
    }
});
