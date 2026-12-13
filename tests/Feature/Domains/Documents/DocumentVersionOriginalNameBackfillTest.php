<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function chan102BackfillMigration(): Migration
{
    return require database_path('migrations/2026_12_12_200807_add_original_name_to_document_versions.php');
}

function chan102BackfillClient(): int
{
    return DB::table('clients')->insertGetId([
        'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
        'type' => 'company',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function chan102BackfillDocument(int $clientId, string $originalName): int
{
    return DB::table('documents')->insertGetId([
        'client_id' => $clientId,
        'original_name' => $originalName,
        'title' => 'Contrat',
        'description' => null,
        'type' => 'contrat',
        'mime_type' => 'application/pdf',
        'status' => 'draft',
        'created_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function chan102BackfillVersion(int $documentId, array $overrides = []): int
{
    return DB::table('document_versions')->insertGetId(array_merge([
        'document_id' => $documentId,
        'version_number' => 1,
        'storage_name' => '1-'.str_repeat('a', 16).'.pdf',
        'storage_path' => $documentId.'/1-'.str_repeat('a', 16).'.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024,
        'checksum_sha256' => hash('sha256', 'contrat'),
        'storage_operation_id' => (string) Str::uuid(),
        'uploaded_by_user_id' => null,
        'issued_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

it('reprend le nom original du document pour les versions existantes', function (): void {
    $clientId = chan102BackfillClient();
    $documentId = chan102BackfillDocument($clientId, 'contrat.pdf');

    $migration = chan102BackfillMigration();

    Schema::table('document_versions', function (Blueprint $table): void {
        $table->dropColumn('original_name');
    });

    $versionId = chan102BackfillVersion($documentId);

    $migration->up();

    $version = DB::table('document_versions')->where('id', $versionId)->first();
    $columns = collect(Schema::getColumns('document_versions'))->keyBy('name');

    expect($version->original_name)->toBe('contrat.pdf')
        ->and(DB::table('documents')->where('id', $documentId)->value('original_name'))->toBe('contrat.pdf')
        ->and($columns['original_name']['nullable'])->toBeFalse();

    expect(fn () => DB::table('document_versions')->insert([
        'document_id' => $documentId,
        'version_number' => 2,
        'storage_name' => '2-'.str_repeat('b', 16).'.pdf',
        'storage_path' => $documentId.'/2-'.str_repeat('b', 16).'.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024,
        'checksum_sha256' => hash('sha256', 'contrat v2'),
        'storage_operation_id' => (string) Str::uuid(),
        'uploaded_by_user_id' => null,
        'issued_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('retire uniquement la colonne des versions lors du rollback', function (): void {
    $clientId = chan102BackfillClient();
    $documentId = chan102BackfillDocument($clientId, 'contrat.pdf');
    $versionId = chan102BackfillVersion($documentId, ['original_name' => 'contrat.pdf']);

    $migration = chan102BackfillMigration();
    $migration->down();

    expect(Schema::hasColumn('document_versions', 'original_name'))->toBeFalse()
        ->and(Schema::hasColumn('documents', 'original_name'))->toBeTrue()
        ->and(DB::table('documents')->where('id', $documentId)->value('original_name'))->toBe('contrat.pdf')
        ->and(DB::table('document_versions')->where('id', $versionId)->exists())->toBeTrue();
});
