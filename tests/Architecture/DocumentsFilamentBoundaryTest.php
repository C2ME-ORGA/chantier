<?php

use App\Domains\Documents\Actions\CreateDocumentCategory;
use App\Domains\Documents\Actions\DeleteDocumentCategory;
use App\Domains\Documents\Actions\StoreDocument;
use App\Domains\Documents\Actions\StoreDocumentVersion;
use App\Domains\Documents\Actions\UpdateDocumentAlertSettings;
use App\Domains\Documents\Actions\UpdateDocumentCategory;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentAlertRule;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentAlertRecipientDirectory;
use App\Domains\Documents\Services\DocumentAlertSettingsReader;
use App\Domains\Documents\Services\DocumentCategoryListReader;
use App\Domains\Documents\Services\DocumentDetailReader;
use App\Domains\Documents\Services\DocumentFileStorage;
use App\Domains\Documents\Services\DocumentListReader;
use App\Domains\Documents\Services\DocumentVersionDownload;
use App\Domains\Documents\Services\DocumentVersionHistoryReader;
use App\Filament\Pages\DocumentAlertSettingsPage;
use App\Filament\Pages\DocumentCategoriesPage;
use App\Filament\Pages\DocumentsPage;
use App\Filament\Pages\ViewDocumentPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('consomme les Readers sans dépendre des modèles Documents', function (): void {
    expect(DocumentsPage::class)
        ->toUse([
            DocumentListReader::class,
            StoreDocument::class,
        ])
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
            StoreDocumentVersion::class,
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
            DocumentCategory::class,
            DocumentVersion::class,
            DB::class,
            Storage::class,
            DocumentFileStorage::class,
            DocumentVersionDownload::class,
        ]);
});

it('administre les catégories via les Readers et Actions du domaine sans utiliser les modèles', function (): void {
    expect(DocumentCategoriesPage::class)
        ->toUse([
            DocumentCategoryListReader::class,
            CreateDocumentCategory::class,
            UpdateDocumentCategory::class,
            DeleteDocumentCategory::class,
        ])
        ->not->toUse([
            DocumentCategory::class,
            Document::class,
            DB::class,
            Storage::class,
        ]);
});

it('configure les alertes via les Services et Actions du domaine sans utiliser les modèles', function (): void {
    expect(DocumentAlertSettingsPage::class)
        ->toUse([
            DocumentAlertSettingsReader::class,
            DocumentAlertRecipientDirectory::class,
            UpdateDocumentAlertSettings::class,
        ])
        ->not->toUse([
            DocumentAlertSetting::class,
            DocumentAlertRule::class,
            DocumentCategory::class,
            Document::class,
            DB::class,
            Storage::class,
        ]);
});
