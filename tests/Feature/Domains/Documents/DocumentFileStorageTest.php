<?php

use App\Domains\Documents\Services\DocumentFileStorage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToReadFile;

beforeEach(function (): void {
    Storage::fake('documents');
});

afterEach(function (): void {
    Storage::fake('documents');
});

function c2meDocumentPdfBytes(): string
{
    return c2meDocumentRepresentativePdfBytes();
}

function c2meDocumentMinimalPdfBytes(): string
{
    return c2meDocumentBuildPdf([
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>',
    ]);
}

function c2meDocumentRepresentativePdfBytes(): string
{
    $firstContent = 'BT /F1 12 Tf 72 720 Td (Document valide) Tj ET';
    $secondContent = '0 0 100 100 re S';

    return c2meDocumentBuildPdf([
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 6 0 R >> >> /Contents 5 0 R >>',
        4 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 7 0 R >>',
        5 => '<< /Length '.strlen($firstContent)." >>\nstream\n".$firstContent."\nendstream",
        6 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        7 => '<< /Length '.strlen($secondContent)." >>\nstream\n".$secondContent."\nendstream",
    ]);
}

/**
 * @param  array<int, string>  $objects
 */
function c2meDocumentPdfWithInvalidStartXref(): string
{
    $pdf = c2meDocumentMinimalPdfBytes();

    return preg_replace('/startxref\s+\d+/', 'startxref 999999', $pdf, 1) ?? $pdf;
}

function c2meDocumentXrefStreamPdfBytes(): string
{
    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>',
    ];

    $pdf = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];

    foreach ($objects as $number => $body) {
        $offsets[$number] = strlen($pdf);
        $pdf .= $number." 0 obj\n".$body."\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $entries = chr(0).pack('N', 0).pack('n', 65535);

    foreach ([1, 2, 3] as $number) {
        $entries .= chr(1).pack('N', $offsets[$number]).pack('n', 0);
    }

    $entries .= chr(1).pack('N', $xrefOffset).pack('n', 0);
    $compressed = gzcompress($entries, 9);

    $dictionary = '<< /Type /XRef /Size 5 /W [1 4 2] /Root 1 0 R'
        .' /Length '.strlen($compressed).' /Filter /FlateDecode >>';

    $pdf .= "4 0 obj\n".$dictionary."\nstream\n".$compressed."\nendstream\nendobj\n";
    $pdf .= "startxref\n".$xrefOffset."\n%%EOF\n";

    return $pdf;
}

function c2meDocumentObjectStreamPdfBytes(): string
{
    $catalog = '<< /Type /Catalog /Pages 2 0 R >>';
    $pages = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
    $page = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>';

    $secondOffset = strlen($catalog) + 1;
    $thirdOffset = $secondOffset + strlen($pages) + 1;
    $header = '1 0 2 '.$secondOffset.' 3 '.$thirdOffset.' ';
    $objectStreamData = $header.$catalog.' '.$pages.' '.$page;
    $compressedObjectStream = gzcompress($objectStreamData, 9);

    $objectStreamDictionary = '<< /Type /ObjStm /N 3 /First '.strlen($header)
        .' /Length '.strlen($compressedObjectStream).' /Filter /FlateDecode >>';

    $pdf = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
    $objectStreamOffset = strlen($pdf);
    $pdf .= "5 0 obj\n".$objectStreamDictionary."\nstream\n".$compressedObjectStream."\nendstream\nendobj\n";

    $xrefOffset = strlen($pdf);
    $entries = chr(0).pack('N', 0).pack('n', 65535);
    $entries .= chr(2).pack('N', 5).pack('n', 0);
    $entries .= chr(2).pack('N', 5).pack('n', 1);
    $entries .= chr(2).pack('N', 5).pack('n', 2);
    $entries .= chr(1).pack('N', $xrefOffset).pack('n', 0);
    $entries .= chr(1).pack('N', $objectStreamOffset).pack('n', 0);
    $compressedXref = gzcompress($entries, 9);

    $xrefDictionary = '<< /Type /XRef /Size 6 /W [1 4 2] /Root 1 0 R'
        .' /Length '.strlen($compressedXref).' /Filter /FlateDecode >>';

    $pdf .= "4 0 obj\n".$xrefDictionary."\nstream\n".$compressedXref."\nendstream\nendobj\n";
    $pdf .= "startxref\n".$xrefOffset."\n%%EOF\n";

    return $pdf;
}

function c2meDocumentIncrementalPdfBytes(): string
{
    $pdf = c2meDocumentMinimalPdfBytes();

    if (preg_match('/startxref\s+(\d+)/', $pdf, $matches) !== 1) {
        throw new RuntimeException('Fixture PDF sans startxref.');
    }

    $previousXref = (int) $matches[1];
    $pdf .= "\n";
    $objectOffset = strlen($pdf);
    $pdf .= "4 0 obj\n<< /Type /Metadata /Subtype /XML >>\nendobj\n";
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 1\n0000000000 65535 f \n4 1\n"
        .sprintf("%010d 00000 n \n", $objectOffset);
    $pdf .= "trailer\n<< /Size 5 /Prev ".$previousXref." >>\nstartxref\n".$xrefOffset."\n%%EOF\n";

    return $pdf;
}

function c2meDocumentPdfWithUnsupportedFilter(): string
{
    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>',
    ];

    $pdf = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];

    foreach ($objects as $number => $body) {
        $offsets[$number] = strlen($pdf);
        $pdf .= $number." 0 obj\n".$body."\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $entries = chr(0).pack('N', 0).pack('n', 65535);

    foreach ([1, 2, 3] as $number) {
        $entries .= chr(1).pack('N', $offsets[$number]).pack('n', 0);
    }

    $entries .= chr(1).pack('N', $xrefOffset).pack('n', 0);
    $encoded = strtoupper(bin2hex($entries)).'>';
    $dictionary = '<< /Type /XRef /Size 5 /W [1 4 2] /Root 1 0 R'
        .' /Length '.strlen($encoded).' /Filter /ASCIIHexDecode >>';

    $pdf .= "4 0 obj\n".$dictionary."\nstream\n".$encoded."\nendstream\nendobj\n";
    $pdf .= "startxref\n".$xrefOffset."\n%%EOF\n";

    return $pdf;
}

function c2meDocumentPdfWithoutCatalog(): string
{
    return c2meDocumentBuildPdf([
        1 => '<< /Type /Pages /Kids [2 0 R] /Count 1 >>',
        2 => '<< /Type /Page /Parent 1 0 R /MediaBox [0 0 612 792] >>',
    ]);
}

function c2meDocumentPdfWithWrongObjectGeneration(): string
{
    return str_replace('/Root 1 0 R', '/Root 1 1 R', c2meDocumentMinimalPdfBytes());
}

function c2meDocumentPdfWithWrongObjectOffset(): string
{
    $pdf = c2meDocumentMinimalPdfBytes();

    return preg_replace(
        '/0000000000 65535 f \n(\d{10}) 00000 n/',
        "0000000000 65535 f \n0000000001 00000 n",
        $pdf,
        1,
    ) ?? $pdf;
}

function c2meDocumentPdfWithCyclicPrev(): string
{
    $pdf = c2meDocumentMinimalPdfBytes();

    if (preg_match('/startxref\s+(\d+)/', $pdf, $matches) !== 1) {
        throw new RuntimeException('Fixture PDF sans startxref.');
    }

    return str_replace(
        'trailer'."\n".'<< /Size',
        'trailer'."\n".'<< /Prev '.$matches[1].' /Size',
        $pdf,
    );
}

function c2meDocumentPdfWithCyclicPageTree(): string
{
    return c2meDocumentBuildPdf([
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [2 0 R] /Count 1 >>',
    ]);
}

function c2meDocumentBuildPdf(array $objects): string
{
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];

    foreach ($objects as $number => $body) {
        $offsets[$number] = strlen($pdf);
        $pdf .= $number." 0 obj\n".$body."\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $maxObject = max(array_keys($objects));
    $pdf .= 'xref'."\n".'0 '.($maxObject + 1)."\n";
    $pdf .= "0000000000 65535 f \n";

    for ($number = 1; $number <= $maxObject; $number++) {
        $pdf .= isset($offsets[$number])
            ? sprintf("%010d 00000 n \n", $offsets[$number])
            : "0000000000 65535 f \n";
    }

    $pdf .= 'trailer'."\n".'<< /Size '.($maxObject + 1).' /Root 1 0 R >>'."\n";
    $pdf .= 'startxref'."\n".$xrefOffset."\n%%EOF\n";

    return $pdf;
}

function c2meDocumentJpegBytes(): string
{
    $bytes = base64_decode(
        '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gODUK/9sAQwAFAwQEBAMFBAQEBQUFBgcMCAcHBwcPCwsJDBEPEhIRDxERExYcFxMUGhURERghGBodHR8fHxMXIiQiHiQcHh8e/9sAQwEFBQUHBgcOCAgOHhQRFB4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4e/8AAEQgAQABAAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A+Sbaz6cVpW1n04q/bWfTitK2s+nFEZBgsbtqULaz6cVpW1n04q/bWfTitK2s+nFdEZH1+Cxu2pRtrPpxWlbWfTir1tZ9OK07az6cV0xkfX4LG7alC2s+nFaVtZ9OKv21n04rStrPpxXRGR9fgcbtqeQ21n04rStrPpxV+2s+nFaVtZ9OK+ejI/kPBY3bUoW1n04rStrPpxV+2s+nFaVtZ9OK6IyPr8FjdtShbWfTitO2s+nFXraz6cVp21n04rojI+vwWN21KFtZ9OK0raz6cVftrPpxWlbWfTiumMj6/BY3bU8gtrPpxWnbWfTir1tZ9OK07az6cV87GR/IeCxu2pQtrPpxWlbWfTir9tZ9OK0raz6cV0xkfX4LG7alC2s+nFadtZ9OKvW1n04rTtrPpxXRGR9fgsbtqULaz6cVpW1n04q/bWfTitK2s+nFdEZH1+Cxu2p5BbWfTitO2s+nFXraz6cVp21n04r56Mj+Q8DjdtShbWfTitK2s+nFX7az6cVpW1n04rojI+vwWN21KFtZ9OK07az6cVetrPpxWnbWfTiumMj6/BY3bUoW1n04rStrPpxV+2s+nFaVtZ9OK6IyPr8FjdtT/9k=',
        true,
    );

    if ($bytes === false) {
        throw new RuntimeException('Fixture JPEG invalide.');
    }

    return $bytes;
}

function c2meDocumentProgressiveJpegBytes(): string
{
    $image = imagecreatetruecolor(64, 64);

    if ($image === false) {
        throw new RuntimeException('Image GD de test indisponible.');
    }

    for ($y = 0; $y < 64; $y++) {
        for ($x = 0; $x < 64; $x++) {
            $color = imagecolorallocate($image, ($x * 4) % 256, ($y * 4) % 256, (($x + $y) * 2) % 256);

            if ($color !== false) {
                imagesetpixel($image, $x, $y, $color);
            }
        }
    }

    imageinterlace($image, true);
    ob_start();
    imagejpeg($image, null, 85);
    $bytes = ob_get_clean();
    unset($image);

    if (! is_string($bytes) || $bytes === '') {
        throw new RuntimeException('Fixture JPEG progressive invalide.');
    }

    return $bytes;
}
function c2meDocumentJpegWithUnsupportedPrecision(): string
{
    $jpeg = c2meDocumentJpegBytes();
    $sofPosition = strpos($jpeg, "\xFF\xC0");

    if ($sofPosition === false) {
        throw new RuntimeException('Fixture JPEG sans SOF0.');
    }

    return substr_replace($jpeg, "\x0C", $sofPosition + 4, 1);
}
function c2meDocumentJpegWithoutEntropy(): string
{
    $jpeg = c2meDocumentJpegBytes();
    $sosPosition = strpos($jpeg, "\xFF\xDA");

    if ($sosPosition === false) {
        throw new RuntimeException('Fixture JPEG sans SOS.');
    }

    $lengthData = unpack('nlength', substr($jpeg, $sosPosition + 2, 2));

    if ($lengthData === false) {
        throw new RuntimeException('Fixture JPEG sans longueur SOS.');
    }

    return substr($jpeg, 0, $sosPosition + 2 + (int) $lengthData['length'])."\xFF\xD9";
}

function c2meDocumentPngBytes(): string
{
    $bytes = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAXElEQVRoge3PAQnAMAAEsV+pf82TcRQCMZBv29152T3bwwRqAjWBmkBNoCZQE6gJ1ARqAjWBmkBNoCZQE6gJ1ARqAjWBmkBNoCZQE6gJ1ARqAjWBmkBNoCZQE6j9r1Ai9LpoulEAAAAASUVORK5CYII=',
        true,
    );

    if ($bytes === false) {
        throw new RuntimeException('Fixture PNG invalide.');
    }

    return $bytes;
}

/**
 * @return array{offset: int, length: int, data: string}
 */
function c2meDocumentPngChunk(string $png, string $type): array
{
    $offset = 8;
    $size = strlen($png);

    while ($offset + 12 <= $size) {
        $lengthData = unpack('Nlength', substr($png, $offset, 4));

        if ($lengthData === false) {
            break;
        }

        $length = (int) $lengthData['length'];
        $chunkType = substr($png, $offset + 4, 4);

        if ($chunkType === $type) {
            return [
                'offset' => $offset,
                'length' => $length,
                'data' => substr($png, $offset + 8, $length),
            ];
        }

        $offset += 12 + $length;
    }

    throw new RuntimeException('Chunk PNG introuvable : '.$type);
}

function c2meDocumentPngWithCorruptedChunkCrc(string $type): string
{
    $png = c2meDocumentPngBytes();
    $chunk = c2meDocumentPngChunk($png, $type);
    $crcOffset = $chunk['offset'] + 8 + $chunk['length'];
    $png[$crcOffset] = chr(ord($png[$crcOffset]) ^ 0xFF);

    return $png;
}

function c2meDocumentPngWithIdatData(string $data): string
{
    $png = c2meDocumentPngBytes();
    $chunk = c2meDocumentPngChunk($png, 'IDAT');
    $replacement = pack('N', strlen($data)).'IDAT'.$data.pack('N', crc32('IDAT'.$data));

    return substr_replace($png, $replacement, $chunk['offset'], 12 + $chunk['length']);
}

function c2meDocumentPngWithWidth(int $width): string
{
    $png = c2meDocumentPngBytes();
    $chunk = c2meDocumentPngChunk($png, 'IHDR');
    $data = substr_replace($chunk['data'], pack('N', $width), 0, 4);
    $replacement = pack('N', strlen($data)).'IHDR'.$data.pack('N', crc32('IHDR'.$data));

    return substr_replace($png, $replacement, $chunk['offset'], 12 + $chunk['length']);
}

function c2meDocumentPngWithHugeIdatLength(): string
{
    $png = c2meDocumentPngBytes();
    $chunk = c2meDocumentPngChunk($png, 'IDAT');
    $png = substr_replace($png, pack('N', 0xFFFFFFFF), $chunk['offset'], 4);

    return $png;
}

/**
 * @param  array<string, string>  $entries
 */
function c2meDocumentZipBytes(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'c2me-document-zip-');

    if ($path === false) {
        throw new RuntimeException('Fichier temporaire ZIP indisponible.');
    }

    try {
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($opened !== true) {
            throw new RuntimeException('Archive ZIP de test impossible à créer.');
        }

        try {
            foreach ($entries as $name => $content) {
                if (! $zip->addFromString($name, $content)) {
                    throw new RuntimeException('Entrée ZIP de test impossible à créer.');
                }
            }
        } finally {
            $zip->close();
        }

        $bytes = file_get_contents($path);

        if ($bytes === false) {
            throw new RuntimeException('Archive ZIP de test illisible.');
        }

        return $bytes;
    } finally {
        @unlink($path);
    }
}

/**
 * @param  array<string, string>  $extraOverrides
 * @param  array<string, string>  $extraDefaults
 */
function c2meDocumentContentTypes(
    string $mainPart,
    string $mainContentType,
    array $extraOverrides = [],
    array $extraDefaults = [],
): string {
    $defaults = array_merge([
        'rels' => 'application/vnd.openxmlformats-package.relationships+xml',
        'xml' => 'application/xml',
    ], $extraDefaults);

    $xml = '<?xml version="1.0" encoding="UTF-8"?>'
        .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';

    foreach ($defaults as $extension => $contentType) {
        $xml .= '<Default Extension="'.$extension.'" ContentType="'.$contentType.'"/>';
    }

    $xml .= '<Override PartName="/'.$mainPart.'" ContentType="'.$mainContentType.'"/>';

    foreach ($extraOverrides as $partName => $contentType) {
        $xml .= '<Override PartName="'.$partName.'" ContentType="'.$contentType.'"/>';
    }

    return $xml.'</Types>';
}

/**
 * @return array<string, string>
 */
function c2meDocumentDocxEntries(bool $withMainPart = true, bool $withMacro = false): array
{
    $entries = [
        '[Content_Types].xml' => c2meDocumentContentTypes(
            'word/document.xml',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
        ),
    ];

    if ($withMainPart) {
        $entries['word/document.xml'] = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>';
    }

    if ($withMacro) {
        $entries['word/vbaProject.bin'] = 'macro';
    }

    return $entries;
}

/**
 * @return array<string, string>
 */
function c2meDocumentXlsxEntries(bool $withMainPart = true): array
{
    $entries = [
        '[Content_Types].xml' => c2meDocumentContentTypes(
            'xl/workbook.xml',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
        ),
    ];

    if ($withMainPart) {
        $entries['xl/workbook.xml'] = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Feuille1" sheetId="1" r:id="rId1"/></sheets></workbook>';
    }

    return $entries;
}

function c2meDocumentDocxWithMainXml(string $xml): string
{
    $entries = c2meDocumentDocxEntries();
    $entries['word/document.xml'] = $xml;

    return c2meDocumentZipBytes($entries);
}

/**
 * @return array<string, string>
 */
function c2meDocumentRepresentativeDocxEntries(): array
{
    return [
        '[Content_Types].xml' => c2meDocumentContentTypes(
            'word/document.xml',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
            [
                '/docProps/core.xml' => 'application/vnd.openxmlformats-package.core-properties+xml',
                '/docProps/app.xml' => 'application/vnd.openxmlformats-officedocument.extended-properties+xml',
                '/word/styles.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml',
            ],
            [
                'rels' => 'application/vnd.openxmlformats-package.relationships+xml',
            ],
        ),
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>',
        'docProps/core.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            .'xmlns:dc="http://purl.org/dc/elements/1.1/">'
            .'<dc:title>Document de test</dc:title>'
            .'</cp:coreProperties>',
        'docProps/app.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            .'<Application>C2ME</Application>'
            .'</Properties>',
        'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body><w:p><w:r><w:t>Document de test</w:t></w:r></w:p><w:sectPr/></w:body>'
            .'</w:document>',
        'word/styles.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'
            .'</w:styles>',
        'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>',
    ];
}

/**
 * @return array<string, string>
 */
function c2meDocumentRepresentativeXlsxEntries(): array
{
    return [
        '[Content_Types].xml' => c2meDocumentContentTypes(
            'xl/workbook.xml',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
            [
                '/docProps/core.xml' => 'application/vnd.openxmlformats-package.core-properties+xml',
                '/docProps/app.xml' => 'application/vnd.openxmlformats-officedocument.extended-properties+xml',
                '/xl/worksheets/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml',
                '/xl/styles.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml',
            ],
            [
                'rels' => 'application/vnd.openxmlformats-package.relationships+xml',
            ],
        ),
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>',
        'docProps/core.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            .'xmlns:dc="http://purl.org/dc/elements/1.1/">'
            .'<dc:title>Classeur de test</dc:title>'
            .'</cp:coreProperties>',
        'docProps/app.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            .'<Application>C2ME</Application>'
            .'</Properties>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Feuille1" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Donnée</t></is></c></row></sheetData>'
            .'</worksheet>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'</styleSheet>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>',
    ];
}

/**
 * @param  array<string, string>  $extraEntries
 */
function c2meDocumentDocxWithRelationships(string $relationships, array $extraEntries = []): string
{
    $entries = c2meDocumentRepresentativeDocxEntries();
    $entries['word/_rels/document.xml.rels'] = $relationships;

    return c2meDocumentZipBytes(array_merge($entries, $extraEntries));
}

function c2meDocumentRelationships(string $relationships): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .$relationships
        .'</Relationships>';
}

function c2meDocumentUpload(string $name, string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

function c2meDocumentStorage(int $maxFileSizeBytes = DocumentFileStorage::MAX_FILE_SIZE_BYTES): DocumentFileStorage
{
    return new DocumentFileStorage($maxFileSizeBytes);
}

dataset('valid documents', [
    'pdf' => ['document.pdf', c2meDocumentPdfBytes(), 'application/pdf', 'pdf'],
    'jpeg' => ['document.jpg', c2meDocumentJpegBytes(), 'image/jpeg', 'jpg'],
    'png' => ['document.png', c2meDocumentPngBytes(), 'image/png', 'png'],
]);

dataset('valid ooxml documents', [
    'docx' => [
        'document.docx',
        c2meDocumentZipBytes(c2meDocumentRepresentativeDocxEntries()),
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'docx',
    ],
    'xlsx' => [
        'document.xlsx',
        c2meDocumentZipBytes(c2meDocumentRepresentativeXlsxEntries()),
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xlsx',
    ],
]);

it('stocke un fichier valide et retourne des métadonnées cohérentes', function (
    string $name,
    string $content,
    string $mimeType,
    string $extension,
): void {
    $stored = c2meDocumentStorage()->store(c2meDocumentUpload($name, $content));

    expect($stored->storageOperationId)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and($stored->storageName)->toMatch('/^[0-9a-f]{32}\.'.preg_quote($extension, '/').'$/')
        ->and($stored->storagePath)->toBe($stored->storageOperationId.'/'.$stored->storageName)
        ->and($stored->originalName)->toBe($name)
        ->and($stored->mimeType)->toBe($mimeType)
        ->and($stored->sizeBytes)->toBe(strlen($content))
        ->and($stored->checksumSha256)->toMatch('/^[a-f0-9]{64}$/')
        ->and($stored->checksumSha256)->toBe(hash('sha256', $content))
        ->and(Storage::disk('documents')->exists($stored->storagePath))->toBeTrue()
        ->and(Storage::disk('documents')->get($stored->storagePath))->toBe($content);
})->with('valid documents');

it('stocke un fichier OOXML valide et retourne le type MIME canonique', function (
    string $name,
    string $content,
    string $mimeType,
    string $extension,
): void {
    $stored = c2meDocumentStorage()->store(c2meDocumentUpload($name, $content));

    expect($stored->mimeType)->toBe($mimeType)
        ->and($stored->storageName)->toEndWith('.'.$extension)
        ->and($stored->sizeBytes)->toBe(strlen($content))
        ->and($stored->checksumSha256)->toBe(hash('sha256', $content))
        ->and(Storage::disk('documents')->exists($stored->storagePath))->toBeTrue();
})->with('valid ooxml documents');

it('accepte une relation externe hypertexte HTTP ou HTTPS dans un DOCX', function (string $target): void {
    $content = c2meDocumentDocxWithRelationships(c2meDocumentRelationships(
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="'.$target.'" TargetMode="External"/>',
    ));

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.docx', $content));

    expect($stored->mimeType)->toBe('application/vnd.openxmlformats-officedocument.wordprocessingml.document');
})->with([
    'http' => ['http://example.test/document'],
    'https' => ['https://example.test/document'],
]);

it('accepte une cible interne OOXML valide', function (string $target): void {
    $extraEntries = match ($target) {
        '../media/image1.png' => ['media/image1.png' => c2meDocumentPngBytes()],
        'media/image1.png' => ['word/media/image1.png' => c2meDocumentPngBytes()],
        default => [],
    };

    $content = c2meDocumentDocxWithRelationships(
        c2meDocumentRelationships(
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="'.$target.'"/>',
        ),
        $extraEntries,
    );

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.docx', $content));

    expect($stored->mimeType)->toBe('application/vnd.openxmlformats-officedocument.wordprocessingml.document');
})->with([
    'parent relative' => ['../media/image1.png'],
    'simple relative' => ['media/image1.png'],
    'absolute package' => ['/word/document.xml'],
    'fragment' => ['#ancre'],
]);

it('refuse une cible interne OOXML de type chemin réseau', function (string $target): void {
    $content = c2meDocumentDocxWithRelationships(c2meDocumentRelationships(
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="'.$target.'"/>',
    ));

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', $content),
    ))->toThrow(ValidationException::class);
})->with([
    'UNC slash' => ['//serveur/partage/image.png'],
    'UNC backslash' => ['\\\\serveur\\partage\\image.png'],
    'encoded slash' => ['%2f%2fserveur/partage/image.png'],
    'encoded backslash' => ['%5c%5cserveur%5cpartage%5cimage.png'],
    'double encoded slash' => ['%252f%252fserveur/partage/image.png'],
]);

it('refuse une relation externe vers un fichier local', function (string $target): void {
    $content = c2meDocumentDocxWithRelationships(c2meDocumentRelationships(
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="'.$target.'" TargetMode="External"/>',
    ));

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', $content),
    ))->toThrow(ValidationException::class);
})->with([
    'URI file' => ['file:///etc/passwd'],
    'chemin Windows' => ['C:\\secret.txt'],
]);

it('refuse une relation OLE OOXML sans entrée incorporée', function (): void {
    $content = c2meDocumentDocxWithRelationships(c2meDocumentRelationships(
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/oleObject" Target="embeddings/oleObject1.bin"/>',
    ));

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', $content),
    ))->toThrow(ValidationException::class);
});

it('refuse une entrée OOXML embeddings sans relation OLE', function (): void {
    $entries = c2meDocumentRepresentativeDocxEntries();
    $entries['word/embeddings/oleObject1.bin'] = 'objet incorporé';

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', c2meDocumentZipBytes($entries)),
    ))->toThrow(ValidationException::class);
});

it('refuse une relation OOXML malformée ou interdite', function (string $relationships): void {
    $content = c2meDocumentDocxWithRelationships(c2meDocumentRelationships($relationships));

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', $content),
    ))->toThrow(ValidationException::class);
})->with([
    'cible absente' => ['<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"/>'],
    'type absent' => ['<Relationship Id="rId1" Target="styles.xml"/>'],
    'XML invalide' => ['<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml">'],
    'mode inconnu' => ['<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://example.test" TargetMode="Remote"/>'],
    'externe non hypertexte' => ['<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="https://example.test" TargetMode="External"/>'],
]);

it('génère des noms, chemins et identifiants différents à chaque stockage', function (): void {
    $service = c2meDocumentStorage();
    $content = c2meDocumentPdfBytes();

    $first = $service->store(c2meDocumentUpload('document.pdf', $content));
    $second = $service->store(c2meDocumentUpload('document.pdf', $content));

    expect($first->storageOperationId)->not->toBe($second->storageOperationId)
        ->and($first->storageName)->not->toBe($second->storageName)
        ->and($first->storagePath)->not->toBe($second->storagePath);
});

it('nettoie le nom original sans l’utiliser dans le chemin physique', function (): void {
    $stored = c2meDocumentStorage()->store(
        c2meDocumentUpload('../dossier/plan.pdf', c2meDocumentPdfBytes()),
    );

    expect($stored->originalName)->toBe('plan.pdf')
        ->and($stored->storagePath)->not->toContain('plan')
        ->and($stored->storageName)->not->toContain('plan');
});

it('supprime les caractères de contrôle du nom original', function (): void {
    $stored = c2meDocumentStorage()->store(
        c2meDocumentUpload("plan\x00\x1F.pdf", c2meDocumentPdfBytes()),
    );

    expect($stored->originalName)->toBe('plan.pdf');
});

it('refuse un nom original de plus de 255 octets', function (): void {
    $name = str_repeat('a', 252).'.pdf';

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload($name, c2meDocumentPdfBytes()),
    ))->toThrow(ValidationException::class);
});

it('refuse un nom original en UTF-8 invalide', function (): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload("\xFF.pdf", c2meDocumentPdfBytes()),
    ))->toThrow(ValidationException::class);
});

it('refuse un fichier vide', function (): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.pdf', ''),
    ))->toThrow(ValidationException::class);
});

it('expose la limite de production de 25 MiB', function (): void {
    expect(DocumentFileStorage::MAX_FILE_SIZE_BYTES)->toBe(26_214_400);
});

it('accepte exactement la taille maximale et refuse un octet de plus', function (): void {
    $content = c2meDocumentMinimalPdfBytes();
    $limit = strlen($content);
    $service = c2meDocumentStorage($limit);

    $stored = $service->store(c2meDocumentUpload('document.pdf', $content));

    expect($stored->sizeBytes)->toBe($limit)
        ->and($stored->checksumSha256)->toBe(hash('sha256', $content));

    expect(fn () => c2meDocumentStorage($limit - 1)->store(
        c2meDocumentUpload('document.pdf', $content),
    ))->toThrow(ValidationException::class);
});

it('refuse un upload PHP invalide', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'c2me-upload-');

    if ($path === false) {
        throw new RuntimeException('Fichier temporaire d’upload indisponible.');
    }

    file_put_contents($path, c2meDocumentPdfBytes());

    try {
        $file = new UploadedFile($path, 'document.pdf', 'application/pdf', UPLOAD_ERR_PARTIAL, true);

        expect(fn () => c2meDocumentStorage()->store($file))
            ->toThrow(ValidationException::class);
    } finally {
        @unlink($path);
    }
});

it('refuse une extension client interdite', function (string $extension): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.'.$extension, c2meDocumentPdfBytes()),
    ))->toThrow(ValidationException::class);
})->with(['exe', 'doc', 'xls', 'zip', 'docm', 'xlsm']);

it('refuse un contenu incohérent avec l’extension', function (string $name, string $content): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload($name, $content),
    ))->toThrow(ValidationException::class);
})->with([
    'texte nommé pdf' => ['document.pdf', 'ceci est un texte'],
    'png nommé pdf' => ['document.pdf', c2meDocumentPngBytes()],
    'pdf nommé png' => ['document.png', c2meDocumentPdfBytes()],
    'docx nommé xlsx' => ['document.xlsx', c2meDocumentZipBytes(c2meDocumentDocxEntries())],
    'xlsx nommé docx' => ['document.docx', c2meDocumentZipBytes(c2meDocumentXlsxEntries())],
]);

it('stocke un PDF minimal réellement structuré', function (): void {
    $content = c2meDocumentMinimalPdfBytes();

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.pdf', $content));

    expect($stored->sizeBytes)->toBe(strlen($content))
        ->and(Storage::disk('documents')->get($stored->storagePath))->toBe($content);
});

it('stocke un PDF représentatif avec plusieurs pages et flux de contenu', function (): void {
    $content = c2meDocumentRepresentativePdfBytes();

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.pdf', $content));

    expect($stored->sizeBytes)->toBe(strlen($content))
        ->and($stored->checksumSha256)->toBe(hash('sha256', $content));
});

it('stocke un PDF utilisant un xref stream compressé', function (): void {
    $content = c2meDocumentXrefStreamPdfBytes();

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.pdf', $content));

    expect($stored->sizeBytes)->toBe(strlen($content))
        ->and(Storage::disk('documents')->get($stored->storagePath))->toBe($content);
});

it('stocke un PDF utilisant des objets compressés dans un object stream', function (): void {
    $content = c2meDocumentObjectStreamPdfBytes();

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.pdf', $content));

    expect($stored->sizeBytes)->toBe(strlen($content))
        ->and(Storage::disk('documents')->get($stored->storagePath))->toBe($content);
});

it('stocke un PDF avec une révision incrémentale', function (): void {
    $content = c2meDocumentIncrementalPdfBytes();

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.pdf', $content));

    expect($stored->sizeBytes)->toBe(strlen($content))
        ->and(Storage::disk('documents')->get($stored->storagePath))->toBe($content);
});

it('refuse un PDF structurellement valide mais utilisant un filtre non pris en charge', function (): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.pdf', c2meDocumentPdfWithUnsupportedFilter()),
    ))->toThrow(ValidationException::class);
});

it('refuse un PDF malformé', function (string $content): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.pdf', $content),
    ))->toThrow(ValidationException::class);
})->with([
    'signature seule' => ['%PDF-1.4'],
    'signature et EOF sans structure' => ["%PDF-1.4\n%%EOF"],
    'startxref invalide' => [c2meDocumentPdfWithInvalidStartXref()],
    'catalogue absent' => [c2meDocumentPdfWithoutCatalog()],
    'xref tronquée' => [substr(c2meDocumentMinimalPdfBytes(), 0, -40)],
    'génération indirecte incohérente' => [c2meDocumentPdfWithWrongObjectGeneration()],
    'offset xref incohérent' => [c2meDocumentPdfWithWrongObjectOffset()],
    'chaîne /Prev cyclique' => [c2meDocumentPdfWithCyclicPrev()],
    'arborescence de pages cyclique' => [c2meDocumentPdfWithCyclicPageTree()],
]);

it('stocke un JPEG progressif valide', function (): void {
    $content = c2meDocumentProgressiveJpegBytes();

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.jpg', $content));

    expect($stored->sizeBytes)->toBe(strlen($content))
        ->and($stored->mimeType)->toBe('image/jpeg');
});

it('refuse un JPEG que le décodeur GD ne peut pas décoder en pixels', function (): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.jpg', c2meDocumentJpegWithUnsupportedPrecision()),
    ))->toThrow(ValidationException::class);
});

it('refuse un JPEG malformé', function (string $content): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.jpg', $content),
    ))->toThrow(ValidationException::class);
})->with([
    'SOI et EOI seuls' => ["\xFF\xD8\xFF\xD9"],
    'longueur de segment incohérente' => ["\xFF\xD8\xFF\xE0\x00\x10abc\xFF\xD9"],
    'frame aux dimensions nulles' => [
        "\xFF\xD8"
        ."\xFF\xC0\x00\x0B\x08\x00\x00\x00\x00\x01\x01\x11\x00"
        ."\xFF\xD9",
    ],
    'sans flux image' => [c2meDocumentJpegWithoutEntropy()],
]);

it('stocke un PNG représentatif avec CRC et flux zlib valides', function (): void {
    $content = c2meDocumentPngBytes();

    $stored = c2meDocumentStorage()->store(c2meDocumentUpload('document.png', $content));

    expect($stored->sizeBytes)->toBe(strlen($content))
        ->and($stored->checksumSha256)->toBe(hash('sha256', $content))
        ->and(Storage::disk('documents')->get($stored->storagePath))->toBe($content);
});

it('refuse un PNG malformé', function (string $content): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.png', $content),
    ))->toThrow(ValidationException::class);
})->with([
    'signature seule' => ["\x89PNG\r\n\x1a\n"],
    'tronqué' => [substr(c2meDocumentPngBytes(), 0, -12)],
    'dimensions nulles' => [c2meDocumentPngWithZeroWidth()],
    'CRC IHDR incorrect' => [c2meDocumentPngWithCorruptedChunkCrc('IHDR')],
    'CRC IDAT incorrect' => [c2meDocumentPngWithCorruptedChunkCrc('IDAT')],
    'longueur de chunk excessive' => [c2meDocumentPngWithHugeIdatLength()],
    'IDAT non décompressable' => [c2meDocumentPngWithIdatData(str_repeat("\xFF", 32))],
    'dimensions excessives' => [c2meDocumentPngWithWidth(100_000)],
]);

it('refuse un ZIP malformé ou sans partie OOXML', function (string $content): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', $content),
    ))->toThrow(ValidationException::class);
})->with([
    'zip aléatoire' => ["PK\x03\x04garbage"],
    'zip non OOXML' => [c2meDocumentZipBytes(['foo.txt' => 'contenu'])],
]);

it('refuse une macro OOXML', function (string $content): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', $content),
    ))->toThrow(ValidationException::class);
})->with([
    'partie vbaProject' => [c2meDocumentZipBytes(c2meDocumentDocxEntries(withMacro: true))],
    'type macroEnabled' => [c2meDocumentZipBytes([
        '[Content_Types].xml' => c2meDocumentContentTypes(
            'word/document.xml',
            'application/vnd.ms-word.document.macroEnabled.main+xml',
        ),
        'word/document.xml' => '<w:document/>',
    ])],
]);

it('refuse un OOXML sans partie principale', function (): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', c2meDocumentZipBytes(c2meDocumentDocxEntries(withMainPart: false))),
    ))->toThrow(ValidationException::class);
});

it('refuse une partie principale OOXML malformée', function (string $xml): void {
    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', c2meDocumentDocxWithMainXml($xml)),
    ))->toThrow(ValidationException::class);
})->with([
    'XML non fermé' => [
        '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>',
    ],
    'racine incohérente' => [
        '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="F" sheetId="1"/></sheets></workbook>',
    ],
    'DOCTYPE interdit' => [
        '<?xml version="1.0"?><!DOCTYPE w:document><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>',
    ],
    'ENTITY interdite' => [
        '<?xml version="1.0"?><!DOCTYPE w:document [<!ENTITY xxe "valeur">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>',
    ],
]);

it('refuse une partie principale OOXML trop volumineuse', function (): void {
    $xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
        .str_repeat('A', 10_485_761)
        .'</w:body></w:document>';

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', c2meDocumentDocxWithMainXml($xml)),
    ))->toThrow(ValidationException::class);
});

it('refuse un OOXML avec un type principal incohérent', function (): void {
    $content = c2meDocumentZipBytes([
        '[Content_Types].xml' => c2meDocumentContentTypes(
            'xl/workbook.xml',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
        ),
        'word/document.xml' => '<w:document/>',
    ]);

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', $content),
    ))->toThrow(ValidationException::class);
});

it('refuse un OOXML avec un chemin d’archive interdit', function (): void {
    $content = c2meDocumentZipBytes([
        ...c2meDocumentDocxEntries(),
        '../evil.xml' => 'contenu',
    ]);

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', $content),
    ))->toThrow(ValidationException::class);
});

it('refuse un OOXML avec trop d’entrées', function (): void {
    $entries = c2meDocumentDocxEntries();

    for ($index = 0; $index < 2_000; $index++) {
        $entries['word/part-'.$index.'.xml'] = '';
    }

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', c2meDocumentZipBytes($entries)),
    ))->toThrow(ValidationException::class);
});

it('refuse un OOXML avec un ratio de compression excessif', function (): void {
    $entries = c2meDocumentDocxEntries();
    $entries['word/document.xml'] = str_repeat('A', 1_048_576);

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.docx', c2meDocumentZipBytes($entries)),
    ))->toThrow(ValidationException::class);
});

it('lit le flux d’un fichier stocké', function (): void {
    $service = c2meDocumentStorage();
    $stored = $service->store(c2meDocumentUpload('document.pdf', c2meDocumentPdfBytes()));

    $stream = $service->readStream($stored->storagePath);

    expect(is_resource($stream))->toBeTrue();

    try {
        expect(stream_get_contents($stream))->toBe(c2meDocumentPdfBytes());
    } finally {
        fclose($stream);
    }
});

it('refuse un chemin de lecture invalide', function (string $path): void {
    expect(fn () => c2meDocumentStorage()->readStream($path))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'absolu' => ['/etc/passwd'],
    'traversée' => ['../secret.pdf'],
    'extension interdite' => [(string) Str::uuid().'/'.str_repeat('a', 32).'.exe'],
    'uuid non v4' => ['00000000-0000-0000-0000-000000000000/'.str_repeat('a', 32).'.pdf'],
]);

it('refuse la lecture d’un fichier absent', function (): void {
    $path = (string) Str::uuid().'/'.str_repeat('a', 32).'.pdf';

    expect(fn () => c2meDocumentStorage()->readStream($path))
        ->toThrow(UnableToReadFile::class);
});

it('supprime un fichier stocké', function (): void {
    $service = c2meDocumentStorage();
    $stored = $service->store(c2meDocumentUpload('document.pdf', c2meDocumentPdfBytes()));

    $service->delete($stored->storagePath);

    expect(Storage::disk('documents')->exists($stored->storagePath))->toBeFalse();
});

it('traite la suppression d’un fichier absent comme idempotente', function (): void {
    $path = (string) Str::uuid().'/'.bin2hex(random_bytes(16)).'.pdf';

    c2meDocumentStorage()->delete($path);

    expect(Storage::disk('documents')->exists($path))->toBeFalse();
});

it('refuse un chemin de suppression invalide', function (string $path): void {
    expect(fn () => c2meDocumentStorage()->delete($path))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'absolu' => ['/etc/passwd'],
    'traversée' => ['../secret.pdf'],
    'traversée interne' => ['dossier/../secret.pdf'],
    'backslash' => ['dossier\\secret.pdf'],
    'nul' => ["dossier/secret.pdf\0"],
    'extension interdite' => [(string) Str::uuid().'/'.str_repeat('a', 32).'.exe'],
    'uuid non v4' => ['00000000-0000-0000-0000-000000000000/'.str_repeat('a', 32).'.pdf'],
    'nom trop court' => [(string) Str::uuid().'/'.str_repeat('a', 31).'.pdf'],
    'segment supplémentaire' => [(string) Str::uuid().'/'.str_repeat('a', 32).'/'.str_repeat('b', 32).'.pdf'],
]);

it('ne supprime jamais un fichier hors du disque documentaire', function (): void {
    $root = Storage::disk('documents')->path('');
    $outside = dirname($root).'/outside-'.bin2hex(random_bytes(4)).'.pdf';

    file_put_contents($outside, 'sentinel');

    try {
        expect(fn () => c2meDocumentStorage()->delete('../'.basename($outside)))
            ->toThrow(InvalidArgumentException::class)
            ->and(file_exists($outside))->toBeTrue();
    } finally {
        @unlink($outside);
    }
});

it('compense et préserve l’exception quand l’écriture échoue', function (): void {
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andThrow(new RuntimeException('échec écriture'));
    $disk->shouldReceive('delete')->once()->with(Mockery::on(
        static fn (string $path): bool => substr_count($path, '/') === 1 && str_ends_with($path, '.pdf'),
    ))->andReturnTrue();

    Storage::set('documents', $disk);

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.pdf', c2meDocumentPdfBytes()),
    ))->toThrow(RuntimeException::class, 'échec écriture');
});

it('compense quand le checksum relu est incohérent', function (): void {
    $capturedPath = null;
    $content = c2meDocumentPdfBytes();

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andReturnUsing(
        static function (string $path, UploadedFile $file, string $name) use (&$capturedPath): string {
            $capturedPath = $path.'/'.$name;

            return $capturedPath;
        },
    );
    $disk->shouldReceive('exists')->once()->andReturnTrue();
    $disk->shouldReceive('size')->once()->andReturn(strlen($content));
    $disk->shouldReceive('checksum')->once()->andReturn(str_repeat('0', 64));
    $disk->shouldReceive('delete')->once()->with(Mockery::on(
        static function (string $path) use (&$capturedPath): bool {
            return $path === $capturedPath;
        },
    ))->andReturnTrue();

    Storage::set('documents', $disk);

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.pdf', $content),
    ))->toThrow(RuntimeException::class);
});

it('ne masque pas l’exception initiale si le nettoyage échoue', function (): void {
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andThrow(new RuntimeException('échec écriture'));
    $disk->shouldReceive('delete')->once()->andThrow(new RuntimeException('échec nettoyage'));

    Storage::set('documents', $disk);

    expect(fn () => c2meDocumentStorage()->store(
        c2meDocumentUpload('document.pdf', c2meDocumentPdfBytes()),
    ))->toThrow(RuntimeException::class, 'échec écriture');
});

/**
 * Construit un PNG dont la largeur IHDR est nulle mais dont le CRC reste valide.
 */
function c2meDocumentPngWithZeroWidth(): string
{
    $png = c2meDocumentPngBytes();
    $png = substr_replace($png, "\x00\x00\x00\x00", 16, 4);
    $png = substr_replace($png, pack('N', crc32(substr($png, 12, 17))), 29, 4);

    return $png;
}
