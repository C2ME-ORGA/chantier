<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @return array<string, object>
 */
function chan102DocumentMariaDbColumns(string $table): array
{
    $columns = DB::select(
        'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_MAXIMUM_LENGTH '
        .'FROM information_schema.COLUMNS '
        .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table],
    );

    return collect($columns)->keyBy(static fn (object $column): string => $column->COLUMN_NAME)->all();
}

function chan102DocumentMariaDbClient(): int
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
function chan102DocumentMariaDbDocument(int $clientId, ?int $userId = null, array $overrides = []): int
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
function chan102DocumentMariaDbVersion(int $documentId, int $versionNumber = 1, ?int $userId = null, array $overrides = []): int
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

test('le schéma documentaire expose les types attendus sur MariaDB', function (): void {
    $documents = chan102DocumentMariaDbColumns('documents');
    $versions = chan102DocumentMariaDbColumns('document_versions');

    expect(array_keys($documents))->toContain(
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
    )
        ->and($documents['client_id']->COLUMN_TYPE)->toContain('bigint')->toContain('unsigned')
        ->and($documents['category_id']->COLUMN_TYPE)->toContain('bigint')->toContain('unsigned')
        ->and($documents['category_id']->IS_NULLABLE)->toBe('YES')
        ->and($documents['original_name']->COLUMN_TYPE)->toBe('varchar(255)')
        ->and($documents['title']->COLUMN_TYPE)->toBe('varchar(255)')
        ->and($documents['description']->COLUMN_TYPE)->toBe('text')
        ->and($documents['type']->COLUMN_TYPE)->toBe('varchar(50)')
        ->and($documents['mime_type']->COLUMN_TYPE)->toBe('varchar(150)')
        ->and($documents['status']->COLUMN_TYPE)->toBe('varchar(20)')
        ->and($documents['created_by_user_id']->COLUMN_TYPE)->toContain('bigint')->toContain('unsigned')
        ->and($documents['created_by_user_id']->IS_NULLABLE)->toBe('YES')
        ->and($documents['description']->IS_NULLABLE)->toBe('YES');

    expect(array_keys($versions))->toContain(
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
    )
        ->and($versions['document_id']->COLUMN_TYPE)->toContain('bigint')->toContain('unsigned')
        ->and($versions['original_name']->COLUMN_TYPE)->toBe('varchar(255)')
        ->and($versions['original_name']->IS_NULLABLE)->toBe('NO')
        ->and($versions['original_name']->COLUMN_DEFAULT)->toBeNull()
        ->and($versions['version_number']->COLUMN_TYPE)->toContain('int')->toContain('unsigned')
        ->and($versions['storage_name']->COLUMN_TYPE)->toBe('varchar(255)')
        ->and($versions['storage_path']->COLUMN_TYPE)->toBe('varchar(500)')
        ->and($versions['mime_type']->COLUMN_TYPE)->toBe('varchar(150)')
        ->and($versions['size_bytes']->COLUMN_TYPE)->toContain('bigint')->toContain('unsigned')
        ->and($versions['checksum_sha256']->COLUMN_TYPE)->toBe('char(64)')
        // MariaDB 10.7+ utilise le type natif UUID ; MySQL et les versions antérieures utilisent char(36).
        ->and($versions['storage_operation_id']->COLUMN_TYPE)->toBeIn(['char(36)', 'uuid'])
        ->and($versions['uploaded_by_user_id']->COLUMN_TYPE)->toContain('bigint')->toContain('unsigned')
        ->and($versions['uploaded_by_user_id']->IS_NULLABLE)->toBe('YES')
        ->and($versions['issued_at']->DATA_TYPE)->toBe('timestamp')
        ->and($versions['issued_at']->IS_NULLABLE)->toBe('YES');
});

test('refuse une version sans nom original sur MariaDB', function (): void {
    $clientId = chan102DocumentMariaDbClient();
    $documentId = chan102DocumentMariaDbDocument($clientId);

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

test('les clés étrangères documentaires appliquent les règles de suppression attendues', function (): void {
    $rows = DB::select(
        'SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE '
        .'FROM information_schema.KEY_COLUMN_USAGE k '
        .'INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
        .'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME '
        .'WHERE k.TABLE_SCHEMA = DATABASE() '
        .'AND k.TABLE_NAME IN (?, ?) AND k.REFERENCED_TABLE_NAME IS NOT NULL',
        ['documents', 'document_versions'],
    );

    $foreignKeys = collect($rows)->mapWithKeys(static fn (object $row): array => [
        $row->TABLE_NAME.'.'.$row->COLUMN_NAME => [
            'table' => $row->REFERENCED_TABLE_NAME,
            'delete' => $row->DELETE_RULE,
        ],
    ])->all();

    expect($foreignKeys['documents.client_id']['table'])->toBe('clients')
        ->and($foreignKeys['documents.client_id']['delete'])->toBeIn(['RESTRICT', 'NO ACTION'])
        ->and($foreignKeys['documents.category_id']['table'])->toBe('document_categories')
        ->and($foreignKeys['documents.category_id']['delete'])->toBeIn(['RESTRICT', 'NO ACTION'])
        ->and($foreignKeys['documents.created_by_user_id']['table'])->toBe('users')
        ->and($foreignKeys['documents.created_by_user_id']['delete'])->toBe('SET NULL')
        ->and($foreignKeys['document_versions.document_id']['table'])->toBe('documents')
        ->and($foreignKeys['document_versions.document_id']['delete'])->toBeIn(['RESTRICT', 'NO ACTION'])
        ->and($foreignKeys['document_versions.uploaded_by_user_id']['table'])->toBe('users')
        ->and($foreignKeys['document_versions.uploaded_by_user_id']['delete'])->toBe('SET NULL');
});

test('les index documentaires attendus sont présents sur MariaDB', function (): void {
    $rows = DB::select(
        'SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX '
        .'FROM information_schema.STATISTICS '
        .'WHERE TABLE_SCHEMA = DATABASE() '
        .'AND ((TABLE_NAME = ? AND INDEX_NAME IN (?, ?, ?, ?, ?)) '
        .'OR (TABLE_NAME = ? AND INDEX_NAME IN (?, ?, ?))) '
        .'ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        [
            'documents',
            'documents_client_id_status_index',
            'documents_category_id_index',
            'documents_type_index',
            'documents_status_index',
            'documents_created_by_user_id_index',
            'document_versions',
            'document_versions_document_version_unique',
            'document_versions_storage_operation_id_unique',
            'document_versions_uploaded_by_user_id_index',
        ],
    );

    $indexes = collect($rows)
        ->groupBy('INDEX_NAME')
        ->map(static fn ($indexRows): array => [
            'columns' => $indexRows->pluck('COLUMN_NAME')->all(),
            'unique' => (int) $indexRows->first()->NON_UNIQUE === 0,
        ])
        ->all();

    expect($indexes['documents_client_id_status_index']['columns'])->toBe(['client_id', 'status'])
        ->and($indexes['documents_client_id_status_index']['unique'])->toBeFalse()
        ->and($indexes['documents_category_id_index']['columns'])->toBe(['category_id'])
        ->and($indexes['documents_type_index']['columns'])->toBe(['type'])
        ->and($indexes['documents_status_index']['columns'])->toBe(['status'])
        ->and($indexes['documents_created_by_user_id_index']['columns'])->toBe(['created_by_user_id'])
        ->and($indexes['document_versions_document_version_unique']['columns'])
        ->toBe(['document_id', 'version_number'])
        ->and($indexes['document_versions_document_version_unique']['unique'])->toBeTrue()
        ->and($indexes['document_versions_storage_operation_id_unique']['columns'])
        ->toBe(['storage_operation_id'])
        ->and($indexes['document_versions_storage_operation_id_unique']['unique'])->toBeTrue()
        ->and($indexes['document_versions_uploaded_by_user_id_index']['columns'])
        ->toBe(['uploaded_by_user_id']);
});

test('aucune colonne de version courante n est matérialisée sur MariaDB', function (): void {
    $columns = DB::select(
        'SELECT TABLE_NAME, COLUMN_NAME '
        .'FROM information_schema.COLUMNS '
        .'WHERE TABLE_SCHEMA = DATABASE() '
        .'AND TABLE_NAME IN (?, ?) AND COLUMN_NAME IN (?, ?)',
        ['documents', 'document_versions', 'current_version_id', 'is_current'],
    );

    expect($columns)->toBe([]);
});

test('applique les contraintes de version, d opération et de suppression sur MariaDB', function (): void {
    $user = User::factory()->create();
    $clientId = chan102DocumentMariaDbClient();
    $documentId = chan102DocumentMariaDbDocument($clientId, $user->id);
    $storageOperationId = (string) Str::uuid();
    $versionId = chan102DocumentMariaDbVersion($documentId, 1, $user->id, [
        'storage_operation_id' => $storageOperationId,
    ]);

    expect(fn () => chan102DocumentMariaDbVersion($documentId, 1))
        ->toThrow(QueryException::class)
        ->and(fn () => chan102DocumentMariaDbVersion($documentId, 2, null, [
            'storage_operation_id' => $storageOperationId,
        ]))->toThrow(QueryException::class)
        ->and(fn () => DB::table('clients')->where('id', $clientId)->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('documents')->where('id', $documentId)->delete())
        ->toThrow(QueryException::class);

    $user->delete();

    expect(DB::table('documents')->where('id', $documentId)->value('created_by_user_id'))
        ->toBeNull()
        ->and(DB::table('document_versions')->where('id', $versionId)->value('uploaded_by_user_id'))
        ->toBeNull()
        ->and(DB::table('documents')->where('id', $documentId)->exists())->toBeTrue()
        ->and(DB::table('document_versions')->where('id', $versionId)->exists())->toBeTrue();
});
