<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function chan102DocumentSchemaClient(): int
{
    return DB::table('clients')->insertGetId([
        'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
        'type' => 'company',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function chan102DocumentSchemaDocument(int $clientId, ?int $userId = null, array $overrides = []): int
{
    return DB::table('documents')->insertGetId(array_merge([
        'client_id' => $clientId,
        'original_name' => 'plan.pdf',
        'title' => 'Plan de coffrage',
        'description' => null,
        'type' => 'plan',
        'mime_type' => 'application/pdf',
        'status' => 'draft',
        'created_by_user_id' => $userId,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function chan102DocumentSchemaVersion(int $documentId, int $versionNumber = 1, ?int $userId = null, array $overrides = []): int
{
    return DB::table('document_versions')->insertGetId(array_merge([
        'document_id' => $documentId,
        'original_name' => 'plan.pdf',
        'version_number' => $versionNumber,
        'storage_name' => '1-'.str_repeat('a', 16).'.pdf',
        'storage_path' => $documentId.'/1-'.str_repeat('a', 16).'.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024,
        'checksum_sha256' => hash('sha256', 'contenu du document'),
        'storage_operation_id' => (string) Str::uuid(),
        'uploaded_by_user_id' => $userId,
        'issued_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

test('les tables documentaires exposent les colonnes attendues', function (): void {
    expect(Schema::hasTable('documents'))->toBeTrue()
        ->and(Schema::hasTable('document_versions'))->toBeTrue()
        ->and(Schema::hasColumns('documents', [
            'id',
            'client_id',
            'category_id',
            'original_name',
            'title',
            'description',
            'type',
            'mime_type',
            'status',
            'created_by_user_id',
            'created_at',
            'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('document_versions', [
            'id',
            'document_id',
            'original_name',
            'version_number',
            'storage_name',
            'storage_path',
            'mime_type',
            'size_bytes',
            'checksum_sha256',
            'storage_operation_id',
            'uploaded_by_user_id',
            'issued_at',
            'created_at',
            'updated_at',
        ]))->toBeTrue();
});

test('la colonne original_name des versions est obligatoire', function (): void {
    $columns = collect(Schema::getColumns('document_versions'))->keyBy('name');

    expect($columns['original_name']['type_name'])->toBe('varchar')
        ->and($columns['original_name']['nullable'])->toBeFalse()
        ->and($columns['original_name']['default'])->toBeNull();
});

test('refuse une version sans nom original', function (): void {
    $clientId = chan102DocumentSchemaClient();
    $documentId = chan102DocumentSchemaDocument($clientId);

    expect(fn () => DB::table('document_versions')->insert([
        'document_id' => $documentId,
        'version_number' => 1,
        'storage_name' => '1-'.str_repeat('a', 16).'.pdf',
        'storage_path' => $documentId.'/1-'.str_repeat('a', 16).'.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024,
        'checksum_sha256' => hash('sha256', 'contenu du document'),
        'storage_operation_id' => (string) Str::uuid(),
        'uploaded_by_user_id' => null,
        'issued_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('aucune colonne de version courante n est matérialisée', function (): void {
    expect(Schema::hasColumn('documents', 'current_version_id'))->toBeFalse()
        ->and(Schema::hasColumn('documents', 'is_current'))->toBeFalse()
        ->and(Schema::hasColumn('document_versions', 'current_version_id'))->toBeFalse()
        ->and(Schema::hasColumn('document_versions', 'is_current'))->toBeFalse();
});

test('les index et contraintes uniques attendus sont déclarés', function (): void {
    $documentIndexes = collect(Schema::getIndexes('documents'))->keyBy('name');
    $versionIndexes = collect(Schema::getIndexes('document_versions'))->keyBy('name');

    expect($documentIndexes->keys()->all())->toContain(
        'documents_client_id_status_index',
        'documents_category_id_index',
        'documents_type_index',
        'documents_status_index',
        'documents_created_by_user_id_index',
    );

    expect($versionIndexes->keys()->all())->toContain(
        'document_versions_document_version_unique',
        'document_versions_storage_operation_id_unique',
        'document_versions_uploaded_by_user_id_index',
    );

    expect($documentIndexes['documents_client_id_status_index']['columns'])
        ->toBe(['client_id', 'status'])
        ->and($documentIndexes['documents_client_id_status_index']['unique'])->toBeFalse()
        ->and($versionIndexes['document_versions_document_version_unique']['columns'])
        ->toBe(['document_id', 'version_number'])
        ->and($versionIndexes['document_versions_document_version_unique']['unique'])->toBeTrue()
        ->and($versionIndexes['document_versions_storage_operation_id_unique']['columns'])
        ->toBe(['storage_operation_id'])
        ->and($versionIndexes['document_versions_storage_operation_id_unique']['unique'])->toBeTrue();
});

test('refuse deux versions portant le même numéro pour un document', function (): void {
    $clientId = chan102DocumentSchemaClient();
    $documentId = chan102DocumentSchemaDocument($clientId);

    chan102DocumentSchemaVersion($documentId, 1);
    chan102DocumentSchemaVersion($documentId, 2);

    expect(fn () => chan102DocumentSchemaVersion($documentId, 1))
        ->toThrow(QueryException::class);

    expect(DB::table('document_versions')->where('document_id', $documentId)->count())
        ->toBe(2);
});

test('refuse deux versions portant le même identifiant d opération de stockage', function (): void {
    $clientId = chan102DocumentSchemaClient();
    $documentId = chan102DocumentSchemaDocument($clientId);
    $storageOperationId = (string) Str::uuid();

    chan102DocumentSchemaVersion($documentId, 1, null, [
        'storage_operation_id' => $storageOperationId,
    ]);

    expect(fn () => chan102DocumentSchemaVersion($documentId, 2, null, [
        'storage_operation_id' => $storageOperationId,
    ]))->toThrow(QueryException::class);

    expect(DB::table('document_versions')->where('document_id', $documentId)->count())
        ->toBe(1);
});

test('interdit la suppression physique d un client référencé par un document', function (): void {
    $clientId = chan102DocumentSchemaClient();
    $documentId = chan102DocumentSchemaDocument($clientId);

    expect(fn () => DB::table('clients')->where('id', $clientId)->delete())
        ->toThrow(QueryException::class);

    expect(DB::table('documents')->where('id', $documentId)->exists())->toBeTrue();
});

test('interdit la suppression physique d un document référencé par une version', function (): void {
    $clientId = chan102DocumentSchemaClient();
    $documentId = chan102DocumentSchemaDocument($clientId);
    $versionId = chan102DocumentSchemaVersion($documentId);

    expect(fn () => DB::table('documents')->where('id', $documentId)->delete())
        ->toThrow(QueryException::class);

    expect(DB::table('document_versions')->where('id', $versionId)->exists())->toBeTrue();
});

test('conserve le document et la version après suppression de leurs utilisateurs', function (): void {
    $user = User::factory()->create();
    $clientId = chan102DocumentSchemaClient();
    $documentId = chan102DocumentSchemaDocument($clientId, $user->id);
    $versionId = chan102DocumentSchemaVersion($documentId, 1, $user->id);

    $user->delete();

    expect(DB::table('documents')->where('id', $documentId)->value('created_by_user_id'))
        ->toBeNull()
        ->and(DB::table('document_versions')->where('id', $versionId)->value('uploaded_by_user_id'))
        ->toBeNull()
        ->and(DB::table('documents')->where('id', $documentId)->exists())->toBeTrue()
        ->and(DB::table('document_versions')->where('id', $versionId)->exists())->toBeTrue();
});
