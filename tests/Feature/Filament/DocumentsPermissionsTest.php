<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Identity\Catalog\PermissionCatalog;
use App\Filament\Pages\DocumentsPage;
use App\Filament\Pages\ViewDocumentPage;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Feature\Filament\Support\DocumentsFilamentFixture;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

it('masque la navigation Documents sans permission', function (): void {
    $user = DocumentsFilamentFixture::user();

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertDontSee('Documents');
});

it('affiche la navigation Documents avec la permission de consultation', function (): void {
    $user = DocumentsFilamentFixture::user('documents.documents.view');

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertSee('Documents');
});

it('protège la page de liste', function (): void {
    $user = DocumentsFilamentFixture::user();

    $this->actingAs($user)
        ->get(DocumentsPage::getUrl())
        ->assertForbidden();

    $this->actingAs(DocumentsFilamentFixture::user('documents.documents.view'))
        ->get(DocumentsPage::getUrl())
        ->assertOk();
});

it('protège la page de détail', function (): void {
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $user = DocumentsFilamentFixture::user();

    $this->actingAs($user)
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertForbidden();

    $this->actingAs(DocumentsFilamentFixture::user('documents.documents.view'))
        ->get(ViewDocumentPage::getUrl(['document' => $document->id]))
        ->assertOk();
});

it('masque l historique sans permission de versions', function (): void {
    $user = DocumentsFilamentFixture::user('documents.documents.view');
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $oldVersion = DocumentsFilamentFixture::version($document, 1, [
        'original_name' => 'version-ancienne.pdf',
    ]);
    $latest = DocumentsFilamentFixture::version($document, 2, [
        'original_name' => 'version-recente.pdf',
    ]);

    Livewire::actingAs($user)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertSee($latest->original_name)
        ->assertDontSee('Historique des versions')
        ->assertDontSee($oldVersion->original_name);
});

it('affiche l historique avec la permission de versions', function (): void {
    $user = DocumentsFilamentFixture::user(
        'documents.documents.view',
        'documents.versions.view',
    );
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $version = DocumentsFilamentFixture::version($document, 1);

    Livewire::actingAs($user)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertSee('Historique des versions')
        ->assertCanSeeTableRecords([$version->id]);
});

it('masque les actions de téléchargement sans permission', function (): void {
    $user = DocumentsFilamentFixture::user(
        'documents.documents.view',
        'documents.versions.view',
    );
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $version = DocumentsFilamentFixture::version($document, 1);

    Livewire::actingAs($user)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertActionHidden(TestAction::make('download')->table($version->id))
        ->assertDontSee('Télécharger la dernière version');
});

it('affiche les actions de téléchargement avec la permission', function (): void {
    $user = DocumentsFilamentFixture::user(
        'documents.documents.view',
        'documents.versions.view',
        'documents.versions.download',
    );
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $version = DocumentsFilamentFixture::version($document, 1);
    $url = route('filament.admin.documents.versions.download', [
        'document' => $document->id,
        'version' => $version->id,
    ]);

    Livewire::actingAs($user)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertActionVisible(TestAction::make('download')->table($version->id))
        ->assertActionHasUrl(TestAction::make('download')->table($version->id), $url)
        ->assertSee('Télécharger la dernière version')
        ->assertSee($url);
});

it('affiche le téléchargement de la dernière version avec la seule permission de téléchargement', function (): void {
    $user = DocumentsFilamentFixture::user(
        'documents.documents.view',
        'documents.versions.download',
    );
    $client = Client::factory()->create();
    $document = DocumentsFilamentFixture::document($client);
    $version = DocumentsFilamentFixture::version($document, 1);
    $url = route('filament.admin.documents.versions.download', [
        'document' => $document->id,
        'version' => $version->id,
    ]);

    Livewire::actingAs($user)
        ->test(ViewDocumentPage::class, ['document' => $document->id])
        ->assertSee('Télécharger la dernière version')
        ->assertSee($url)
        ->assertDontSee('Historique des versions');
});

it('définit exactement les permissions documentaires attendues', function (): void {
    $permissions = collect(PermissionCatalog::all())
        ->keys()
        ->filter(fn (string $permission): bool => str_starts_with($permission, 'documents.'))
        ->values()
        ->all();

    expect($permissions)->toBe([
        'documents.documents.create',
        'documents.versions.create',
        'documents.categories.manage',
        'documents.alerts.manage',
        'documents.documents.view',
        'documents.versions.view',
        'documents.versions.download',
    ]);
});

it('ne définit aucune Policy Documents', function (): void {
    expect(class_exists('App\\Policies\\DocumentPolicy'))->toBeFalse()
        ->and(class_exists('App\\Policies\\DocumentVersionPolicy'))->toBeFalse()
        ->and(glob(app_path('Policies/*Document*.php')) ?: [])->toBeEmpty()
        ->and(glob(app_path('Domains/Documents/Policies/*.php')) ?: [])->toBeEmpty();
});
