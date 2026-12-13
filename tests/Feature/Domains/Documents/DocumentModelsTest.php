<?php

use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use Carbon\CarbonInterface;

it('expose la relation entre un document et ses versions', function (): void {
    $document = Document::factory()->create();
    $version = DocumentVersion::factory()->forDocument($document)->initial()->create();

    expect($document->fresh()->versions->first()->is($version))->toBeTrue()
        ->and($version->document->is($document))->toBeTrue();
});

it('caste les attributs numériques et la date d émission d une version', function (): void {
    $version = DocumentVersion::factory()->issued()->create();

    expect($version->version_number)->toBeInt()
        ->and($version->size_bytes)->toBeInt()
        ->and($version->issued_at)->toBeInstanceOf(CarbonInterface::class);
});

it('conserve un nom original distinct pour chaque version d un document', function (): void {
    $document = Document::factory()->create(['original_name' => 'contrat.pdf']);

    $initial = DocumentVersion::factory()
        ->forDocument($document)
        ->create(['original_name' => 'contrat.pdf']);
    $next = DocumentVersion::factory()
        ->forDocument($document)
        ->next()
        ->create(['original_name' => 'contrat-modifie.pdf']);

    expect($initial->fresh()->original_name)->toBe('contrat.pdf')
        ->and($next->fresh()->original_name)->toBe('contrat-modifie.pdf')
        ->and($document->fresh()->original_name)->toBe('contrat.pdf');
});

it('ne déclare aucune relation client sur les modèles Documents', function (): void {
    expect(method_exists(Document::class, 'client'))->toBeFalse()
        ->and(method_exists(DocumentVersion::class, 'client'))->toBeFalse();
});

it('ne dépend pas du domaine Clients dans les modèles Documents', function (): void {
    expect('App\Domains\Documents\Models')->not->toUse('App\Domains\Clients');
});
