<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Data\DocumentDetail;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentDetailReader;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

it('retourne le détail et la dernière version la plus élevée', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');
    $uploader = User::factory()->create();

    $client = Client::factory()->create();
    $document = Document::factory()->forClient($client->id)->create([
        'title' => 'Dossier principal',
        'original_name' => 'dossier.pdf',
        'description' => 'Description du dossier',
        'type' => 'contrat',
        'status' => 'active',
    ]);

    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 1,
        'original_name' => 'dossier-v1.pdf',
        'uploaded_by_user_id' => $actor->id,
    ]);
    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 3,
        'original_name' => 'dossier-v3.pdf',
        'uploaded_by_user_id' => $uploader->id,
    ]);
    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 2,
        'original_name' => 'dossier-v2.pdf',
        'uploaded_by_user_id' => $actor->id,
    ]);

    $detail = app(DocumentDetailReader::class)->read($actor, $document->id);

    expect($detail)->toBeInstanceOf(DocumentDetail::class)
        ->and($detail->id)->toBe($document->id)
        ->and($detail->clientId)->toBe($client->id)
        ->and($detail->title)->toBe('Dossier principal')
        ->and($detail->description)->toBe('Description du dossier')
        ->and($detail->categoryId)->toBe($document->category_id)
        ->and($detail->categoryName)->toBe('Contrat')
        ->and($detail->categoryCode)->toBe('contrat')
        ->and($detail->categoryIsActive)->toBeTrue()
        ->and($detail->type)->toBe('contrat')
        ->and($detail->status)->toBe('active')
        ->and($detail->originalName)->toBe('dossier.pdf')
        ->and($detail->mimeType)->toBe('application/pdf')
        ->and($detail->versionsCount)->toBe(3)
        ->and($detail->latestVersion?->versionNumber)->toBe(3)
        ->and($detail->latestVersion?->originalName)->toBe('dossier-v3.pdf')
        ->and($detail->latestVersion?->uploadedByUserId)->toBe($uploader->id)
        ->and(get_object_vars($detail))->not->toHaveKey('storage_path')
        ->and(get_object_vars($detail->latestVersion))->not->toHaveKey('storage_path')
        ->and(get_object_vars($detail->latestVersion))->not->toHaveKey('storage_name')
        ->and(get_object_vars($detail->latestVersion))->not->toHaveKey('storage_operation_id');
});

it('laisse l auteur du dernier dépôt vide lorsque la dernière version n a pas de déposant', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $document = Document::factory()->create();
    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 1,
        'uploaded_by_user_id' => null,
    ]);

    $detail = app(DocumentDetailReader::class)->read($actor, $document->id);

    expect($detail)->toBeInstanceOf(DocumentDetail::class)
        ->and($detail->latestVersion)->not->toBeNull()
        ->and($detail->latestVersion?->uploadedByUserId)->toBeNull();
});

it('refuse le détail sans la permission documents.documents.view', function (): void {
    $actor = User::factory()->create();
    $document = Document::factory()->create();

    expect(fn () => app(DocumentDetailReader::class)->read($actor, $document->id))
        ->toThrow(AuthorizationException::class);
});

it('refuse le détail avec uniquement la permission d historique', function (): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo('documents.versions.view');

    $document = Document::factory()->create();

    expect(fn () => app(DocumentDetailReader::class)->read($actor, $document->id))
        ->toThrow(AuthorizationException::class);
});

it('expose le nom d’une catégorie désactivée et le fallback type sans catégorie', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $inactive = DocumentCategory::factory()->create([
        'code' => 'ancien',
        'name' => 'Ancien type',
        'is_active' => false,
    ]);
    $document = Document::factory()->forCategory($inactive)->create();

    $detail = app(DocumentDetailReader::class)->read($actor, $document->id);

    expect($detail?->categoryName)->toBe('Ancien type')
        ->and($detail?->categoryIsActive)->toBeFalse();

    $legacy = Document::factory()->create(['type' => 'legacy_type']);
    $legacy->forceFill(['category_id' => null])->save();

    $legacyDetail = app(DocumentDetailReader::class)->read($actor, $legacy->id);

    expect($legacyDetail?->categoryId)->toBeNull()
        ->and($legacyDetail?->categoryName)->toBeNull()
        ->and($legacyDetail?->type)->toBe('legacy_type');
});

it('retourne null pour un document inexistant', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    expect(app(DocumentDetailReader::class)->read($actor, 999999))->toBeNull();
});

it('représente explicitement un document sans version', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole('DIR');

    $document = Document::factory()->create();

    $detail = app(DocumentDetailReader::class)->read($actor, $document->id);

    expect($detail)->toBeInstanceOf(DocumentDetail::class)
        ->and($detail->versionsCount)->toBe(0)
        ->and($detail->latestVersion)->toBeNull();
});
