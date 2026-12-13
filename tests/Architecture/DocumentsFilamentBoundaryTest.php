<?php

use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentDetailReader;
use App\Domains\Documents\Services\DocumentFileStorage;
use App\Domains\Documents\Services\DocumentListReader;
use App\Domains\Documents\Services\DocumentVersionDownload;
use App\Domains\Documents\Services\DocumentVersionHistoryReader;
use App\Filament\Pages\DocumentsPage;
use App\Filament\Pages\ViewDocumentPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('consomme les Readers sans dépendre des modèles Documents', function (): void {
    expect(DocumentsPage::class)
        ->toUse(DocumentListReader::class)
        ->not->toUse([
            Document::class,
            DocumentVersion::class,
            DB::class,
            Storage::class,
            DocumentFileStorage::class,
            DocumentVersionDownload::class,
        ]);

    expect(ViewDocumentPage::class)
        ->toUse([
            DocumentDetailReader::class,
            DocumentVersionHistoryReader::class,
        ])
        ->not->toUse([
            Document::class,
            DocumentVersion::class,
            DB::class,
            Storage::class,
            DocumentFileStorage::class,
            DocumentVersionDownload::class,
        ]);
});

it('ne contourne pas les Readers dans le helper de pagination', function (): void {
    expect('App\\Filament\\Pages\\Documents')
        ->not->toUse([
            Document::class,
            DocumentVersion::class,
            DB::class,
            Storage::class,
            DocumentFileStorage::class,
            DocumentVersionDownload::class,
        ]);
});
