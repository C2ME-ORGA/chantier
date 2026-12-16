<?php

use Illuminate\Support\Facades\DB;

it('expose le schéma des catégories documentaires sur MariaDB', function (): void {
    $columns = DB::select(
        'SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH, COLUMN_DEFAULT '
        .'FROM information_schema.COLUMNS '
        .'WHERE TABLE_SCHEMA = DATABASE() '
        .'AND TABLE_NAME IN (?, ?)',
        ['document_categories', 'documents'],
    );

    $map = collect($columns)->keyBy(
        static fn (object $column): string => $column->TABLE_NAME.'.'.$column->COLUMN_NAME,
    );

    expect($map->has('document_categories.code'))->toBeTrue()
        ->and($map['document_categories.code']->COLUMN_TYPE)->toBe('varchar(50)')
        ->and($map['document_categories.name']->COLUMN_TYPE)->toBe('varchar(100)')
        ->and($map['document_categories.description']->DATA_TYPE)->toBe('text')
        ->and($map['document_categories.description']->IS_NULLABLE)->toBe('YES')
        ->and($map['document_categories.is_active']->DATA_TYPE)->toBe('tinyint')
        ->and($map['document_categories.is_active']->IS_NULLABLE)->toBe('NO')
        ->and($map['document_categories.sort_order']->COLUMN_TYPE)->toContain('int')
        ->and($map['document_categories.sort_order']->COLUMN_TYPE)->toContain('unsigned')
        ->and($map['documents.category_id']->COLUMN_TYPE)->toContain('bigint')
        ->and($map['documents.category_id']->COLUMN_TYPE)->toContain('unsigned')
        ->and($map['documents.category_id']->IS_NULLABLE)->toBe('YES');
});

it('déclare l’unicité, l’index de tri et la clé étrangère restrictive sur MariaDB', function (): void {
    $indexes = DB::select(
        'SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX '
        .'FROM information_schema.STATISTICS '
        .'WHERE TABLE_SCHEMA = DATABASE() '
        .'AND ((TABLE_NAME = ? AND INDEX_NAME IN (?, ?)) OR (TABLE_NAME = ? AND INDEX_NAME = ?)) '
        .'ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        [
            'document_categories',
            'document_categories_code_unique',
            'document_categories_sort_order_name_index',
            'documents',
            'documents_category_id_index',
        ],
    );

    $indexMap = collect($indexes)->groupBy('INDEX_NAME')->map(
        static fn ($rows): array => [
            'columns' => $rows->pluck('COLUMN_NAME')->all(),
            'unique' => (int) $rows->first()->NON_UNIQUE === 0,
        ],
    )->all();

    expect($indexMap['document_categories_code_unique']['columns'])->toBe(['code'])
        ->and($indexMap['document_categories_code_unique']['unique'])->toBeTrue()
        ->and($indexMap['document_categories_sort_order_name_index']['columns'])->toBe(['sort_order', 'name'])
        ->and($indexMap['documents_category_id_index']['columns'])->toBe(['category_id']);

    $foreignKey = DB::selectOne(
        'SELECT k.REFERENCED_TABLE_NAME, r.DELETE_RULE '
        .'FROM information_schema.KEY_COLUMN_USAGE k '
        .'INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
        .'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME '
        .'WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ? AND k.COLUMN_NAME = ?',
        ['documents', 'category_id'],
    );

    expect($foreignKey->REFERENCED_TABLE_NAME)->toBe('document_categories')
        ->and($foreignKey->DELETE_RULE)->toBeIn(['RESTRICT', 'NO ACTION']);
});

it('rattache les types historiques et crée le fallback sur MariaDB', function (): void {
    $clientId = DB::table('clients')->insertGetId([
        'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
        'type' => 'company',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $documentIds = [];

    foreach (['plan', 'contrat', 'A B', 'A-B', ''] as $type) {
        $documentIds[] = DB::table('documents')->insertGetId([
            'client_id' => $clientId,
            'category_id' => null,
            'original_name' => 'historique.pdf',
            'title' => 'Document historique',
            'description' => null,
            'type' => $type,
            'mime_type' => 'application/pdf',
            'status' => 'draft',
            'created_by_user_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $migration = require database_path('migrations/2026_12_16_100200_backfill_document_categories.php');
    $migration->up();
    $migration->up();

    $categories = DB::table('document_categories')->orderBy('code')->get();
    $categoriesByCode = $categories->keyBy('code');

    expect($categories)->toHaveCount(5)
        ->and($categoriesByCode->has('contrat'))->toBeTrue()
        ->and($categoriesByCode->has('plan'))->toBeTrue()
        ->and($categoriesByCode->has('non_categorise'))->toBeTrue()
        ->and($categories->filter(static fn (object $category): bool => str_starts_with((string) $category->code, 'a_b_'))->count())->toBe(2)
        ->and($categoriesByCode['non_categorise']->name)->toBe('Non catégorisé')
        ->and((bool) $categoriesByCode['non_categorise']->is_active)->toBeFalse()
        ->and(DB::table('documents')->whereIn('id', $documentIds)->whereNull('category_id')->count())->toBe(0)
        ->and(DB::table('documents')->where('id', $documentIds[0])->value('category_id'))->toBe($categoriesByCode['plan']->id)
        ->and(DB::table('documents')->where('id', $documentIds[1])->value('category_id'))->toBe($categoriesByCode['contrat']->id)
        ->and(DB::table('documents')->where('id', $documentIds[2])->value('category_id'))->not->toBe(DB::table('documents')->where('id', $documentIds[3])->value('category_id'))
        ->and(DB::table('documents')->where('id', $documentIds[4])->value('category_id'))->toBe($categoriesByCode['non_categorise']->id);
});
