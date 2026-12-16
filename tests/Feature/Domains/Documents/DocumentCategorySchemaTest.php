<?php

use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('expose la table des catégories, la relation et la colonne category_id nullable', function (): void {
    expect(Schema::hasTable('document_categories'))->toBeTrue()
        ->and(Schema::hasColumns('document_categories', [
            'id',
            'code',
            'name',
            'description',
            'is_active',
            'sort_order',
            'created_at',
            'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumn('documents', 'category_id'))->toBeTrue();

    $columns = collect(Schema::getColumns('documents'))->keyBy('name');

    expect($columns['category_id']['nullable'])->toBeTrue()
        ->and($columns['type']['nullable'])->toBeFalse();
});

it('conserve category_id nullable pour les documents créés sans catégorie', function (): void {
    $clientId = DB::table('clients')->insertGetId([
        'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
        'type' => 'company',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $documentId = DB::table('documents')->insertGetId([
        'client_id' => $clientId,
        'category_id' => null,
        'original_name' => 'legacy.pdf',
        'title' => 'Document hérité',
        'description' => null,
        'type' => 'contrat',
        'mime_type' => 'application/pdf',
        'status' => 'draft',
        'created_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(DB::table('documents')->where('id', $documentId)->value('category_id'))->toBeNull();
});

it('déclare l’unicité du code, l’index de tri et la clé étrangère restrictive des documents', function (): void {
    $categoryIndexes = collect(Schema::getIndexes('document_categories'))->keyBy('name');
    $documentIndexes = collect(Schema::getIndexes('documents'))->keyBy('name');
    $foreignKeys = collect(Schema::getForeignKeys('documents'))->keyBy(
        static fn (array $foreignKey): string => implode(',', $foreignKey['columns']),
    );

    expect($categoryIndexes['document_categories_code_unique']['unique'])->toBeTrue()
        ->and($categoryIndexes['document_categories_code_unique']['columns'])->toBe(['code'])
        ->and($categoryIndexes)->toHaveKey('document_categories_sort_order_name_index')
        ->and($documentIndexes)->toHaveKey('documents_category_id_index')
        ->and($foreignKeys)->toHaveKey('category_id')
        ->and($foreignKeys['category_id']['foreign_table'])->toBe('document_categories')
        ->and($foreignKeys['category_id']['foreign_columns'])->toBe(['id'])
        ->and(strtolower((string) $foreignKeys['category_id']['on_delete']))->toBeIn(['restrict', 'no action']);
});

it('refuse deux catégories avec le même code', function (): void {
    DocumentCategory::factory()->create(['code' => 'plan']);

    expect(fn () => DocumentCategory::factory()->create(['code' => 'plan']))
        ->toThrow(QueryException::class);
});

it('interdit la suppression physique d’une catégorie référencée par un document', function (): void {
    $category = DocumentCategory::factory()->create();
    $document = Document::factory()->forCategory($category)->create();

    expect(fn () => DB::table('document_categories')->where('id', $category->id)->delete())
        ->toThrow(QueryException::class);

    expect(DB::table('documents')->where('id', $document->id)->value('category_id'))->toBe($category->id);
});

it('autorise la suppression d’une catégorie sans document rattaché', function (): void {
    $category = DocumentCategory::factory()->create();

    expect(DB::table('document_categories')->where('id', $category->id)->delete())->toBe(1);
});

it('expose les relations et les casts de la catégorie documentaire', function (): void {
    $category = DocumentCategory::factory()->create(['is_active' => true, 'sort_order' => 3]);
    $document = Document::factory()->forCategory($category)->create();
    DocumentVersion::factory()->forDocument($document)->initial()->create();

    expect($category->fresh()->is_active)->toBeTrue()
        ->and($category->fresh()->sort_order)->toBe(3)
        ->and($category->documents()->count())->toBe(1)
        ->and($document->fresh()->category?->is($category))->toBeTrue();
});
