<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Data\DocumentListCriteria;
use App\Domains\Documents\Data\DocumentListItem;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentListReader;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

it('retourne une liste paginée pour DIR avec compteur et dernière version', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $client = Client::factory()->create();
    $document = Document::factory()->forClient($client->id)->create([
        'title' => 'Contrat principal',
        'original_name' => 'contrat.pdf',
        'description' => 'Document contractuel',
        'type' => 'contrat',
        'status' => 'active',
    ]);
    DocumentVersion::factory()->forDocument($document)->create(['version_number' => 1]);
    DocumentVersion::factory()->forDocument($document)->create(['version_number' => 2]);

    $page = app(DocumentListReader::class)->read($actor, new DocumentListCriteria);
    $item = $page->first();

    expect($page->total())->toBe(1)
        ->and($page->perPage())->toBe(25)
        ->and($item)->toBeInstanceOf(DocumentListItem::class)
        ->and($item->id)->toBe($document->id)
        ->and($item->clientId)->toBe($client->id)
        ->and($item->title)->toBe('Contrat principal')
        ->and($item->description)->toBe('Document contractuel')
        ->and($item->categoryId)->toBe($document->category_id)
        ->and($item->categoryName)->toBe('Contrat')
        ->and($item->categoryCode)->toBe('contrat')
        ->and($item->categoryIsActive)->toBeTrue()
        ->and($item->type)->toBe('contrat')
        ->and($item->status)->toBe('active')
        ->and($item->originalName)->toBe('contrat.pdf')
        ->and($item->mimeType)->toBe('application/pdf')
        ->and($item->versionsCount)->toBe(2)
        ->and($item->latestVersionNumber)->toBe(2)
        ->and(get_object_vars($item))->not->toHaveKey('storage_path')
        ->and(get_object_vars($item))->not->toHaveKey('storage_name')
        ->and(get_object_vars($item))->not->toHaveKey('storage_operation_id');
});

it('refuse la liste sans la permission documents.documents.view', function (): void {
    $actor = User::factory()->create();

    expect(fn () => app(DocumentListReader::class)->read($actor, new DocumentListCriteria))
        ->toThrow(AuthorizationException::class);
});

it('filtre par client, type et statut et inclut les archivés par défaut', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $clientA = Client::factory()->create();
    $clientB = Client::factory()->create();

    $documentA = Document::factory()->forClient($clientA->id)->create([
        'type' => 'contrat',
        'status' => 'active',
    ]);
    $documentB = Document::factory()->forClient($clientB->id)->create([
        'type' => 'plan',
        'status' => 'archived',
    ]);

    $reader = app(DocumentListReader::class);

    $byClient = $reader->read($actor, new DocumentListCriteria(clientId: $clientA->id));
    $byType = $reader->read($actor, new DocumentListCriteria(type: 'plan'));
    $byStatus = $reader->read($actor, new DocumentListCriteria(status: 'archived'));
    $all = $reader->read($actor, new DocumentListCriteria);

    expect(collect($byClient->items())->pluck('id')->all())->toBe([$documentA->id])
        ->and(collect($byType->items())->pluck('id')->all())->toBe([$documentB->id])
        ->and(collect($byStatus->items())->pluck('id')->all())->toBe([$documentB->id])
        ->and(collect($all->items())->pluck('id')->all())->toContain($documentA->id, $documentB->id);
});

it('filtre par catégorie et expose les catégories désactivées pour l’historique', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $active = DocumentCategory::factory()->create(['code' => 'plan', 'name' => 'Plan', 'is_active' => true]);
    $inactive = DocumentCategory::factory()->create(['code' => 'ancien', 'name' => 'Ancien type', 'is_active' => false]);
    $planDocument = Document::factory()->forCategory($active)->create();
    $historicalDocument = Document::factory()->forCategory($inactive)->create();

    $reader = app(DocumentListReader::class);

    $byActive = $reader->read($actor, new DocumentListCriteria(categoryId: $active->id));
    $byInactive = $reader->read($actor, new DocumentListCriteria(categoryId: $inactive->id));

    expect(collect($byActive->items())->pluck('id')->all())->toBe([$planDocument->id])
        ->and(collect($byInactive->items())->pluck('id')->all())->toBe([$historicalDocument->id])
        ->and($byInactive->first()?->categoryName)->toBe('Ancien type')
        ->and($byInactive->first()?->categoryIsActive)->toBeFalse();
});

it('conserve le fallback type pour un document sans catégorie', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $document = Document::factory()->create(['type' => 'legacy_type']);
    $document->forceFill(['category_id' => null])->save();

    $item = app(DocumentListReader::class)
        ->read($actor, new DocumentListCriteria)
        ->first();

    expect($item?->id)->toBe($document->id)
        ->and($item?->categoryId)->toBeNull()
        ->and($item?->categoryName)->toBeNull()
        ->and($item?->categoryIsActive)->toBeNull()
        ->and($item?->type)->toBe('legacy_type');
});

it('recherche dans le titre, le nom original et la description', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $client = Client::factory()->create();
    $byTitle = Document::factory()->forClient($client->id)->create([
        'title' => 'Rapport Alpha',
        'original_name' => 'alpha.pdf',
        'description' => null,
    ]);
    $byOriginalName = Document::factory()->forClient($client->id)->create([
        'title' => 'Beta',
        'original_name' => 'beta-specifique.pdf',
        'description' => null,
    ]);
    $byDescription = Document::factory()->forClient($client->id)->create([
        'title' => 'Gamma',
        'original_name' => 'gamma.pdf',
        'description' => 'Contenu confidentiel Delta',
    ]);

    $reader = app(DocumentListReader::class);

    expect(collect($reader->read($actor, new DocumentListCriteria(search: 'Alpha'))->items())->pluck('id')->all())
        ->toBe([$byTitle->id])
        ->and(collect($reader->read($actor, new DocumentListCriteria(search: 'beta-specifique'))->items())->pluck('id')->all())
        ->toBe([$byOriginalName->id])
        ->and(collect($reader->read($actor, new DocumentListCriteria(search: 'Delta'))->items())->pluck('id')->all())
        ->toBe([$byDescription->id]);
});

it('pagine et normalise les limites de pagination', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $client = Client::factory()->create();

    foreach (range(1, 3) as $index) {
        Document::factory()->forClient($client->id)->create(['title' => 'Document '.$index]);
    }

    $page = app(DocumentListReader::class)->read($actor, new DocumentListCriteria(perPage: 2));

    expect($page->total())->toBe(3)
        ->and($page->perPage())->toBe(2)
        ->and($page->lastPage())->toBe(2)
        ->and($page->count())->toBe(2);

    expect((new DocumentListCriteria(perPage: 0))->perPage)->toBe(1)
        ->and((new DocumentListCriteria(perPage: 101))->perPage)->toBe(100)
        ->and((new DocumentListCriteria)->perPage)->toBe(25);
});

it('trie uniquement selon les colonnes autorisées', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $client = Client::factory()->create();
    Document::factory()->forClient($client->id)->create(['title' => 'Beta']);
    Document::factory()->forClient($client->id)->create(['title' => 'Alpha']);

    $reader = app(DocumentListReader::class);

    $ascending = $reader->read($actor, new DocumentListCriteria(sort: 'title', direction: 'asc'));
    $descending = $reader->read($actor, new DocumentListCriteria(sort: 'title', direction: 'desc'));

    expect(collect($ascending->items())->pluck('title')->all())->toBe(['Alpha', 'Beta'])
        ->and(collect($descending->items())->pluck('title')->all())->toBe(['Beta', 'Alpha']);
});

it('rejette les critères invalides et normalise les valeurs vides', function (): void {
    expect(fn () => new DocumentListCriteria(clientId: 0))->toThrow(InvalidArgumentException::class);
    expect(fn () => new DocumentListCriteria(categoryId: 0))->toThrow(InvalidArgumentException::class);
    expect(fn () => new DocumentListCriteria(status: 'unknown'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new DocumentListCriteria(sort: 'id'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new DocumentListCriteria(direction: 'sideways'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new DocumentListCriteria(search: str_repeat('a', 256)))->toThrow(InvalidArgumentException::class);

    $criteria = new DocumentListCriteria(type: '   ', search: '   ', status: '   ');

    expect($criteria->type)->toBeNull()
        ->and($criteria->search)->toBeNull()
        ->and($criteria->status)->toBeNull();
});

it('retourne un compteur nul et aucune dernière version pour un document sans version', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $client = Client::factory()->create();
    $document = Document::factory()->forClient($client->id)->create();

    $item = app(DocumentListReader::class)
        ->read($actor, new DocumentListCriteria)
        ->first();

    expect($item?->id)->toBe($document->id)
        ->and($item?->versionsCount)->toBe(0)
        ->and($item?->latestVersionNumber)->toBeNull();
});

it('ne charge pas les versions complètes dans la liste', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $client = Client::factory()->create();

    foreach (range(1, 3) as $index) {
        $document = Document::factory()->forClient($client->id)->create(['title' => 'Document '.$index]);
        DocumentVersion::factory()->forDocument($document)->create(['version_number' => 1]);
        DocumentVersion::factory()->forDocument($document)->create(['version_number' => 2]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $page = app(DocumentListReader::class)->read($actor, new DocumentListCriteria(perPage: 10));

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $standaloneVersionQueries = collect($queries)->filter(
        fn (array $query): bool => str_starts_with(ltrim((string) $query['query']), 'select * from "document_versions"'),
    );

    expect($page->total())->toBe(3)
        ->and($queries)->not->toBeEmpty()
        ->and($standaloneVersionQueries)->toBeEmpty();
});
