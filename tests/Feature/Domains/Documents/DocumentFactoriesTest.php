<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('génère un document cohérent avec ses contraintes', function (): void {
    $document = Document::factory()->create();

    expect(DB::table('clients')->where('id', $document->client_id)->exists())->toBeTrue()
        ->and($document->category_id)->not->toBeNull()
        ->and($document->category?->code)->toBe('plan')
        ->and($document->category?->name)->toBe('Plan')
        ->and($document->original_name)->toEndWith('.pdf')
        ->and($document->mime_type)->toBe('application/pdf')
        ->and($document->status)->toBe('draft')
        ->and($document->created_by_user_id)->toBeNull();
});

it('ne crée aucune catégorie en base lors d’un make en mémoire', function (): void {
    $categoryCount = DocumentCategory::query()->count();
    $document = Document::factory()->make([
        'client_id' => 1,
        'type' => 'contrat',
    ]);

    expect($document->category_id)->toBeNull()
        ->and(DocumentCategory::query()->count())->toBe($categoryCount)
        ->and(Document::query()->whereKey($document->getKey())->exists())->toBeFalse();
});

it('rattache la catégorie générée au moment de la persistance', function (): void {
    $document = Document::factory()->create(['type' => 'contrat']);
    $second = Document::factory()->create(['type' => 'contrat']);

    expect($document->category_id)->not->toBeNull()
        ->and($document->category?->code)->toBe('contrat')
        ->and($document->category?->name)->toBe('Contrat')
        ->and($second->category_id)->toBe($document->category_id)
        ->and(DocumentCategory::query()->where('code', 'contrat')->count())->toBe(1);
});

it('expose les états actif et archivé du document', function (): void {
    $active = Document::factory()->active()->create();
    $archived = Document::factory()->archived()->create();

    expect($active->status)->toBe('active')
        ->and($archived->status)->toBe('archived');
});

it('permet de rattacher un document à un client et à un créateur', function (): void {
    $client = Client::factory()->create();
    $user = User::factory()->create();

    $document = Document::factory()->forClient($client->id)->createdBy($user)->create();

    expect($document->client_id)->toBe($client->id)
        ->and($document->created_by_user_id)->toBe($user->id);
});

it('génère une version cohérente avec ses contraintes de stockage', function (): void {
    $version = DocumentVersion::factory()->create();
    $document = $version->document;

    expect($version->version_number)->toBe(1)
        ->and($version->original_name)->not->toBeEmpty()
        ->and($version->original_name)->toEndWith('.pdf')
        ->and($version->size_bytes)->toBeGreaterThan(0)
        ->and($version->checksum_sha256)->toMatch('/^[a-f0-9]{64}$/')
        ->and(Str::isUuid($version->storage_operation_id))->toBeTrue()
        ->and($version->storage_name)->toStartWith('1-')
        ->and($version->storage_path)->not->toStartWith('/')
        ->and($version->storage_path)->toStartWith((string) $document->id.'/')
        ->and($version->storage_path)->toEndWith($version->storage_name)
        ->and($version->storage_name)->not->toContain($document->original_name)
        ->and($version->mime_type)->toBe('application/pdf')
        ->and($version->uploaded_by_user_id)->toBeNull()
        ->and($version->issued_at)->toBeNull();
});

it('expose les états initial et suivant des versions', function (): void {
    $document = Document::factory()->create();
    $initial = DocumentVersion::factory()->forDocument($document)->initial()->create();
    $next = DocumentVersion::factory()->forDocument($document)->next()->create();

    expect($initial->version_number)->toBe(1)
        ->and($initial->storage_name)->toStartWith('1-')
        ->and($next->version_number)->toBe(2)
        ->and($next->storage_name)->toStartWith('2-');
});

it('permet d associer ou non un utilisateur à une version', function (): void {
    $user = User::factory()->create();
    $withUser = DocumentVersion::factory()->uploadedBy($user)->create();
    $withoutUser = DocumentVersion::factory()->withoutUploader()->create();

    expect($withUser->uploaded_by_user_id)->toBe($user->id)
        ->and($withoutUser->uploaded_by_user_id)->toBeNull();
});

it('génère une version émise avec une date d émission', function (): void {
    $version = DocumentVersion::factory()->issued()->create();

    expect($version->issued_at)->not->toBeNull();
});
