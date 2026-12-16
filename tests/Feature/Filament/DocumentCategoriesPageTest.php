<?php

use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Filament\Pages\DocumentCategoriesPage;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function documentCategoryAdminUser(string $role = 'DIR'): User
{
    $user = User::factory()->create();
    $user->assignRole($role);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function documentCategoryAdminPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Suivi de chantier',
        'description' => 'Documents de suivi',
        'is_active' => true,
        'sort_order' => 4,
    ], $overrides);
}

it('autorise DIR et SA à accéder à l’administration des catégories documentaires', function (): void {
    foreach (['DIR', 'SA'] as $role) {
        $user = documentCategoryAdminUser($role);
        $this->actingAs($user);

        expect(DocumentCategoriesPage::canAccess())->toBeTrue();

        $this->get(DocumentCategoriesPage::getUrl())
            ->assertOk()
            ->assertSee('Catégories documentaires');
    }
});

it('refuse les autres rôles sur l’administration des catégories documentaires', function (): void {
    $user = documentCategoryAdminUser('ADM');
    $this->actingAs($user);

    expect(DocumentCategoriesPage::canAccess())->toBeFalse();

    $this->get('/admin')
        ->assertOk()
        ->assertDontSee('Catégories documentaires');

    $this->get(DocumentCategoriesPage::getUrl())
        ->assertForbidden();

    Livewire::actingAs($user)
        ->test(DocumentCategoriesPage::class)
        ->assertForbidden();
});

it('crée une catégorie depuis l’administration avec un code généré', function (): void {
    Livewire::actingAs(documentCategoryAdminUser())
        ->test(DocumentCategoriesPage::class)
        ->callAction('createCategory', data: documentCategoryAdminPayload())
        ->assertHasNoActionErrors()
        ->assertNotified('Catégorie documentaire créée');

    $category = DocumentCategory::query()->sole();

    expect($category->code)->toBe('suivi_de_chantier')
        ->and($category->name)->toBe('Suivi de chantier')
        ->and($category->description)->toBe('Documents de suivi')
        ->and($category->is_active)->toBeTrue()
        ->and($category->sort_order)->toBe(4);
});

it('modifie une catégorie depuis l’administration sans changer son code', function (): void {
    $category = DocumentCategory::factory()->create([
        'code' => 'suivi_de_chantier',
        'name' => 'Suivi de chantier',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    Livewire::actingAs(documentCategoryAdminUser('SA'))
        ->test(DocumentCategoriesPage::class)
        ->callAction(TestAction::make('editCategory')->table($category->id), data: [
            'name' => 'Suivi renommé',
            'description' => 'Nouvelle description',
            'is_active' => false,
            'sort_order' => 9,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Catégorie documentaire modifiée');

    $category->refresh();

    expect($category->code)->toBe('suivi_de_chantier')
        ->and($category->name)->toBe('Suivi renommé')
        ->and($category->description)->toBe('Nouvelle description')
        ->and($category->is_active)->toBeFalse()
        ->and($category->sort_order)->toBe(9);
});

it('affiche les catégories désactivées dans la liste et permet de les filtrer', function (): void {
    $active = DocumentCategory::factory()->create([
        'code' => 'actif',
        'name' => 'Catégorie active',
        'is_active' => true,
    ]);
    $inactive = DocumentCategory::factory()->create([
        'code' => 'inactif',
        'name' => 'Catégorie désactivée',
        'is_active' => false,
    ]);

    Livewire::actingAs(documentCategoryAdminUser())
        ->test(DocumentCategoriesPage::class)
        ->assertCanSeeTableRecords([$active->id, $inactive->id])
        ->filterTable('status', 'inactive')
        ->assertCanSeeTableRecords([$inactive->id])
        ->assertCanNotSeeTableRecords([$active->id])
        ->resetTableFilters()
        ->searchTable('Catégorie')
        ->assertCanSeeTableRecords([$active->id, $inactive->id]);
});

it('supprime une catégorie non référencée depuis l’administration', function (): void {
    $category = DocumentCategory::factory()->create();

    Livewire::actingAs(documentCategoryAdminUser())
        ->test(DocumentCategoriesPage::class)
        ->assertActionVisible(TestAction::make('deleteCategory')->table($category->id))
        ->callAction(TestAction::make('deleteCategory')->table($category->id))
        ->assertNotified('Catégorie documentaire supprimée');

    expect(DocumentCategory::query()->whereKey($category->id)->exists())->toBeFalse();
});

it('refuse la suppression d’une catégorie référencée et la conserve', function (): void {
    $category = DocumentCategory::factory()->create([
        'code' => 'plan',
        'name' => 'Plan',
        'is_active' => true,
    ]);
    $document = Document::factory()->forCategory($category)->create();

    Livewire::actingAs(documentCategoryAdminUser())
        ->test(DocumentCategoriesPage::class)
        ->callAction(TestAction::make('deleteCategory')->table($category->id))
        ->assertNotified('Suppression impossible');

    expect(DocumentCategory::query()->whereKey($category->id)->exists())->toBeTrue()
        ->and($document->fresh()->category_id)->toBe($category->id);
});

it('refuse une action d’administration si la permission est révoquée après le montage', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo('documents.categories.manage');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    $component = Livewire::actingAs($user)
        ->test(DocumentCategoriesPage::class)
        ->mountAction('createCategory');

    $user->revokePermissionTo('documents.categories.manage');

    $component->callMountedAction()->assertForbidden();

    expect(DocumentCategory::query()->count())->toBe(0);
});
