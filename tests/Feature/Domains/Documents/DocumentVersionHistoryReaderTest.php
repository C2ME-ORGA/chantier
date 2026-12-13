<?php

use App\Domains\Documents\Data\DocumentVersionItem;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentVersionHistoryReader;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

it('retourne l historique paginé dans l ordre décroissant des versions', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $document = Document::factory()->create();

    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 1,
        'original_name' => 'version-1.pdf',
    ]);
    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 2,
        'original_name' => 'version-2.pdf',
    ]);
    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 3,
        'original_name' => 'version-3.pdf',
    ]);

    $page = app(DocumentVersionHistoryReader::class)->read($actor, $document->id, 2);
    $items = $page->items();

    expect($page->total())->toBe(3)
        ->and($page->perPage())->toBe(2)
        ->and($page->lastPage())->toBe(2)
        ->and($items[0])->toBeInstanceOf(DocumentVersionItem::class)
        ->and($items[0]->versionNumber)->toBe(3)
        ->and($items[0]->originalName)->toBe('version-3.pdf')
        ->and($items[1]->versionNumber)->toBe(2)
        ->and(get_object_vars($items[0]))->not->toHaveKey('storage_path')
        ->and(get_object_vars($items[0]))->not->toHaveKey('storage_name')
        ->and(get_object_vars($items[0]))->not->toHaveKey('storage_operation_id');
});

it('refuse l historique sans la permission documents.versions.view', function (): void {
    $actor = User::factory()->create();
    $document = Document::factory()->create();

    expect(fn () => app(DocumentVersionHistoryReader::class)->read($actor, $document->id))
        ->toThrow(AuthorizationException::class);
});

it('refuse l historique avec uniquement la permission de détail', function (): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo('documents.documents.view');

    $document = Document::factory()->create();

    expect(fn () => app(DocumentVersionHistoryReader::class)->read($actor, $document->id))
        ->toThrow(AuthorizationException::class);
});

it('retourne null pour l historique d un document inexistant', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    expect(app(DocumentVersionHistoryReader::class)->read($actor, 999999))->toBeNull();
});

it('normalise la taille de page de l historique', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $document = Document::factory()->create();
    DocumentVersion::factory()->forDocument($document)->create(['version_number' => 1]);

    $reader = app(DocumentVersionHistoryReader::class);

    expect($reader->read($actor, $document->id, 0)?->perPage())->toBe(1)
        ->and($reader->read($actor, $document->id, 101)?->perPage())->toBe(100)
        ->and($reader->read($actor, $document->id)?->perPage())->toBe(25);
});
