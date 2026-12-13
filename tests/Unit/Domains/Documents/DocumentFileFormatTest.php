<?php

use App\Domains\Documents\Data\DocumentFileFormat;

it('expose les cinq formats documentaires autorisés', function (): void {
    expect(DocumentFileFormat::cases())->toHaveCount(5)
        ->and(array_map(
            static fn (DocumentFileFormat $format): string => $format->value,
            DocumentFileFormat::cases(),
        ))->toBe([
            'pdf',
            'jpg',
            'png',
            'docx',
            'xlsx',
        ]);
});

it('associe chaque format à son type MIME canonique', function (): void {
    expect(DocumentFileFormat::Pdf->mimeType())->toBe('application/pdf')
        ->and(DocumentFileFormat::Jpeg->mimeType())->toBe('image/jpeg')
        ->and(DocumentFileFormat::Png->mimeType())->toBe('image/png')
        ->and(DocumentFileFormat::Docx->mimeType())->toBe('application/vnd.openxmlformats-officedocument.wordprocessingml.document')
        ->and(DocumentFileFormat::Xlsx->mimeType())->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('associe chaque format à son extension de stockage', function (): void {
    expect(DocumentFileFormat::storageExtensions())->toBe([
        'pdf',
        'jpg',
        'png',
        'docx',
        'xlsx',
    ]);

    foreach (DocumentFileFormat::cases() as $format) {
        expect(DocumentFileFormat::fromStorageExtension($format->storageExtension()))->toBe($format);
    }

    expect(DocumentFileFormat::fromStorageExtension('JPG'))->toBe(DocumentFileFormat::Jpeg)
        ->and(DocumentFileFormat::fromStorageExtension('JPEG'))->toBeNull()
        ->and(DocumentFileFormat::fromStorageExtension('unknown'))->toBeNull();
});

it('accepte uniquement les extensions client prévues pour chaque format', function (): void {
    expect(DocumentFileFormat::Pdf->acceptedClientExtensions())->toBe(['pdf'])
        ->and(DocumentFileFormat::Jpeg->acceptedClientExtensions())->toBe(['jpg', 'jpeg'])
        ->and(DocumentFileFormat::Png->acceptedClientExtensions())->toBe(['png'])
        ->and(DocumentFileFormat::Docx->acceptedClientExtensions())->toBe(['docx'])
        ->and(DocumentFileFormat::Xlsx->acceptedClientExtensions())->toBe(['xlsx']);
});

it('identifie les formats OOXML', function (): void {
    expect(DocumentFileFormat::Docx->isOoxml())->toBeTrue()
        ->and(DocumentFileFormat::Xlsx->isOoxml())->toBeTrue()
        ->and(DocumentFileFormat::Pdf->isOoxml())->toBeFalse()
        ->and(DocumentFileFormat::Jpeg->isOoxml())->toBeFalse()
        ->and(DocumentFileFormat::Png->isOoxml())->toBeFalse();
});
