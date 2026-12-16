<?php

use App\Domains\Documents\Actions\CreateDocumentCategory;
use App\Domains\Documents\Actions\DeleteDocumentCategory;
use App\Domains\Documents\Actions\UpdateDocumentCategory;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function documentCategoryDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function documentCategorySuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('SA');

    return $user;
}

function documentCategoryAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function documentCategoryInput(array $overrides = []): array
{
    return array_merge([
        'name' => 'Numéro de contrat',
        'description' => 'Référence contractuelle',
        'is_active' => true,
        'sort_order' => 0,
    ], $overrides);
}

it('crée une catégorie et génère le code technique depuis le libellé', function (): void {
    $category = app(CreateDocumentCategory::class)->handle(
        documentCategoryDirector(),
        documentCategoryInput(['sort_order' => 4]),
    );

    expect($category->code)->toBe('numero_de_contrat')
        ->and($category->name)->toBe('Numéro de contrat')
        ->and($category->description)->toBe('Référence contractuelle')
        ->and($category->is_active)->toBeTrue()
        ->and($category->sort_order)->toBe(4);

    $this->assertDatabaseHas('document_categories', [
        'code' => 'numero_de_contrat',
        'name' => 'Numéro de contrat',
    ]);
});

it('autorise SA à créer une catégorie', function (): void {
    $category = app(CreateDocumentCategory::class)->handle(
        documentCategorySuperAdmin(),
        documentCategoryInput(['name' => 'Catégorie SA']),
    );

    expect($category->code)->toBe('categorie_sa');
});

it('refuse ADM pour la création, la modification et la suppression d’une catégorie', function (): void {
    $actor = documentCategoryAdmin();
    $category = DocumentCategory::factory()->create();

    expect(fn () => app(CreateDocumentCategory::class)->handle($actor, documentCategoryInput()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateDocumentCategory::class)->handle($actor, $category, ['name' => 'Modifié']))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteDocumentCategory::class)->handle($actor, $category))
        ->toThrow(AuthorizationException::class);

    expect(DocumentCategory::query()->count())->toBe(1)
        ->and($category->fresh()->name)->toBe($category->name);
});

it('translitère les accents et ajoute un suffixe croissant en cas de collision de code', function (): void {
    $create = app(CreateDocumentCategory::class);
    $actor = documentCategoryDirector();

    $first = $create->handle($actor, documentCategoryInput(['name' => 'Décès / Naissance']));
    $second = $create->handle($actor, documentCategoryInput(['name' => 'Libellé à l’étranger']));
    $third = $create->handle($actor, documentCategoryInput(['name' => 'Libellé à l’étranger']));

    expect($first->code)->toBe('deces_naissance')
        ->and($second->code)->toBe('libelle_a_l_etranger')
        ->and($third->code)->toBe('libelle_a_l_etranger_2');
});

it('préfixe les libellés numériques pour produire un code technique non numérique', function (): void {
    $category = app(CreateDocumentCategory::class)->handle(
        documentCategoryDirector(),
        documentCategoryInput(['name' => '2026']),
    );

    expect($category->code)->toBe('categorie_2026')
        ->and(ctype_digit($category->code))->toBeFalse();
});

it('borne le code technique à 50 caractères', function (): void {
    $category = app(CreateDocumentCategory::class)->handle(
        documentCategoryDirector(),
        documentCategoryInput(['name' => str_repeat('a', 100)]),
    );

    expect(strlen($category->code))->toBe(50);
});

it('refuse les données invalides de création', function (array $overrides, string $field): void {
    try {
        app(CreateDocumentCategory::class)->handle(
            documentCategoryDirector(),
            array_merge(documentCategoryInput(), $overrides),
        );
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);

        return;
    }

    throw new RuntimeException(sprintf('ValidationException attendue sur le champ %s.', $field));
})->with([
    'libellé absent' => [['name' => null], 'name'],
    'libellé vide' => [['name' => '   '], 'name'],
    'libellé trop long' => [['name' => str_repeat('a', 101)], 'name'],
    'description non textuelle' => [['description' => ['x']], 'description'],
    'ordre négatif' => [['sort_order' => -1], 'sort_order'],
    'ordre non entier' => [['sort_order' => 'abc'], 'sort_order'],
]);

it('modifie une catégorie sans changer son code technique', function (): void {
    $category = app(CreateDocumentCategory::class)->handle(
        documentCategoryDirector(),
        documentCategoryInput(),
    );

    $updated = app(UpdateDocumentCategory::class)->handle(
        documentCategoryDirector(),
        $category,
        [
            'name' => 'Référence contractuelle',
            'description' => 'Nouvelle description',
            'is_active' => false,
            'sort_order' => 8,
        ],
    );

    expect($updated->code)->toBe('numero_de_contrat')
        ->and($updated->name)->toBe('Référence contractuelle')
        ->and($updated->description)->toBe('Nouvelle description')
        ->and($updated->is_active)->toBeFalse()
        ->and($updated->sort_order)->toBe(8);
});

it('interdit la modification du code technique côté modèle et côté Action', function (): void {
    $category = app(CreateDocumentCategory::class)->handle(
        documentCategoryDirector(),
        documentCategoryInput(),
    );

    expect(fn () => $category->update(['code' => 'code_detourne']))
        ->toThrow(ValidationException::class, 'Le code technique d’une catégorie documentaire ne peut pas être modifié.')
        ->and(fn () => app(UpdateDocumentCategory::class)->handle(
            documentCategoryDirector(),
            $category,
            ['code' => 'code_detourne'],
        ))->toThrow(ValidationException::class);

    expect($category->fresh()->code)->toBe('numero_de_contrat');
});

it('désactive une catégorie sans modifier les documents rattachés', function (): void {
    $category = DocumentCategory::factory()->create(['code' => 'plan', 'name' => 'Plan']);
    $document = Document::factory()->forCategory($category)->create();

    $updated = app(UpdateDocumentCategory::class)->handle(
        documentCategoryDirector(),
        $category,
        ['is_active' => false],
    );

    expect($updated->is_active)->toBeFalse()
        ->and($document->fresh()->category_id)->toBe($category->id)
        ->and($document->fresh()->category?->name)->toBe('Plan');
});

it('supprime une catégorie non référencée', function (): void {
    $category = DocumentCategory::factory()->create();

    $deleted = app(DeleteDocumentCategory::class)->handle(
        documentCategoryDirector(),
        $category,
    );

    expect($deleted)->toBeTrue()
        ->and(DocumentCategory::query()->whereKey($category->id)->exists())->toBeFalse();
});

it('refuse la suppression d’une catégorie référencée et propose la désactivation', function (): void {
    $category = DocumentCategory::factory()->create(['code' => 'plan', 'name' => 'Plan']);
    $document = Document::factory()->forCategory($category)->create();

    try {
        app(DeleteDocumentCategory::class)->handle(
            documentCategoryDirector(),
            $category,
        );

        throw new RuntimeException('ValidationException attendue lors de la suppression d’une catégorie utilisée.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['id'][0] ?? '')->toContain('Désactivez-la');
    }

    expect(DocumentCategory::query()->whereKey($category->id)->exists())->toBeTrue()
        ->and($document->fresh()->category_id)->toBe($category->id);
});
