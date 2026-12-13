<?php

use App\Domains\Documents\Data\StoredDocumentFile;
use App\Domains\Documents\Services\DocumentFileStorage;
use App\Domains\Documents\Services\DocumentStoreCompensator;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFakePresence;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

beforeEach(function (): void {
    Storage::fake('documents');
});

afterEach(function (): void {
    Storage::fake('documents');
});

function storeDocumentCompensationFile(): StoredDocumentFile
{
    return app(DocumentFileStorage::class)->store(StoreDocumentFixture::pdfUpload());
}

it('supprime le fichier quand le rollback est certain sans interroger la présence', function (): void {
    $file = storeDocumentCompensationFile();
    $presence = new StoreDocumentFakePresence(false);
    $compensator = new DocumentStoreCompensator(app(DocumentFileStorage::class), $presence);

    $compensator->compensate($file, false);

    expect($presence->calls)->toBe(0)
        ->and(Storage::disk('documents')->exists($file->storagePath))->toBeFalse();
});

it('conserve le fichier quand la version est retrouvée après un commit ambigu', function (): void {
    $file = storeDocumentCompensationFile();
    $presence = new StoreDocumentFakePresence(true);
    $compensator = new DocumentStoreCompensator(app(DocumentFileStorage::class), $presence);

    $compensator->compensate($file, true);

    expect($presence->calls)->toBe(1)
        ->and(Storage::disk('documents')->exists($file->storagePath))->toBeTrue();
});

it('conserve le fichier quand la vérification est impossible', function (): void {
    $file = storeDocumentCompensationFile();
    $presence = new StoreDocumentFakePresence(null);
    $compensator = new DocumentStoreCompensator(app(DocumentFileStorage::class), $presence);

    $compensator->compensate($file, true);

    expect($presence->calls)->toBe(1)
        ->and(Storage::disk('documents')->exists($file->storagePath))->toBeTrue();
});

it('supprime le fichier quand son absence est confirmée', function (): void {
    $file = storeDocumentCompensationFile();
    $presence = new StoreDocumentFakePresence(false);
    $compensator = new DocumentStoreCompensator(app(DocumentFileStorage::class), $presence);

    $compensator->compensate($file, true);

    expect($presence->calls)->toBe(1)
        ->and(Storage::disk('documents')->exists($file->storagePath))->toBeFalse();
});

it('ne propage pas un échec de suppression physique et le journalise sans chemin', function (): void {
    $file = storeDocumentCompensationFile();
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->once()->andThrow(new RuntimeException('échec suppression'));
    Storage::set('documents', $disk);

    $presence = new StoreDocumentFakePresence(false);
    $compensator = new DocumentStoreCompensator(app(DocumentFileStorage::class), $presence);

    Log::spy();

    $compensator->compensate($file, false);

    expect($presence->calls)->toBe(0);

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(function (string $message, array $context) use ($file): bool {
            expect($message)->toBe('documents.store.compensation_failed')
                ->and($context['storage_operation_id'])->toBe($file->storageOperationId)
                ->and($context['exception'])->toBe(RuntimeException::class)
                ->and((string) json_encode($context))
                ->not->toContain($file->storagePath)
                ->not->toContain($file->storageName);

            return true;
        });
});
