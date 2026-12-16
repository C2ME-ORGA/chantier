<?php

use App\Domains\Documents\Data\DocumentCategoryListCriteria;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Services\DocumentCategoryListReader;
use App\Domains\Documents\Services\DocumentCategoryReferenceReader;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function documentCategoryReaderActor(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

it('retourne les catégories paginées avec leur nombre de documents pour DIR et SA', function (): void {
    $category = DocumentCategory::factory()->create([
        'code' => 'plan',
        'name' => 'Plan',
        'description' => 'Plans techniques',
        'is_active' => true,
        'sort_order' => 2,
    ]);
    DocumentCategory::factory()->create([
        'code' => 'ancien',
        'name' => 'Ancien',
        'is_active' => false,
        'sort_order' => 1,
    ]);
    Document::factory()->forCategory($category)->create();
    Document::factory()->forCategory($category)->create();

    foreach (['DIR', 'SA'] as $role) {
        $actor = User::factory()->create();
        $actor->assignRole($role);

        $page = app(DocumentCategoryListReader::class)->read(
            $actor,
            new DocumentCategoryListCriteria,
        );

        expect($page->total())->toBe(2)
            ->and($page->first()?->code)->toBe('ancien')
            ->and($page->first()?->isActive)->toBeFalse();

        $plan = collect($page->items())->firstWhere('code', 'plan');

        expect($plan?->name)->toBe('Plan')
            ->and($plan?->description)->toBe('Plans techniques')
            ->and($plan?->documentsCount)->toBe(2);
    }
});

it('refuse la lecture d’administration sans la permission dédiée', function (): void {
    $actor = documentCategoryReaderActor('documents.documents.view');

    expect(fn () => app(DocumentCategoryListReader::class)->read(
        $actor,
        new DocumentCategoryListCriteria,
    ))->toThrow(AuthorizationException::class);
});

it('filtre par statut, recherche et trie les catégories d’administration', function (): void {
    DocumentCategory::factory()->create(['code' => 'alpha', 'name' => 'Alpha', 'is_active' => false, 'sort_order' => 1]);
    DocumentCategory::factory()->create(['code' => 'beta', 'name' => 'Beta', 'is_active' => true, 'sort_order' => 2]);
    DocumentCategory::factory()->create(['code' => 'gamma', 'name' => 'Gamma', 'is_active' => true, 'sort_order' => 3]);

    $actor = documentCategoryReaderActor('documents.categories.manage');
    $reader = app(DocumentCategoryListReader::class);

    expect(collect($reader->read($actor, new DocumentCategoryListCriteria(status: 'inactive'))->items())->pluck('code')->all())
        ->toBe(['alpha'])
        ->and(collect($reader->read($actor, new DocumentCategoryListCriteria(status: 'active'))->items())->pluck('code')->all())
        ->toBe(['beta', 'gamma'])
        ->and(collect($reader->read($actor, new DocumentCategoryListCriteria(search: 'amm'))->items())->pluck('code')->all())
        ->toBe(['gamma'])
        ->and(collect($reader->read($actor, new DocumentCategoryListCriteria(sort: 'name', direction: 'desc'))->items())->pluck('code')->all())
        ->toBe(['gamma', 'beta', 'alpha']);
});

it('pagine et normalise les limites de la liste des catégories', function (): void {
    foreach (range(1, 3) as $index) {
        DocumentCategory::factory()->create(['sort_order' => $index]);
    }

    $actor = documentCategoryReaderActor('documents.categories.manage');
    $page = app(DocumentCategoryListReader::class)->read(
        $actor,
        new DocumentCategoryListCriteria(perPage: 2),
    );

    expect($page->total())->toBe(3)
        ->and($page->perPage())->toBe(2)
        ->and($page->lastPage())->toBe(2)
        ->and($page->count())->toBe(2)
        ->and((new DocumentCategoryListCriteria(perPage: 0))->perPage)->toBe(1)
        ->and((new DocumentCategoryListCriteria(perPage: 101))->perPage)->toBe(100);
});

it('rejette les critères invalides de la liste des catégories', function (): void {
    expect(fn () => new DocumentCategoryListCriteria(status: 'inconnu'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DocumentCategoryListCriteria(sort: 'description'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DocumentCategoryListCriteria(direction: 'sideways'))->toThrow(InvalidArgumentException::class);
});

it('expose toutes les catégories au filtre documentaire et identifie les désactivées', function (): void {
    DocumentCategory::factory()->create(['code' => 'plan', 'name' => 'Plan', 'is_active' => true, 'sort_order' => 2]);
    DocumentCategory::factory()->create(['code' => 'ancien', 'name' => 'Ancien type', 'is_active' => false, 'sort_order' => 1]);

    $actor = documentCategoryReaderActor('documents.documents.view');
    $options = app(DocumentCategoryReferenceReader::class)->consultationOptions($actor);

    expect($options)->toHaveCount(2)
        ->and($options[0]->name)->toBe('Ancien type')
        ->and($options[0]->isActive)->toBeFalse()
        ->and($options[0]->label())->toBe('Ancien type (désactivée)')
        ->and($options[1]->name)->toBe('Plan')
        ->and($options[1]->label())->toBe('Plan');
});

it('refuse les options de filtre sans permission de consultation documentaire', function (): void {
    $actor = User::factory()->create();

    expect(fn () => app(DocumentCategoryReferenceReader::class)->consultationOptions($actor))
        ->toThrow(AuthorizationException::class);
});
