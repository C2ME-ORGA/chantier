<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

function documentCategoryBackfillMigration(): Migration
{
    return require database_path('migrations/2026_12_16_100200_backfill_document_categories.php');
}

function documentCategoryBackfillClient(): int
{
    return DB::table('clients')->insertGetId([
        'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
        'type' => 'company',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function documentCategoryBackfillDocument(int $clientId, ?string $type): int
{
    return DB::table('documents')->insertGetId([
        'client_id' => $clientId,
        'category_id' => null,
        'original_name' => 'document.pdf',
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

it('crée une catégorie par type historique, conserve le libellé affiché et rattache les documents', function (): void {
    $clientId = documentCategoryBackfillClient();
    $plan = documentCategoryBackfillDocument($clientId, 'plan');
    $planUppercase = documentCategoryBackfillDocument($clientId, 'PLAN');
    $contract = documentCategoryBackfillDocument($clientId, 'contrat');
    $custom = documentCategoryBackfillDocument($clientId, 'suivi_chantier');
    $empty = documentCategoryBackfillDocument($clientId, '');
    $blank = documentCategoryBackfillDocument($clientId, '   ');

    documentCategoryBackfillMigration()->up();

    $categories = DB::table('document_categories')->orderBy('code')->get()->keyBy('code');

    expect($categories->keys()->all())->toBe([
        'contrat',
        'non_categorise',
        'plan',
        'suivi_chantier',
    ])
        ->and($categories['plan']->name)->toBe('Plan')
        ->and($categories['contrat']->name)->toBe('Contrat')
        ->and($categories['suivi_chantier']->name)->toBe('Suivi Chantier')
        ->and($categories['non_categorise']->name)->toBe('Non catégorisé')
        ->and((bool) $categories['non_categorise']->is_active)->toBeFalse()
        ->and((bool) $categories['plan']->is_active)->toBeTrue();

    $documents = DB::table('documents')->whereIn('id', [
        $plan,
        $planUppercase,
        $contract,
        $custom,
        $empty,
        $blank,
    ])->get()->keyBy('id');

    expect($documents[$plan]->category_id)->toBe($categories['plan']->id)
        ->and($documents[$planUppercase]->category_id)->toBe($categories['plan']->id)
        ->and($documents[$contract]->category_id)->toBe($categories['contrat']->id)
        ->and($documents[$custom]->category_id)->toBe($categories['suivi_chantier']->id)
        ->and($documents[$empty]->category_id)->toBe($categories['non_categorise']->id)
        ->and($documents[$blank]->category_id)->toBe($categories['non_categorise']->id)
        ->and($documents[$plan]->type)->toBe('plan')
        ->and($documents[$custom]->type)->toBe('suivi_chantier')
        ->and(DB::table('documents')->whereNull('category_id')->count())->toBe(0);
});

it('attribue un code déterministe distinct à deux types historiques qui normalisent vers le même slug', function (): void {
    $clientId = documentCategoryBackfillClient();
    $first = documentCategoryBackfillDocument($clientId, 'Suivi chantier');
    $second = documentCategoryBackfillDocument($clientId, 'Suivi/chantier');

    documentCategoryBackfillMigration()->up();

    $categories = DB::table('document_categories')->orderBy('code')->get();
    $documents = DB::table('documents')->whereIn('id', [$first, $second])->get()->keyBy('id');

    expect($categories)->toHaveCount(2)
        ->and($categories->pluck('code')->unique())->toHaveCount(2)
        ->and($categories->every(static fn (object $category): bool => str_starts_with((string) $category->code, 'suivi_chantier_')))
        ->toBeTrue()
        ->and($documents[$first]->category_id)->not->toBe($documents[$second]->category_id);
});

it('reprend un backfill interrompu sans mauvais rattachement ni doublon', function (): void {
    $clientId = documentCategoryBackfillClient();
    $first = documentCategoryBackfillDocument($clientId, 'A B');

    $migration = documentCategoryBackfillMigration();
    $migration->up();

    $firstCategoryId = DB::table('documents')->where('id', $first)->value('category_id');
    $firstCategoryCode = DB::table('document_categories')->where('id', $firstCategoryId)->value('code');

    expect($firstCategoryId)->not->toBeNull()
        ->and(str_starts_with((string) $firstCategoryCode, 'a_b_'))->toBeTrue();

    $second = documentCategoryBackfillDocument($clientId, 'A-B');

    $migration->up();

    $secondCategoryId = DB::table('documents')->where('id', $second)->value('category_id');
    $secondCategoryCode = DB::table('document_categories')->where('id', $secondCategoryId)->value('code');

    expect(DB::table('document_categories')->count())->toBe(2)
        ->and(DB::table('documents')->where('id', $first)->value('category_id'))->toBe($firstCategoryId)
        ->and($secondCategoryId)->not->toBeNull()
        ->and($secondCategoryId)->not->toBe($firstCategoryId)
        ->and($secondCategoryCode)->not->toBe($firstCategoryCode)
        ->and(str_starts_with((string) $secondCategoryCode, 'a_b_'))->toBeTrue();

    $migration->up();

    expect(DB::table('document_categories')->count())->toBe(2)
        ->and(DB::table('documents')->where('id', $first)->value('category_id'))->toBe($firstCategoryId)
        ->and(DB::table('documents')->where('id', $second)->value('category_id'))->toBe($secondCategoryId);
});

it('réutilise une catégorie administrée de même code pour une valeur historique simple', function (): void {
    $clientId = documentCategoryBackfillClient();
    $documentId = documentCategoryBackfillDocument($clientId, 'plan');
    $adminCategoryId = DB::table('document_categories')->insertGetId([
        'code' => 'plan',
        'name' => 'Plan administré',
        'description' => null,
        'is_active' => true,
        'sort_order' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->artisan('documents:categories:backfill')
        ->expectsOutput('0 catégorie(s) créée(s), 1 document(s) rattaché(s).')
        ->assertSuccessful();

    expect(DB::table('document_categories')->count())->toBe(1)
        ->and(DB::table('document_categories')->where('id', $adminCategoryId)->value('name'))->toBe('Plan administré')
        ->and(DB::table('documents')->where('id', $documentId)->value('category_id'))->toBe($adminCategoryId);
});

it('n’attache pas une valeur historique lossy à une catégorie administrée de même slug', function (): void {
    $clientId = documentCategoryBackfillClient();
    $documentId = documentCategoryBackfillDocument($clientId, 'A B');
    $adminCategoryId = DB::table('document_categories')->insertGetId([
        'code' => 'a_b',
        'name' => 'Catégorie administrée',
        'description' => null,
        'is_active' => true,
        'sort_order' => 5,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->artisan('documents:categories:backfill')
        ->expectsOutput('1 catégorie(s) créée(s), 1 document(s) rattaché(s).')
        ->assertSuccessful();

    $historicalCategoryId = DB::table('documents')->where('id', $documentId)->value('category_id');
    $historicalCode = DB::table('document_categories')->where('id', $historicalCategoryId)->value('code');

    expect(DB::table('document_categories')->count())->toBe(2)
        ->and($historicalCategoryId)->not->toBe($adminCategoryId)
        ->and($historicalCode)->not->toBe('a_b')
        ->and(str_starts_with((string) $historicalCode, 'a_b_'))->toBeTrue()
        ->and(DB::table('document_categories')->where('id', $adminCategoryId)->value('name'))->toBe('Catégorie administrée')
        ->and(DB::table('documents')->where('category_id', $adminCategoryId)->count())->toBe(0);

    $this->artisan('documents:categories:backfill')
        ->expectsOutput('0 catégorie(s) créée(s), 0 document(s) rattaché(s).')
        ->assertSuccessful();

    expect(DB::table('document_categories')->count())->toBe(2)
        ->and(DB::table('documents')->where('id', $documentId)->value('category_id'))->toBe($historicalCategoryId);
});

it('refuse de retirer le backfill quand des documents sont rattachés sans perdre de données', function (): void {
    $clientId = documentCategoryBackfillClient();
    $documentId = documentCategoryBackfillDocument($clientId, 'contrat');

    $migration = documentCategoryBackfillMigration();
    $migration->up();

    $categoryId = DB::table('documents')->where('id', $documentId)->value('category_id');

    expect(fn () => $migration->down())
        ->toThrow(RuntimeException::class, 'volontairement irréversible');

    expect(DB::table('documents')->where('id', $documentId)->value('category_id'))->toBe($categoryId)
        ->and(DB::table('document_categories')->where('id', $categoryId)->exists())->toBeTrue();
});

it('peut être rejouée sans créer de doublon ni modifier les types historiques', function (): void {
    $clientId = documentCategoryBackfillClient();
    $documentId = documentCategoryBackfillDocument($clientId, 'contrat');

    $migration = documentCategoryBackfillMigration();
    $migration->up();
    $migration->up();

    expect(DB::table('document_categories')->count())->toBe(1)
        ->and(DB::table('documents')->where('id', $documentId)->value('category_id'))
        ->toBe(DB::table('document_categories')->value('id'))
        ->and(DB::table('documents')->where('id', $documentId)->value('type'))->toBe('contrat');
});

it('rattache les documents créés par une ancienne version après le premier backfill via la commande dédiée', function (): void {
    $clientId = documentCategoryBackfillClient();
    $existing = documentCategoryBackfillDocument($clientId, 'contrat');

    documentCategoryBackfillMigration()->up();

    $contractCategoryId = DB::table('document_categories')->where('code', 'contrat')->value('id');
    $lateContract = documentCategoryBackfillDocument($clientId, 'contrat');
    $lateDevices = documentCategoryBackfillDocument($clientId, 'devis');

    $this->artisan('documents:categories:backfill')
        ->expectsOutput('1 catégorie(s) créée(s), 2 document(s) rattaché(s).')
        ->assertSuccessful();

    $devisCategory = DB::table('document_categories')->where('code', 'devis')->first();

    expect(DB::table('documents')->where('id', $existing)->value('category_id'))->toBe($contractCategoryId)
        ->and(DB::table('documents')->where('id', $lateContract)->value('category_id'))->toBe($contractCategoryId)
        ->and(DB::table('documents')->where('id', $lateDevices)->value('category_id'))->toBe($devisCategory->id)
        ->and($devisCategory->name)->toBe('Devis')
        ->and(DB::table('document_categories')->where('code', 'contrat')->count())->toBe(1);

    $this->artisan('documents:categories:backfill')
        ->expectsOutput('0 catégorie(s) créée(s), 0 document(s) rattaché(s).')
        ->assertSuccessful();
});
