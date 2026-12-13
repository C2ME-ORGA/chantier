<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentFileFormat;
use App\Domains\Documents\Data\StoredDocumentFile;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Primitives de stockage sécurisé des fichiers documentaires.
 *
 * Ce service ne crée aucune ligne en base, n'ouvre aucune transaction métier
 * et ne dépend d'aucun modèle Eloquent. Il valide le contenu réel, génère un
 * chemin aléatoire, écrit sur le disque privé et compense l'écriture en cas
 * d'échec. La création de DocumentVersion reste du ressort d'une Action.
 */
final class DocumentFileStorage
{
    /**
     * Limite applicative de 25 MiB (26 214 400 octets).
     *
     * L'exploitation doit configurer des limites cohérentes : upload_max_filesize=25M,
     * post_max_size=32M, client_max_body_size=32m, memory_limit=256M,
     * max_execution_time=120 et un request_terminate_timeout PHP-FPM supérieur
     * à 120 secondes. Les tests Pest ne simulent pas ces limites serveur.
     */
    public const MAX_FILE_SIZE_BYTES = 26_214_400;

    private const MAX_OOXML_ENTRIES = 2_000;

    private const MAX_OOXML_UNCOMPRESSED_BYTES = 104_857_600;

    private const MAX_OOXML_COMPRESSION_RATIO = 100;

    private const MAX_CONTENT_TYPES_BYTES = 1_048_576;

    private const MAX_RELATIONSHIPS_BYTES = 1_048_576;

    private const MAX_MAIN_PART_BYTES = 10_485_760;

    private const MAX_PNG_DIMENSION = 20_000;

    private const MAX_PNG_PIXELS = 24_000_000;

    private const MAX_PNG_DECOMPRESSED_BYTES = 134_217_728;

    private const PNG_INFLATE_CHUNK_BYTES = 8_192;

    private const MAX_JPEG_DIMENSION = 20_000;

    private const MAX_JPEG_PIXELS = 24_000_000;

    private const MAX_JPEG_DECODE_BYTES = 134_217_728;

    private const MAX_JPEG_SEGMENTS = 1_000;

    private const MAX_JPEG_SCANS = 200;

    private const STORAGE_PATH_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\/[a-f0-9]{32}\.(?:pdf|jpg|png|docx|xlsx)$/';

    public function __construct(
        private readonly int $maxFileSizeBytes = self::MAX_FILE_SIZE_BYTES,
    ) {
        if ($maxFileSizeBytes < 1) {
            throw new InvalidArgumentException('La taille maximale doit être strictement positive.');
        }
    }

    public function store(UploadedFile $file): StoredDocumentFile
    {
        $this->assertUploadSucceeded($file);

        $pathname = $this->temporaryPath($file);
        $size = $this->assertFileSize($pathname);
        $originalName = $this->normalizeOriginalName($file->getClientOriginalName());
        $expectedFormat = $this->expectedFormat($originalName);
        $detectedFormat = $this->detectFormat($pathname, $size, $expectedFormat);

        if ($detectedFormat !== $expectedFormat) {
            $this->fail('Le contenu du fichier ne correspond pas à son extension.');
        }

        $checksum = hash_file('sha256', $pathname);

        if ($checksum === false || preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
            $this->fail('Le fichier n’a pas pu être analysé.');
        }

        $storageOperationId = (string) Str::uuid();
        $storageName = bin2hex(random_bytes(16)).'.'.$detectedFormat->storageExtension();
        $storagePath = $storageOperationId.'/'.$storageName;

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('documents');

        try {
            $writtenPath = $disk->putFileAs($storageOperationId, $file, $storageName);

            if (! is_string($writtenPath) || $writtenPath !== $storagePath) {
                throw new RuntimeException('Le fichier documentaire n’a pas pu être écrit.');
            }

            if (! $disk->exists($storagePath)) {
                throw new RuntimeException('Le fichier documentaire n’a pas pu être vérifié.');
            }

            if ($disk->size($storagePath) !== $size) {
                throw new RuntimeException('La taille du fichier documentaire est incohérente.');
            }

            $storedChecksum = $disk->checksum($storagePath, ['checksum_algo' => 'sha256']);

            if (! is_string($storedChecksum) || ! hash_equals($checksum, $storedChecksum)) {
                throw new RuntimeException('Le checksum du fichier documentaire est incohérent.');
            }
        } catch (Throwable $exception) {
            $this->compensate($storagePath);

            throw $exception;
        }

        return new StoredDocumentFile(
            storageOperationId: $storageOperationId,
            storageName: $storageName,
            storagePath: $storagePath,
            originalName: $originalName,
            mimeType: $detectedFormat->mimeType(),
            sizeBytes: $size,
            checksumSha256: $checksum,
        );
    }

    /**
     * Ouvre un flux de lecture sur un fichier documentaire existant.
     *
     * Le chemin est validé avec le même motif strict que la suppression.
     * Les erreurs techniques (fichier absent, lecture impossible) remontent au
     * service appelant pour traduction métier.
     *
     * @return resource
     */
    public function readStream(string $storagePath): mixed
    {
        $this->assertValidStoragePath($storagePath);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('documents');
        $stream = $disk->readStream($storagePath);

        if (! is_resource($stream)) {
            throw new RuntimeException('Le fichier documentaire n’a pas pu être lu.');
        }

        return $stream;
    }

    public function delete(string $storagePath): void
    {
        $this->assertValidStoragePath($storagePath);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('documents');
        $disk->delete($storagePath);
    }

    private function assertValidStoragePath(string $storagePath): void
    {
        if (preg_match(self::STORAGE_PATH_PATTERN, $storagePath) !== 1) {
            throw new InvalidArgumentException('Le chemin de stockage documentaire est invalide.');
        }
    }

    private function assertUploadSucceeded(UploadedFile $file): void
    {
        $error = $file->getError();

        if ($error !== UPLOAD_ERR_OK || ! $file->isValid()) {
            $this->fail($this->uploadErrorMessage($error));
        }
    }

    private function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Le fichier dépasse la taille maximale autorisée.',
            UPLOAD_ERR_PARTIAL => 'Le fichier n’a pas été téléversé complètement.',
            UPLOAD_ERR_NO_FILE => 'Aucun fichier n’a été téléversé.',
            default => 'Le fichier téléversé est invalide.',
        };
    }

    private function temporaryPath(UploadedFile $file): string
    {
        $pathname = $file->getPathname();

        if ($pathname === '' || ! is_file($pathname) || ! is_readable($pathname)) {
            $this->fail('Le fichier téléversé est introuvable ou illisible.');
        }

        return $pathname;
    }

    private function assertFileSize(string $pathname): int
    {
        clearstatcache(true, $pathname);
        $size = filesize($pathname);

        if ($size === false || $size < 1) {
            $this->fail('Le fichier est vide.');
        }

        if ($size > $this->maxFileSizeBytes) {
            $this->fail('Le fichier dépasse la taille maximale autorisée.');
        }

        return $size;
    }

    private function normalizeOriginalName(string $name): string
    {
        if (preg_match('//u', $name) !== 1) {
            $this->fail('Le nom du fichier est invalide.');
        }

        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..') {
            $this->fail('Le nom du fichier est invalide.');
        }

        if (strlen($name) > 255) {
            $this->fail('Le nom du fichier est trop long.');
        }

        return $name;
    }

    private function expectedFormat(string $originalName): DocumentFileFormat
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        foreach (DocumentFileFormat::cases() as $format) {
            if (in_array($extension, $format->acceptedClientExtensions(), true)) {
                return $format;
            }
        }

        $this->fail('Le format du fichier n’est pas autorisé.');
    }

    private function detectFormat(string $pathname, int $size, DocumentFileFormat $expected): DocumentFileFormat
    {
        $header = $this->readBytes($pathname, 0, min(8, $size));

        if (str_starts_with($header, '%PDF-')) {
            $this->assertValidPdf($pathname, $size);

            return DocumentFileFormat::Pdf;
        }

        if (str_starts_with($header, "\xFF\xD8\xFF")) {
            $this->assertValidJpeg($pathname, $size);

            return DocumentFileFormat::Jpeg;
        }

        if (str_starts_with($header, "\x89PNG\r\n\x1a\n")) {
            $this->assertValidPng($pathname, $size);

            return DocumentFileFormat::Png;
        }

        if (str_starts_with($header, "PK\x03\x04")) {
            if (! $expected->isOoxml()) {
                $this->fail('Le contenu du fichier ne correspond pas à son extension.');
            }

            $this->assertValidOoxml($pathname, $size, $expected);

            return $expected;
        }

        $this->fail('Le contenu du fichier ne correspond pas à un format autorisé.');
    }

    private function assertValidPdf(string $pathname, int $size): void
    {
        $header = $this->readBytes($pathname, 0, min(1024, $size));

        if (preg_match('/%PDF-(\d+)\.(\d+)/', $header, $matches) !== 1
            || ! in_array((int) $matches[1], [1, 2], true)) {
            $this->fail('Le fichier PDF est invalide.');
        }

        $tailLength = min(8192, $size);
        $tail = $this->readBytes($pathname, $size - $tailLength, $tailLength);

        if (preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/s', $tail, $matches) !== 1) {
            $this->fail('Le fichier PDF ne contient pas de table de références exploitable.');
        }

        $startXref = (int) $matches[1];

        if ($startXref < 1 || $startXref >= $size) {
            $this->fail('Le fichier PDF contient un startxref invalide.');
        }

        [$objects, $trailer] = $this->loadPdfXrefChain($pathname, $size, $startXref);

        if (($trailer['encrypted'] ?? false) === true) {
            $this->fail('Les fichiers PDF chiffrés ne sont pas pris en charge.');
        }

        $root = $trailer['root'] ?? null;

        if (! is_array($root) || ! isset($root[0], $root[1])) {
            $this->fail('Le fichier PDF ne contient pas de catalogue.');
        }

        $objectCache = [];
        $objectStreamCache = [];
        $catalog = $this->resolvePdfObject(
            $pathname,
            $size,
            $objects,
            (int) $root[0],
            (int) $root[1],
            $objectCache,
            $objectStreamCache,
        );

        if ($this->pdfType($catalog) !== 'Catalog') {
            $this->fail('Le fichier PDF ne contient pas de catalogue valide.');
        }

        $pagesReference = $this->pdfReference($catalog, 'Pages');

        if ($pagesReference === null) {
            $this->fail('Le fichier PDF ne contient pas d’arborescence de pages.');
        }

        $visited = [];
        $pageCount = $this->countPdfPages(
            $pathname,
            $size,
            $objects,
            $pagesReference[0],
            $pagesReference[1],
            $objectCache,
            $objectStreamCache,
            $visited,
            0,
            null,
        );

        if ($pageCount < 1) {
            $this->fail('Le fichier PDF ne contient aucune page.');
        }
    }

    /**
     * @return array{0: array<int, array{type: int, offset?: int, generation?: int, stream?: int, index?: int}>, 1: array<string, mixed>}
     */
    private function loadPdfXrefChain(string $pathname, int $fileSize, int $startOffset): array
    {
        $objects = [];
        $trailer = [];
        $seenOffsets = [];
        $offset = $startOffset;

        for ($section = 0; $section < 16; $section++) {
            if (isset($seenOffsets[$offset])) {
                $this->fail('Le fichier PDF contient une chaîne xref cyclique.');
            }

            $seenOffsets[$offset] = true;
            $parsed = $this->parsePdfXrefSection($pathname, $fileSize, $offset);

            foreach ($parsed['entries'] as $number => $entry) {
                if (! isset($objects[$number])) {
                    $objects[$number] = $entry;
                }
            }

            foreach (['root', 'size'] as $key) {
                if (! array_key_exists($key, $trailer) && array_key_exists($key, $parsed['trailer'])) {
                    $trailer[$key] = $parsed['trailer'][$key];
                }
            }

            if (($parsed['trailer']['encrypted'] ?? false) === true) {
                $trailer['encrypted'] = true;
            }

            $previous = $parsed['trailer']['prev'] ?? null;

            if (! is_int($previous)) {
                break;
            }

            if ($previous < 1 || $previous >= $fileSize) {
                $this->fail('Le fichier PDF contient un /Prev invalide.');
            }

            $offset = $previous;
        }

        if ($objects === []) {
            $this->fail('Le fichier PDF ne contient aucune entrée xref.');
        }

        return [$objects, $trailer];
    }

    /**
     * @return array{entries: array<int, array{type: int, offset?: int, generation?: int, stream?: int, index?: int}>, trailer: array<string, mixed>}
     */
    private function parsePdfXrefSection(string $pathname, int $fileSize, int $offset): array
    {
        $prefix = $this->readBytes($pathname, $offset, min(64, $fileSize - $offset));

        if (str_starts_with(ltrim($prefix), 'xref')) {
            return $this->parsePdfClassicXref($pathname, $fileSize, $offset);
        }

        return $this->parsePdfXrefStream($pathname, $fileSize, $offset);
    }

    /**
     * Extracts the first balanced dictionary following a classic xref table.
     *
     * An incremental PDF contains the previous xref/trailer data later in the
     * file. Reading to the end of the file would pick up the next revision's
     * /Prev and create a false cycle.
     */
    private function pdfTrailerDictionary(string $text): string
    {
        $start = strpos($text, '<<');

        if ($start === false) {
            $this->fail('Le fichier PDF contient une table xref invalide.');
        }

        $length = strlen($text);
        $depth = 0;
        $index = $start;

        while ($index < $length - 1) {
            $pair = substr($text, $index, 2);

            if ($pair === '<<') {
                $depth++;
                $index += 2;

                continue;
            }

            if ($pair === '>>') {
                $depth--;
                $index += 2;

                if ($depth === 0) {
                    return substr($text, $start, $index - $start);
                }

                continue;
            }

            $index++;
        }

        $this->fail('Le fichier PDF contient une table xref invalide.');
    }

    /**
     * @return array{entries: array<int, array{type: int, offset?: int, generation?: int}>, trailer: array<string, mixed>}
     */
    private function parsePdfClassicXref(string $pathname, int $fileSize, int $offset): array
    {
        $blockLength = min(2_097_152, $fileSize - $offset);
        $block = $this->readBytes($pathname, $offset, $blockLength);
        $trailerPosition = strpos($block, 'trailer');

        if ($trailerPosition === false || preg_match('/^\s*xref\b/', $block) !== 1) {
            $this->fail('Le fichier PDF contient une table xref invalide.');
        }

        $body = substr($block, 0, $trailerPosition);

        if (preg_match_all('/(\d+)\s+(\d+)\s*((?:\d{10}\s+\d{5}\s+[nf]\s*)+)/', $body, $sections, PREG_SET_ORDER) === false
            || $sections === []) {
            $this->fail('Le fichier PDF contient une table xref invalide.');
        }

        $entries = [];

        foreach ($sections as $section) {
            $firstObject = (int) $section[1];
            $count = (int) $section[2];

            if ($count < 1 || $count > 100_000 || preg_match_all('/(\d{10})\s+(\d{5})\s+([nf])/', $section[3], $rows, PREG_SET_ORDER) === false
                || count($rows) !== $count) {
                $this->fail('Le fichier PDF contient une table xref invalide.');
            }

            foreach ($rows as $index => $row) {
                if ($row[3] !== 'n') {
                    continue;
                }

                $objectNumber = $firstObject + $index;
                $objectOffset = (int) $row[1];
                $generation = (int) $row[2];

                if ($objectNumber < 1 || $objectOffset < 1 || $objectOffset >= $fileSize || $generation > 65535) {
                    $this->fail('Le fichier PDF contient une entrée xref invalide.');
                }

                $entries[$objectNumber] = [
                    'type' => 1,
                    'offset' => $objectOffset,
                    'generation' => $generation,
                ];
            }
        }

        $trailerText = substr($block, $trailerPosition + 7);
        $trailerText = $this->pdfTrailerDictionary($trailerText);
        $trailer = [
            'root' => $this->pdfReference($trailerText, 'Root'),
            'size' => $this->pdfInteger($trailerText, 'Size'),
            'prev' => $this->pdfInteger($trailerText, 'Prev'),
            'encrypted' => preg_match('/\/Encrypt\b/', $trailerText) === 1,
        ];

        if ($trailer['root'] === null) {
            unset($trailer['root']);
        }

        if ($trailer['size'] === null) {
            unset($trailer['size']);
        }

        if ($trailer['prev'] === null) {
            unset($trailer['prev']);
        }

        return ['entries' => $entries, 'trailer' => $trailer];
    }

    /**
     * @return array{entries: array<int, array{type: int, offset?: int, generation?: int, stream?: int, index?: int}>, trailer: array<string, mixed>}
     */
    private function parsePdfXrefStream(string $pathname, int $fileSize, int $offset): array
    {
        $raw = $this->readPdfRawObject($pathname, $fileSize, $offset, 16_777_216);

        if ($this->pdfType($raw) !== 'XRef') {
            $this->fail('Le fichier PDF contient une table xref invalide.');
        }

        [$dictionary, $stream] = $this->extractPdfStream($raw);
        $data = $this->decodePdfStream($dictionary, $stream);
        $widths = $this->pdfIntegerArray($dictionary, 'W');
        $size = $this->pdfInteger($dictionary, 'Size');

        if (count($widths) !== 3 || $size === null || $size < 1 || $size > 100_000) {
            $this->fail('Le fichier PDF contient un xref stream invalide.');
        }

        foreach ($widths as $width) {
            if ($width < 0 || $width > 4) {
                $this->fail('Le fichier PDF contient un xref stream invalide.');
            }
        }

        $entryLength = array_sum($widths);

        if ($entryLength < 1) {
            $this->fail('Le fichier PDF contient un xref stream invalide.');
        }

        $index = $this->pdfIntegerArray($dictionary, 'Index');

        if ($index === []) {
            $index = [0, $size];
        }

        if (count($index) % 2 !== 0) {
            $this->fail('Le fichier PDF contient un xref stream invalide.');
        }

        $entries = [];
        $position = 0;
        $dataLength = strlen($data);

        for ($pair = 0; $pair < count($index); $pair += 2) {
            $firstObject = $index[$pair];
            $count = $index[$pair + 1];

            if ($firstObject < 0 || $count < 0 || $count > 100_000) {
                $this->fail('Le fichier PDF contient un xref stream invalide.');
            }

            for ($item = 0; $item < $count; $item++) {
                if ($position + $entryLength > $dataLength) {
                    $this->fail('Le fichier PDF contient un xref stream tronqué.');
                }

                $fields = [];

                foreach ($widths as $width) {
                    $fields[] = $width === 0
                        ? 0
                        : $this->pdfReadUInt(substr($data, $position, $width));
                    $position += $width;
                }

                $type = $widths[0] === 0 ? 1 : $fields[0];
                $objectNumber = $firstObject + $item;

                if ($objectNumber < 1 || $objectNumber > 100_000) {
                    continue;
                }

                if ($type === 1) {
                    $objectOffset = $fields[1];

                    if ($objectOffset < 1 || $objectOffset >= $fileSize) {
                        $this->fail('Le fichier PDF contient un xref stream invalide.');
                    }

                    $entries[$objectNumber] = [
                        'type' => 1,
                        'offset' => $objectOffset,
                        'generation' => $fields[2],
                    ];
                } elseif ($type === 2) {
                    $entries[$objectNumber] = [
                        'type' => 2,
                        'stream' => $fields[1],
                        'index' => $fields[2],
                        'generation' => 0,
                    ];
                }
            }
        }

        $trailer = [
            'root' => $this->pdfReference($dictionary, 'Root'),
            'size' => $size,
            'prev' => $this->pdfInteger($dictionary, 'Prev'),
            'encrypted' => preg_match('/\/Encrypt\b/', $dictionary) === 1,
        ];

        if ($trailer['root'] === null) {
            unset($trailer['root']);
        }

        if ($trailer['prev'] === null) {
            unset($trailer['prev']);
        }

        return ['entries' => $entries, 'trailer' => $trailer];
    }

    private function readPdfRawObject(string $pathname, int $fileSize, int $offset, int $maxBytes): string
    {
        if ($offset < 1 || $offset >= $fileSize) {
            $this->fail('Le fichier PDF contient un objet hors limites.');
        }

        $raw = $this->readBytes($pathname, $offset, min($maxBytes, $fileSize - $offset));

        if (preg_match('/^\s*(\d+)\s+(\d+)\s+obj\b/', $raw) !== 1) {
            $this->fail('Le fichier PDF contient un objet invalide.');
        }

        $endStream = strpos($raw, 'endstream');
        $end = strpos($raw, 'endobj', $endStream === false ? 0 : $endStream);

        if ($end === false) {
            $this->fail('Le fichier PDF contient un objet tronqué.');
        }

        return substr($raw, 0, $end + 6);
    }

    /**
     * @param  array<int, array{type: int, offset?: int, generation?: int, stream?: int, index?: int}>  $objects
     * @param  array<int, string>  $objectCache
     * @param  array<int, array<int, string>>  $objectStreamCache
     */
    private function resolvePdfObject(
        string $pathname,
        int $fileSize,
        array $objects,
        int $objectNumber,
        int $generation,
        array &$objectCache,
        array &$objectStreamCache,
    ): string {
        if (! isset($objects[$objectNumber])) {
            $this->fail('Le fichier PDF référence un objet absent.');
        }

        $entry = $objects[$objectNumber];
        $entryGeneration = (int) ($entry['generation'] ?? 0);

        if ($entryGeneration !== $generation) {
            $this->fail('Le fichier PDF référence une génération d’objet incohérente.');
        }

        if (isset($objectCache[$objectNumber])) {
            return $objectCache[$objectNumber];
        }

        if ($entry['type'] === 1) {
            $offset = $entry['offset'] ?? null;

            if (! is_int($offset)) {
                $this->fail('Le fichier PDF contient une entrée xref invalide.');
            }

            $raw = $this->readPdfRawObject($pathname, $fileSize, $offset, 1_048_576);

            if (preg_match('/^\s*(\d+)\s+(\d+)\s+obj\b/', $raw, $matches) !== 1
                || (int) $matches[1] !== $objectNumber
                || (int) $matches[2] !== $generation) {
                $this->fail('Le fichier PDF contient un objet incohérent.');
            }

            return $objectCache[$objectNumber] = $raw;
        }

        if ($entry['type'] === 2) {
            $streamNumber = $entry['stream'] ?? null;

            if (! is_int($streamNumber)) {
                $this->fail('Le fichier PDF contient un xref stream invalide.');
            }

            $streamObjects = $this->loadPdfObjectStream(
                $pathname,
                $fileSize,
                $objects,
                $streamNumber,
                $objectCache,
                $objectStreamCache,
            );

            if (! isset($streamObjects[$objectNumber])) {
                $this->fail('Le fichier PDF référence un objet compressé absent.');
            }

            return $objectCache[$objectNumber] = $streamObjects[$objectNumber];
        }

        $this->fail('Le fichier PDF contient une entrée xref invalide.');
    }

    /**
     * @param  array<int, array{type: int, offset?: int, generation?: int, stream?: int, index?: int}>  $objects
     * @param  array<int, string>  $objectCache
     * @param  array<int, array<int, string>>  $objectStreamCache
     * @return array<int, string>
     */
    private function loadPdfObjectStream(
        string $pathname,
        int $fileSize,
        array $objects,
        int $streamNumber,
        array &$objectCache,
        array &$objectStreamCache,
    ): array {
        if (isset($objectStreamCache[$streamNumber])) {
            return $objectStreamCache[$streamNumber];
        }

        if (! isset($objects[$streamNumber]) || $objects[$streamNumber]['type'] !== 1) {
            $this->fail('Le fichier PDF contient un object stream invalide.');
        }

        $offset = $objects[$streamNumber]['offset'] ?? null;
        $streamGeneration = (int) ($objects[$streamNumber]['generation'] ?? 0);

        if (! is_int($offset)) {
            $this->fail('Le fichier PDF contient un object stream invalide.');
        }

        $raw = $this->readPdfRawObject($pathname, $fileSize, $offset, 16_777_216);

        if (preg_match('/^\s*(\d+)\s+(\d+)\s+obj\b/', $raw, $matches) !== 1
            || (int) $matches[1] !== $streamNumber
            || (int) $matches[2] !== $streamGeneration
            || $this->pdfType($raw) !== 'ObjStm') {
            $this->fail('Le fichier PDF contient un object stream invalide.');
        }

        [$dictionary, $stream] = $this->extractPdfStream($raw);
        $data = $this->decodePdfStream($dictionary, $stream);
        $count = $this->pdfInteger($dictionary, 'N');
        $first = $this->pdfInteger($dictionary, 'First');

        if ($count === null || $first === null || $count < 1 || $count > 10_000
            || $first < 0 || $first > strlen($data)) {
            $this->fail('Le fichier PDF contient un object stream invalide.');
        }

        $header = substr($data, 0, $first);

        if (preg_match_all('/(\d+)\s+(\d+)/', $header, $pairs, PREG_SET_ORDER) === false
            || count($pairs) < $count) {
            $this->fail('Le fichier PDF contient un object stream invalide.');
        }

        $offsets = [];

        for ($index = 0; $index < $count; $index++) {
            $objectNumber = (int) $pairs[$index][1];
            $objectOffset = (int) $pairs[$index][2];

            if ($objectNumber < 1 || isset($offsets[$objectNumber])) {
                $this->fail('Le fichier PDF contient un object stream invalide.');
            }

            $offsets[$objectNumber] = $objectOffset;
        }

        asort($offsets);
        $objectNumbers = array_keys($offsets);
        $objectOffsets = array_values($offsets);
        $resolved = [];

        foreach ($objectNumbers as $index => $objectNumber) {
            $start = $first + $objectOffsets[$index];
            $end = isset($objectOffsets[$index + 1])
                ? $first + $objectOffsets[$index + 1]
                : strlen($data);

            if ($start < $first || $end < $start || $end > strlen($data)) {
                $this->fail('Le fichier PDF contient un object stream invalide.');
            }

            $text = trim(substr($data, $start, $end - $start));

            if ($text === '') {
                $this->fail('Le fichier PDF contient un object stream invalide.');
            }

            $resolved[$objectNumber] = $text;
        }

        return $objectStreamCache[$streamNumber] = $resolved;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function extractPdfStream(string $raw): array
    {
        if (preg_match('/\bstream\r?\n/', $raw, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            $this->fail('Le fichier PDF contient un flux invalide.');
        }

        $streamPosition = $matches[0][1];
        $dictionary = substr($raw, 0, $streamPosition);
        $streamStart = $streamPosition + strlen($matches[0][0]);
        $endStream = strpos($raw, 'endstream', $streamStart);

        if ($endStream === false) {
            $this->fail('Le fichier PDF contient un flux tronqué.');
        }

        $length = $this->pdfInteger($dictionary, 'Length');

        if ($length !== null) {
            if ($length < 0 || $length > 16_777_216 || $streamStart + $length > strlen($raw)) {
                $this->fail('Le fichier PDF contient un flux invalide.');
            }

            $data = substr($raw, $streamStart, $length);
            $between = substr($raw, $streamStart + $length, $endStream - ($streamStart + $length));

            if (trim($between) !== '') {
                $this->fail('Le fichier PDF contient un flux incohérent.');
            }
        } else {
            $data = substr($raw, $streamStart, $endStream - $streamStart);
            $data = preg_replace('/\r?\n$/', '', $data) ?? $data;

            if (strlen($data) > 16_777_216) {
                $this->fail('Le fichier PDF contient un flux excessif.');
            }
        }

        return [$dictionary, $data];
    }

    private function decodePdfStream(string $dictionary, string $data): string
    {
        $filtered = preg_match('/\/Filter\s*\/FlateDecode\b/', $dictionary) === 1
            || preg_match('/\/Filter\s*\[\s*\/FlateDecode\s*\]/', $dictionary) === 1;

        if (preg_match('/\/Filter\b/', $dictionary) === 1 && ! $filtered) {
            $this->fail('Le fichier PDF utilise un filtre non pris en charge.');
        }

        if ($filtered) {
            $decoded = @gzuncompress($data, 16_777_216);

            if (! is_string($decoded)) {
                $this->fail('Le fichier PDF contient un flux compressé invalide.');
            }

            $data = $decoded;
        }

        $predictor = $this->pdfInteger($dictionary, 'Predictor');

        if ($predictor !== null && $predictor !== 1) {
            if ($predictor < 10 || $predictor > 15) {
                $this->fail('Le fichier PDF utilise un prédicteur non pris en charge.');
            }

            $columns = $this->pdfInteger($dictionary, 'Columns');

            if ($columns === null || $columns < 1 || $columns > 10_000) {
                $this->fail('Le fichier PDF contient un prédicteur invalide.');
            }

            $data = $this->decodePdfPngPredictor($data, $columns);
        }

        return $data;
    }

    private function decodePdfPngPredictor(string $data, int $columns): string
    {
        $rowLength = $columns + 1;

        if ($data === '' || strlen($data) % $rowLength !== 0) {
            $this->fail('Le fichier PDF contient un prédicteur invalide.');
        }

        $previous = array_fill(0, $columns, 0);
        $result = '';
        $rows = intdiv(strlen($data), $rowLength);

        for ($row = 0; $row < $rows; $row++) {
            $offset = $row * $rowLength;
            $filter = ord($data[$offset]);
            $current = [];

            for ($column = 0; $column < $columns; $column++) {
                $raw = ord($data[$offset + 1 + $column]);
                $left = $column > 0 ? $current[$column - 1] : 0;
                $up = $previous[$column];
                $upperLeft = $column > 0 ? $previous[$column - 1] : 0;
                $value = match ($filter) {
                    0 => $raw,
                    1 => ($raw + $left) & 0xFF,
                    2 => ($raw + $up) & 0xFF,
                    3 => ($raw + intdiv($left + $up, 2)) & 0xFF,
                    4 => ($raw + $this->pdfPaeth($left, $up, $upperLeft)) & 0xFF,
                    default => throw ValidationException::withMessages([
                        'file' => ['Le fichier PDF contient un prédicteur invalide.'],
                    ]),
                };

                $current[] = $value;
                $result .= chr($value);
            }

            $previous = $current;
        }

        return $result;
    }

    private function pdfPaeth(int $left, int $up, int $upperLeft): int
    {
        $estimate = $left + $up - $upperLeft;
        $distanceLeft = abs($estimate - $left);
        $distanceUp = abs($estimate - $up);
        $distanceUpperLeft = abs($estimate - $upperLeft);

        if ($distanceLeft <= $distanceUp && $distanceLeft <= $distanceUpperLeft) {
            return $left;
        }

        return $distanceUp <= $distanceUpperLeft ? $up : $upperLeft;
    }

    /**
     * @param  array<int, array{type: int, offset?: int, generation?: int, stream?: int, index?: int}>  $objects
     * @param  array<int, string>  $objectCache
     * @param  array<int, array<int, string>>  $objectStreamCache
     * @param  array<int, true>  $visited
     * @param  array{0: float, 1: float}|null  $inheritedMediaBox
     */
    private function countPdfPages(
        string $pathname,
        int $fileSize,
        array $objects,
        int $objectNumber,
        int $generation,
        array &$objectCache,
        array &$objectStreamCache,
        array &$visited,
        int $depth,
        ?array $inheritedMediaBox,
    ): int {
        if ($depth > 32 || isset($visited[$objectNumber])) {
            $this->fail('Le fichier PDF contient une arborescence de pages cyclique.');
        }

        $visited[$objectNumber] = true;
        $object = $this->resolvePdfObject(
            $pathname,
            $fileSize,
            $objects,
            $objectNumber,
            $generation,
            $objectCache,
            $objectStreamCache,
        );

        $type = $this->pdfType($object);

        if ($type === 'Pages') {
            $mediaBox = $this->pdfMediaBox($object) ?? $inheritedMediaBox;
            $kids = $this->pdfReferences($object, 'Kids');

            if ($kids === []) {
                $this->fail('Le fichier PDF contient une arborescence de pages vide.');
            }

            $count = 0;

            foreach ($kids as $kid) {
                $count += $this->countPdfPages(
                    $pathname,
                    $fileSize,
                    $objects,
                    $kid[0],
                    $kid[1],
                    $objectCache,
                    $objectStreamCache,
                    $visited,
                    $depth + 1,
                    $mediaBox,
                );

                if ($count > 10_000) {
                    $this->fail('Le fichier PDF contient trop de pages.');
                }
            }

            $declared = $this->pdfInteger($object, 'Count');

            if ($declared !== null && $declared !== $count) {
                $this->fail('Le fichier PDF contient un /Count incohérent.');
            }

            return $count;
        }

        if ($type !== 'Page') {
            $this->fail('Le fichier PDF contient un objet de page invalide.');
        }

        $mediaBox = $this->pdfMediaBox($object) ?? $inheritedMediaBox;

        if ($mediaBox === null || $mediaBox[0] <= 0 || $mediaBox[1] <= 0) {
            $this->fail('Le fichier PDF contient une page sans dimensions valides.');
        }

        return 1;
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private function pdfMediaBox(string $object): ?array
    {
        if (preg_match('/\/MediaBox\s*\[([^\]]*)\]/s', $object, $matches) !== 1) {
            return null;
        }

        preg_match_all('/-?\d+(?:\.\d+)?/', $matches[1], $numbers);

        if (count($numbers[0]) !== 4) {
            $this->fail('Le fichier PDF contient un MediaBox invalide.');
        }

        $values = array_map(static fn (string $value): float => (float) $value, $numbers[0]);
        $width = $values[2] - $values[0];
        $height = $values[3] - $values[1];

        if ($width <= 0 || $height <= 0) {
            $this->fail('Le fichier PDF contient un MediaBox invalide.');
        }

        return [$width, $height];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function pdfReferences(string $object, string $key): array
    {
        if (preg_match('/\/'.preg_quote($key, '/').'\s*\[([^\]]*)\]/s', $object, $matches) !== 1
            || preg_match_all('/(\d+)\s+(\d+)\s+R\b/', $matches[1], $references, PREG_SET_ORDER) === false) {
            return [];
        }

        if (count($references) > 10_000) {
            $this->fail('Le fichier PDF contient trop de références.');
        }

        return array_map(
            static fn (array $reference): array => [(int) $reference[1], (int) $reference[2]],
            $references,
        );
    }

    private function pdfType(string $object): ?string
    {
        if (preg_match('/\/Type\s*\/([A-Za-z]+)\b/', $object, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function pdfReference(string $object, string $key): ?array
    {
        if (preg_match('/\/'.preg_quote($key, '/').'\s+(\d+)\s+(\d+)\s+R\b/', $object, $matches) !== 1) {
            return null;
        }

        return [(int) $matches[1], (int) $matches[2]];
    }

    private function pdfInteger(string $object, string $key): ?int
    {
        if (preg_match('/\/'.preg_quote($key, '/').'\s+(-?\d+)\b/', $object, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * @return list<int>
     */
    private function pdfIntegerArray(string $object, string $key): array
    {
        if (preg_match('/\/'.preg_quote($key, '/').'\s*\[([^\]]*)\]/s', $object, $matches) !== 1
            || preg_match_all('/-?\d+/', $matches[1], $numbers) === false) {
            return [];
        }

        return array_map(static fn (string $value): int => (int) $value, $numbers[0]);
    }

    private function pdfReadUInt(string $bytes): int
    {
        $value = 0;

        for ($index = 0; $index < strlen($bytes); $index++) {
            $value = ($value << 8) | ord($bytes[$index]);
        }

        return $value;
    }

    private function assertValidJpeg(string $pathname, int $size): void
    {
        if ($size < 4) {
            $this->fail('Le fichier JPEG est invalide.');
        }

        $handle = @fopen($pathname, 'rb');

        if ($handle === false) {
            $this->fail('Le fichier JPEG est invalide.');
        }

        try {
            if (fread($handle, 2) !== "\xFF\xD8") {
                $this->fail('Le fichier JPEG est invalide.');
            }

            $offset = 2;
            $frame = null;
            $dqtCount = 0;
            $dhtCount = 0;
            $scanCount = 0;
            $segmentCount = 0;
            $entropyBytes = 0;
            $ended = false;

            while ($offset < $size) {
                if (++$segmentCount > self::MAX_JPEG_SEGMENTS || $size - $offset < 2) {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                if (fseek($handle, $offset) !== 0 || fread($handle, 1) !== "\xFF") {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                $offset++;
                $marker = '';

                while ($offset < $size) {
                    $byte = fread($handle, 1);

                    if ($byte === false || $byte === '') {
                        $this->fail('Le fichier JPEG est invalide.');
                    }

                    $offset++;

                    if ($byte !== "\xFF") {
                        $marker = $byte;

                        break;
                    }
                }

                if ($marker === '') {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                $markerCode = ord($marker);

                if ($markerCode === 0x00 || $markerCode === 0xD8) {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                if ($markerCode === 0xD9) {
                    if ($offset !== $size) {
                        $this->fail('Le fichier JPEG est invalide.');
                    }

                    $ended = true;

                    break;
                }

                if ($markerCode === 0x01 || ($markerCode >= 0xD0 && $markerCode <= 0xD7)) {
                    continue;
                }

                if ($size - $offset < 2) {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                $lengthBytes = fread($handle, 2);

                if ($lengthBytes === false || strlen($lengthBytes) !== 2) {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                $offset += 2;
                $lengthData = unpack('nlength', $lengthBytes);

                if ($lengthData === false) {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                $length = (int) $lengthData['length'];
                $dataLength = $length - 2;

                if ($length < 2 || $dataLength > $size - $offset) {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                $data = $this->readBytes($pathname, $offset, $dataLength);

                if (strlen($data) !== $dataLength) {
                    $this->fail('Le fichier JPEG est invalide.');
                }

                $offset += $dataLength;

                if ($markerCode === 0xDB) {
                    $this->assertValidJpegDqt($data);
                    $dqtCount++;

                    continue;
                }

                if ($markerCode === 0xC4) {
                    $this->assertValidJpegDht($data);
                    $dhtCount++;

                    continue;
                }

                if ($markerCode >= 0xC0 && $markerCode <= 0xCF
                    && ! in_array($markerCode, [0xC4, 0xC8, 0xCC], true)) {
                    if ($frame !== null) {
                        $this->fail('Le fichier JPEG est invalide.');
                    }

                    $frame = $this->parseJpegFrame($data);

                    continue;
                }

                if ($markerCode === 0xDA) {
                    if ($frame === null || $dqtCount < 1 || $dhtCount < 1) {
                        $this->fail('Le fichier JPEG est invalide.');
                    }

                    $this->assertValidJpegScanHeader($data, $frame);
                    $scan = $this->scanJpegEntropy($handle, $offset, $size);
                    $offset = $scan['nextOffset'];
                    $scanCount++;
                    $entropyBytes += $scan['dataBytes'];

                    if ($scanCount > self::MAX_JPEG_SCANS) {
                        $this->fail('Le fichier JPEG est invalide.');
                    }

                    if ($scan['eoi']) {
                        if ($offset !== $size) {
                            $this->fail('Le fichier JPEG est invalide.');
                        }

                        $ended = true;

                        break;
                    }
                }
            }

            if (! $ended || $frame === null || $scanCount < 1 || $dqtCount < 1 || $dhtCount < 1 || $entropyBytes < 1) {
                $this->fail('Le fichier JPEG est invalide.');
            }

            $this->assertJpegDecodable($pathname, $frame);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array{width: int, height: int, components: array<int, true>}  $frame
     */
    private function assertJpegDecodable(string $pathname, array $frame): void
    {
        if (! function_exists('imagecreatefromjpeg') || ! function_exists('imagesx') || ! function_exists('imagesy')) {
            $this->fail('Le décodeur JPEG GD n’est pas disponible.');
        }

        if ($frame['width'] * $frame['height'] * 4 > self::MAX_JPEG_DECODE_BYTES) {
            $this->fail('Le décodage JPEG dépasserait la mémoire autorisée.');
        }

        $image = @imagecreatefromjpeg($pathname);

        if ($image === false) {
            $this->fail('Le flux JPEG n’est pas décodable en pixels.');
        }

        try {
            if (imagesx($image) !== $frame['width'] || imagesy($image) !== $frame['height']) {
                $this->fail('Les dimensions décodées du JPEG sont incohérentes.');
            }
        } finally {
            unset($image);
        }
    }

    private function assertValidJpegDqt(string $data): void
    {
        $length = strlen($data);
        $position = 0;
        $tables = 0;

        while ($position < $length) {
            $info = ord($data[$position]);
            $position++;
            $precision = $info >> 4;
            $table = $info & 0x0F;

            if ($precision > 1 || $table > 3) {
                $this->fail('Le fichier JPEG contient une table de quantification invalide.');
            }

            $tableBytes = 64 * ($precision === 0 ? 1 : 2);

            if ($position + $tableBytes > $length) {
                $this->fail('Le fichier JPEG contient une table de quantification invalide.');
            }

            $position += $tableBytes;
            $tables++;
        }

        if ($tables < 1) {
            $this->fail('Le fichier JPEG contient une table de quantification invalide.');
        }
    }

    private function assertValidJpegDht(string $data): void
    {
        $length = strlen($data);
        $position = 0;
        $tables = 0;

        while ($position < $length) {
            $info = ord($data[$position]);
            $position++;
            $class = $info >> 4;
            $table = $info & 0x0F;

            if ($class > 1 || $table > 3 || $position + 16 > $length) {
                $this->fail('Le fichier JPEG contient une table de Huffman invalide.');
            }

            $counts = array_values(unpack('C16', substr($data, $position, 16)) ?: []);
            $position += 16;
            $symbolCount = (int) array_sum($counts);

            if ($symbolCount < 1 || $symbolCount > 256 || $position + $symbolCount > $length) {
                $this->fail('Le fichier JPEG contient une table de Huffman invalide.');
            }

            $position += $symbolCount;
            $tables++;
        }

        if ($tables < 1) {
            $this->fail('Le fichier JPEG contient une table de Huffman invalide.');
        }
    }

    /**
     * @return array{width: int, height: int, components: array<int, true>}
     */
    private function parseJpegFrame(string $data): array
    {
        if (strlen($data) < 6) {
            $this->fail('Le fichier JPEG contient une frame invalide.');
        }

        $header = unpack('Cprecision/nheight/nwidth/Ccomponents', substr($data, 0, 6));

        if ($header === false) {
            $this->fail('Le fichier JPEG contient une frame invalide.');
        }

        $precision = (int) $header['precision'];
        $height = (int) $header['height'];
        $width = (int) $header['width'];
        $componentCount = (int) $header['components'];

        if (! in_array($precision, [8, 12], true)
            || $width < 1 || $height < 1
            || $width > self::MAX_JPEG_DIMENSION || $height > self::MAX_JPEG_DIMENSION
            || $width > intdiv(self::MAX_JPEG_PIXELS, $height)
            || $componentCount < 1 || $componentCount > 4
            || strlen($data) !== 6 + 3 * $componentCount) {
            $this->fail('Le fichier JPEG contient une frame invalide.');
        }

        $components = [];

        for ($index = 0; $index < $componentCount; $index++) {
            $position = 6 + 3 * $index;
            $id = ord($data[$position]);
            $sampling = ord($data[$position + 1]);
            $quantization = ord($data[$position + 2]);
            $horizontal = $sampling >> 4;
            $vertical = $sampling & 0x0F;

            if ($id < 1 || $horizontal < 1 || $horizontal > 4 || $vertical < 1 || $vertical > 4
                || $quantization > 3 || isset($components[$id])) {
                $this->fail('Le fichier JPEG contient une frame invalide.');
            }

            $components[$id] = true;
        }

        return [
            'width' => $width,
            'height' => $height,
            'components' => $components,
        ];
    }

    /**
     * @param  array{width: int, height: int, components: array<int, true>}  $frame
     */
    private function assertValidJpegScanHeader(string $data, array $frame): void
    {
        $length = strlen($data);

        if ($length < 1) {
            $this->fail('Le fichier JPEG contient un scan invalide.');
        }

        $componentCount = ord($data[0]);

        if ($componentCount < 1 || $componentCount > 4 || $length !== 4 + 2 * $componentCount) {
            $this->fail('Le fichier JPEG contient un scan invalide.');
        }

        for ($index = 0; $index < $componentCount; $index++) {
            $id = ord($data[1 + 2 * $index]);
            $tables = ord($data[2 + 2 * $index]);

            if (! isset($frame['components'][$id]) || ($tables >> 4) > 3 || ($tables & 0x0F) > 3) {
                $this->fail('Le fichier JPEG contient un scan invalide.');
            }
        }

        $spectralStart = ord($data[1 + 2 * $componentCount]);
        $spectralEnd = ord($data[2 + 2 * $componentCount]);
        $successive = ord($data[3 + 2 * $componentCount]);

        if ($spectralStart > $spectralEnd || $spectralEnd > 63
            || ($successive >> 4) > 13 || ($successive & 0x0F) > 13) {
            $this->fail('Le fichier JPEG contient un scan invalide.');
        }
    }

    /**
     * @param  resource  $handle
     * @return array{nextOffset: int, eoi: bool, dataBytes: int}
     */
    private function scanJpegEntropy($handle, int $start, int $size): array
    {
        if (fseek($handle, $start) !== 0) {
            $this->fail('Le fichier JPEG est invalide.');
        }

        $offset = $start;
        $dataBytes = 0;

        while ($offset < $size) {
            $chunk = fread($handle, 65_536);

            if ($chunk === false || $chunk === '') {
                $this->fail('Le fichier JPEG est invalide.');
            }

            $length = strlen($chunk);
            $index = 0;

            while ($index < $length) {
                if ($chunk[$index] !== "\xFF") {
                    $dataBytes++;
                    $index++;

                    continue;
                }

                $markerOffset = $offset + $index;

                if ($index + 1 < $length) {
                    $code = ord($chunk[$index + 1]);
                    $index += 2;
                } else {
                    $next = fread($handle, 1);

                    if ($next === false || $next === '') {
                        $this->fail('Le fichier JPEG est invalide.');
                    }

                    $code = ord($next);
                    $index = $length;
                }

                if ($code === 0x00) {
                    $dataBytes++;

                    continue;
                }

                if ($code >= 0xD0 && $code <= 0xD7) {
                    continue;
                }

                if ($code === 0xD9) {
                    return ['nextOffset' => $markerOffset + 2, 'eoi' => true, 'dataBytes' => $dataBytes];
                }

                return ['nextOffset' => $markerOffset, 'eoi' => false, 'dataBytes' => $dataBytes];
            }

            $offset += $length;
        }

        $this->fail('Le fichier JPEG ne contient pas de fin de flux.');
    }

    private function assertValidPng(string $pathname, int $size): void
    {
        if ($size < 57) {
            $this->fail('Le fichier PNG est invalide.');
        }

        $handle = @fopen($pathname, 'rb');

        if ($handle === false) {
            $this->fail('Le fichier PNG est invalide.');
        }

        try {
            if ($this->pngReadExact($handle, 8) !== "\x89PNG\r\n\x1a\n") {
                $this->fail('Le fichier PNG est invalide.');
            }

            $offset = 8;
            $chunks = 0;
            $ihdr = null;
            $segments = [];
            $expectedRawBytes = 0;
            $rawBytes = 0;
            $segmentIndex = 0;
            $rowIndex = 0;
            $rowOffset = 0;
            $seenPlte = false;
            $seenIdat = false;
            $idatEnded = false;
            $seenIend = false;
            $inflate = null;
            $idatBytes = 0;

            while ($offset < $size) {
                if (++$chunks > 10_000 || $size - $offset < 12) {
                    $this->fail('Le fichier PNG est invalide.');
                }

                $chunkHeader = $this->pngReadExact($handle, 8);
                $length = $this->unpackUint32(substr($chunkHeader, 0, 4));
                $type = substr($chunkHeader, 4, 4);

                if (preg_match('/^[A-Za-z]{4}$/', $type) !== 1 || $length > $size - $offset - 12) {
                    $this->fail('Le fichier PNG est invalide.');
                }

                if ($ihdr === null && $type !== 'IHDR') {
                    $this->fail('Le fichier PNG est invalide.');
                }

                if ($type === 'IHDR') {
                    if ($ihdr !== null || $length !== 13) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    $crc = hash_init('crc32b');
                    hash_update($crc, 'IHDR');
                    $data = $this->pngReadExact($handle, 13);
                    hash_update($crc, $data);
                    $storedCrc = $this->pngReadExact($handle, 4);

                    if (strtoupper(hash_final($crc)) !== strtoupper(bin2hex($storedCrc))) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    $ihdr = $this->parsePngIhdr($data);
                    [$segments, $expectedRawBytes] = $this->pngRowSegments(
                        $ihdr['width'],
                        $ihdr['height'],
                        $ihdr['bitDepth'],
                        $ihdr['colorType'],
                        $ihdr['interlace'],
                    );

                    $offset += 12 + $length;

                    continue;
                }

                if ($type === 'PLTE') {
                    if ($seenIdat || $seenPlte || $length < 3 || $length > 768 || $length % 3 !== 0
                        || $ihdr['colorType'] === 0 || $ihdr['colorType'] === 4) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    $seenPlte = true;
                    $crc = hash_init('crc32b');
                    hash_update($crc, 'PLTE');
                    $remaining = $length;

                    while ($remaining > 0) {
                        $chunk = $this->pngReadExact($handle, min(self::PNG_INFLATE_CHUNK_BYTES, $remaining));
                        hash_update($crc, $chunk);
                        $remaining -= strlen($chunk);
                    }

                    $storedCrc = $this->pngReadExact($handle, 4);

                    if (strtoupper(hash_final($crc)) !== strtoupper(bin2hex($storedCrc))) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    $offset += 12 + $length;

                    continue;
                }

                if ($type === 'IDAT') {
                    if ($idatEnded || ($ihdr['colorType'] === 3 && ! $seenPlte)) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    if ($inflate === null) {
                        $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);

                        if ($inflate === false) {
                            $this->fail('Le fichier PNG est invalide.');
                        }
                    }

                    $seenIdat = true;
                    $crc = hash_init('crc32b');
                    hash_update($crc, 'IDAT');
                    $remaining = $length;

                    while ($remaining > 0) {
                        $chunk = $this->pngReadExact($handle, min(self::PNG_INFLATE_CHUNK_BYTES, $remaining));
                        $remaining -= strlen($chunk);
                        $idatBytes += strlen($chunk);
                        hash_update($crc, $chunk);
                        $output = @inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH);

                        if ($output === false) {
                            $this->fail('Le fichier PNG est invalide.');
                        }

                        $this->pngConsumeInflated(
                            $output,
                            $rawBytes,
                            $expectedRawBytes,
                            $segments,
                            $segmentIndex,
                            $rowIndex,
                            $rowOffset,
                        );
                    }

                    $storedCrc = $this->pngReadExact($handle, 4);

                    if (strtoupper(hash_final($crc)) !== strtoupper(bin2hex($storedCrc))) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    $offset += 12 + $length;

                    continue;
                }

                if ($type === 'IEND') {
                    if ($length !== 0 || ! $seenIdat || $inflate === null) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    $crc = hash_init('crc32b');
                    hash_update($crc, 'IEND');
                    $storedCrc = $this->pngReadExact($handle, 4);

                    if (strtoupper(hash_final($crc)) !== strtoupper(bin2hex($storedCrc))) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    if (inflate_get_status($inflate) !== ZLIB_STREAM_END) {
                        $output = @inflate_add($inflate, '', ZLIB_FINISH);

                        if ($output === false) {
                            $this->fail('Le fichier PNG est invalide.');
                        }

                        $this->pngConsumeInflated(
                            $output,
                            $rawBytes,
                            $expectedRawBytes,
                            $segments,
                            $segmentIndex,
                            $rowIndex,
                            $rowOffset,
                        );
                    }

                    if (inflate_get_status($inflate) !== ZLIB_STREAM_END
                        || inflate_get_read_len($inflate) !== $idatBytes
                        || $rawBytes !== $expectedRawBytes
                        || $segmentIndex !== count($segments)
                        || $rowIndex !== 0
                        || $rowOffset !== 0) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    $seenIend = true;
                    $offset += 12;

                    if ($offset !== $size) {
                        $this->fail('Le fichier PNG est invalide.');
                    }

                    break;
                }

                if (ctype_upper($type[0])) {
                    $this->fail('Le fichier PNG contient un chunk critique inconnu.');
                }

                if ($seenIdat) {
                    $idatEnded = true;
                }

                $crc = hash_init('crc32b');
                hash_update($crc, $type);
                $remaining = $length;

                while ($remaining > 0) {
                    $chunk = $this->pngReadExact($handle, min(self::PNG_INFLATE_CHUNK_BYTES, $remaining));
                    hash_update($crc, $chunk);
                    $remaining -= strlen($chunk);
                }

                $storedCrc = $this->pngReadExact($handle, 4);

                if (strtoupper(hash_final($crc)) !== strtoupper(bin2hex($storedCrc))) {
                    $this->fail('Le fichier PNG est invalide.');
                }

                $offset += 12 + $length;
            }

            if (! $seenIend) {
                $this->fail('Le fichier PNG est invalide.');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array{width: int, height: int, bitDepth: int, colorType: int, interlace: int}
     */
    private function parsePngIhdr(string $ihdr): array
    {
        $values = unpack('Nwidth/Nheight/CbitDepth/CcolorType/Ccompression/Cfilter/Cinterlace', $ihdr);

        if ($values === false) {
            $this->fail('Le fichier PNG est invalide.');
        }

        $width = (int) $values['width'];
        $height = (int) $values['height'];
        $bitDepth = (int) $values['bitDepth'];
        $colorType = (int) $values['colorType'];
        $interlace = (int) $values['interlace'];

        if ($width < 1 || $height < 1
            || $width > self::MAX_PNG_DIMENSION || $height > self::MAX_PNG_DIMENSION
            || $width > intdiv(self::MAX_PNG_PIXELS, $height)) {
            $this->fail('Les dimensions du fichier PNG sont excessives.');
        }

        $validBitDepths = match ($colorType) {
            0 => [1, 2, 4, 8, 16],
            2, 4, 6 => [8, 16],
            3 => [1, 2, 4, 8],
            default => [],
        };

        if (! in_array($bitDepth, $validBitDepths, true)
            || (int) $values['compression'] !== 0
            || (int) $values['filter'] !== 0
            || ! in_array($interlace, [0, 1], true)) {
            $this->fail('Le fichier PNG est invalide.');
        }

        return [
            'width' => $width,
            'height' => $height,
            'bitDepth' => $bitDepth,
            'colorType' => $colorType,
            'interlace' => $interlace,
        ];
    }

    /**
     * @return array{0: list<array{0: int, 1: int}>, 1: int}
     */
    private function pngRowSegments(int $width, int $height, int $bitDepth, int $colorType, int $interlace): array
    {
        $channels = match ($colorType) {
            0 => 1,
            2 => 3,
            3 => 1,
            4 => 2,
            6 => 4,
            default => 0,
        };

        if ($channels === 0) {
            $this->fail('Le fichier PNG est invalide.');
        }

        $bitsPerPixel = $bitDepth * $channels;
        $segments = [];

        if ($interlace === 0) {
            $segments[] = [1 + intdiv($width * $bitsPerPixel + 7, 8), $height];
        } else {
            $passes = [
                [0, 0, 8, 8],
                [4, 0, 8, 8],
                [0, 4, 4, 8],
                [2, 0, 4, 4],
                [0, 2, 2, 4],
                [1, 0, 2, 2],
                [0, 1, 1, 2],
            ];

            foreach ($passes as [$xStart, $yStart, $xStep, $yStep]) {
                $passWidth = $width > $xStart ? intdiv($width - $xStart + $xStep - 1, $xStep) : 0;
                $passHeight = $height > $yStart ? intdiv($height - $yStart + $yStep - 1, $yStep) : 0;

                if ($passWidth > 0 && $passHeight > 0) {
                    $segments[] = [1 + intdiv($passWidth * $bitsPerPixel + 7, 8), $passHeight];
                }
            }
        }

        $expected = 0;

        foreach ($segments as [$rowBytes, $rows]) {
            $expected += $rowBytes * $rows;

            if ($expected > self::MAX_PNG_DECOMPRESSED_BYTES) {
                $this->fail('Les données PNG décompressées sont excessives.');
            }
        }

        if ($expected < 1) {
            $this->fail('Le fichier PNG est invalide.');
        }

        return [$segments, $expected];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $segments
     */
    private function pngConsumeInflated(
        string $output,
        int &$rawBytes,
        int $expectedRawBytes,
        array $segments,
        int &$segmentIndex,
        int &$rowIndex,
        int &$rowOffset,
    ): void {
        $outputLength = strlen($output);

        if ($outputLength === 0) {
            return;
        }

        if ($rawBytes + $outputLength > $expectedRawBytes) {
            $this->fail('Les données PNG décompressées sont excessives.');
        }

        $position = 0;

        while ($position < $outputLength) {
            if (! isset($segments[$segmentIndex])) {
                $this->fail('Le fichier PNG est invalide.');
            }

            [$rowBytes, $rows] = $segments[$segmentIndex];

            if ($rowOffset === 0 && ord($output[$position]) > 4) {
                $this->fail('Le fichier PNG contient un filtre de ligne invalide.');
            }

            $take = min($rowBytes - $rowOffset, $outputLength - $position);
            $position += $take;
            $rowOffset += $take;
            $rawBytes += $take;

            if ($rowOffset === $rowBytes) {
                $rowOffset = 0;
                $rowIndex++;

                if ($rowIndex >= $rows) {
                    $rowIndex = 0;
                    $segmentIndex++;
                }
            }
        }
    }

    /**
     * @param  resource  $handle
     *
     * @phpstan-impure
     */
    private function pngReadExact($handle, int $length): string
    {
        if ($length < 0) {
            $this->fail('La structure du fichier est invalide.');
        }

        $data = '';

        while (strlen($data) < $length) {
            $remaining = $length - strlen($data);

            if ($remaining < 1) {
                break;
            }

            $chunk = fread($handle, $remaining);

            if ($chunk === false || $chunk === '') {
                $this->fail('Le fichier a été tronqué.');
            }

            $data .= $chunk;
        }

        return $data;
    }

    private function assertValidOoxml(string $pathname, int $size, DocumentFileFormat $format): void
    {
        if ($size < 4) {
            $this->fail('Le fichier OOXML est invalide.');
        }

        $zip = new ZipArchive;
        $opened = @$zip->open($pathname, ZipArchive::RDONLY);

        if ($opened !== true) {
            $this->fail('Le fichier OOXML est invalide.');
        }

        try {
            $numFiles = $zip->numFiles;

            if ($numFiles < 2 || $numFiles > self::MAX_OOXML_ENTRIES) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            $entries = [];
            $totalUncompressed = 0;
            $totalCompressed = 0;

            for ($index = 0; $index < $numFiles; $index++) {
                $stat = @$zip->statIndex($index);

                if ($stat === false) {
                    $this->fail('Le fichier OOXML est invalide.');
                }

                $name = $this->normalizeArchiveEntryName((string) $stat['name']);

                if (isset($entries[$name])) {
                    $this->fail('Le fichier OOXML contient une entrée dupliquée.');
                }

                $entries[$name] = $stat;
                $this->assertAllowedOoxmlEntryName($name);

                $uncompressed = (int) $stat['size'];
                $compressed = (int) $stat['comp_size'];

                if ($uncompressed < 0 || $compressed < 0
                    || $uncompressed > self::MAX_OOXML_UNCOMPRESSED_BYTES - $totalUncompressed) {
                    $this->fail('Le fichier OOXML est invalide.');
                }

                $totalUncompressed += $uncompressed;
                $totalCompressed += $compressed;
            }

            if ($totalUncompressed > 0
                && ($totalCompressed === 0 || $totalUncompressed > $totalCompressed * self::MAX_OOXML_COMPRESSION_RATIO)) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            if (! isset($entries['[Content_Types].xml'])) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            if ((int) $entries['[Content_Types].xml']['size'] > self::MAX_CONTENT_TYPES_BYTES) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            $contentTypes = @$zip->getFromName('[Content_Types].xml');

            if (! is_string($contentTypes) || strlen($contentTypes) > self::MAX_CONTENT_TYPES_BYTES) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            $this->assertValidContentTypes($contentTypes, $format);

            $mainPart = $format === DocumentFileFormat::Docx ? 'word/document.xml' : 'xl/workbook.xml';

            if (! isset($entries[$mainPart])) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            $mainPartSize = (int) $entries[$mainPart]['size'];

            if ($mainPartSize < 1 || $mainPartSize > self::MAX_MAIN_PART_BYTES) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            $mainPartXml = @$zip->getFromName($mainPart);

            if (! is_string($mainPartXml) || strlen($mainPartXml) > self::MAX_MAIN_PART_BYTES) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            $this->assertValidMainPart($mainPartXml, $format);
            $this->assertValidOoxmlRelationships($zip, $entries);
        } finally {
            @$zip->close();
        }

        $this->assertZipConsistency($pathname);
    }

    /**
     * @param  array<string, array<string, mixed>>  $entries
     */
    private function assertValidOoxmlRelationships(ZipArchive $zip, array $entries): void
    {
        foreach ($entries as $name => $stat) {
            if (! str_ends_with(strtolower($name), '.rels')) {
                continue;
            }

            $size = (int) ($stat['size'] ?? 0);

            if ($size < 1 || $size > self::MAX_RELATIONSHIPS_BYTES) {
                $this->fail('Le fichier OOXML contient une relation malformée.');
            }

            $xml = @$zip->getFromName($name);

            if (! is_string($xml) || strlen($xml) > self::MAX_RELATIONSHIPS_BYTES) {
                $this->fail('Le fichier OOXML contient une relation malformée.');
            }

            $this->assertValidOoxmlRelationshipsPart($xml);
        }
    }

    private function assertValidOoxmlRelationshipsPart(string $xml): void
    {
        $dom = $this->loadSafeXml($xml);
        $root = $dom->documentElement;
        $namespace = 'http://schemas.openxmlformats.org/package/2006/relationships';

        if (! $root instanceof DOMElement
            || $root->localName !== 'Relationships'
            || $root->namespaceURI !== $namespace) {
            $this->fail('Le fichier OOXML contient une relation malformée.');
        }

        $ids = [];

        foreach ($root->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            if ($node->localName !== 'Relationship' || $node->namespaceURI !== $namespace) {
                $this->fail('Le fichier OOXML contient une relation malformée.');
            }

            $id = $node->getAttribute('Id');
            $type = $node->getAttribute('Type');
            $target = $node->getAttribute('Target');
            $targetMode = $node->getAttribute('TargetMode');

            if ($id === '' || $type === '' || $target === '' || isset($ids[$id])) {
                $this->fail('Le fichier OOXML contient une relation malformée.');
            }

            $ids[$id] = true;

            if ($this->isForbiddenOoxmlRelationshipType($type)) {
                $this->fail('Le fichier OOXML contient un objet incorporé ou un composant actif interdit.');
            }

            if ($targetMode !== '' && $targetMode !== 'Internal' && $targetMode !== 'External') {
                $this->fail('Le fichier OOXML contient une relation malformée.');
            }

            if ($targetMode === 'External') {
                if (! $this->isAllowedExternalOoxmlRelationship($type, $target)) {
                    $this->fail('Le fichier OOXML contient une relation externe interdite.');
                }

                continue;
            }

            if (! $this->isAllowedInternalOoxmlTarget($target)) {
                $this->fail('Le fichier OOXML contient une relation interne invalide.');
            }
        }
    }

    private function assertAllowedOoxmlEntryName(string $name): void
    {
        $lowerName = strtolower($name);

        if (str_contains($lowerName, 'vbaproject.bin')
            || str_contains($lowerName, '/embeddings/')
            || str_starts_with($lowerName, 'embeddings/')
            || str_contains($lowerName, '/activex/')
            || str_starts_with($lowerName, 'activex/')
            || str_contains($lowerName, 'oleobject')) {
            $this->fail('Le fichier OOXML contient un objet incorporé ou un composant actif interdit.');
        }
    }

    private function isForbiddenOoxmlRelationshipType(string $type): bool
    {
        $type = strtolower($type);

        foreach ([
            '/oleobject',
            '/package',
            '/control',
            '/activex',
            '/activexcontrol',
            '/vbaproject',
            '/externallink',
            '/afchunk',
        ] as $suffix) {
            if (str_ends_with($type, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function isAllowedExternalOoxmlRelationship(string $type, string $target): bool
    {
        if (! str_ends_with(strtolower($type), '/hyperlink')
            || preg_match('/[\x00-\x1F\x7F]/', $target) === 1
            || str_contains($target, '\\')) {
            return false;
        }

        $scheme = parse_url($target, PHP_URL_SCHEME);

        return is_string($scheme)
            && in_array(strtolower($scheme), ['http', 'https', 'mailto'], true);
    }

    private function isAllowedInternalOoxmlTarget(string $target): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $target) === 1 || str_contains($target, '\\')) {
            return false;
        }

        // Only decode percent-encoded separators and the percent sign itself.
        // This is a bounded detection pass, not a general URI normalization.
        $probe = $target;

        for ($pass = 0; $pass < 4; $pass++) {
            $decoded = preg_replace_callback(
                '/%(2f|5c|25)/i',
                static fn (array $matches): string => match (strtolower($matches[1])) {
                    '2f' => '/',
                    '5c' => '\\',
                    default => '%',
                },
                $probe,
            );

            if (! is_string($decoded) || $decoded === $probe) {
                break;
            }

            $probe = $decoded;
        }

        $parts = preg_split('/[?#]/', $probe, 2);
        $path = is_array($parts) ? ($parts[0] ?? $probe) : $probe;

        if (str_contains($path, '\\') || str_contains($path, '//')) {
            return false;
        }

        return parse_url($target, PHP_URL_SCHEME) === null;
    }

    private function assertZipConsistency(string $pathname): void
    {
        $zip = new ZipArchive;
        $opened = @$zip->open($pathname, ZipArchive::CHECKCONS | ZipArchive::RDONLY);

        if ($opened !== true) {
            $this->fail('Le fichier OOXML est invalide.');
        }

        @$zip->close();
    }

    private function assertValidMainPart(string $xml, DocumentFileFormat $format): void
    {
        $dom = $this->loadSafeXml($xml);
        $root = $dom->documentElement;

        if (! $root instanceof DOMElement) {
            $this->fail('Le fichier OOXML est invalide.');
        }

        $namespace = $format === DocumentFileFormat::Docx
            ? 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
            : 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

        $rootName = $format === DocumentFileFormat::Docx ? 'document' : 'workbook';

        if ($root->localName !== $rootName || $root->namespaceURI !== $namespace) {
            $this->fail('Le type OOXML du fichier est incohérent.');
        }

        if ($format === DocumentFileFormat::Docx
            && $dom->getElementsByTagNameNS($namespace, 'body')->length < 1) {
            $this->fail('Le fichier OOXML est invalide.');
        }

        if ($format === DocumentFileFormat::Xlsx
            && $dom->getElementsByTagNameNS($namespace, 'sheet')->length < 1) {
            $this->fail('Le fichier OOXML est invalide.');
        }
    }

    private function normalizeArchiveEntryName(string $name): string
    {
        if ($name === '' || strlen($name) > 1024 || str_contains($name, "\0") || str_contains($name, '\\')) {
            $this->fail('Le fichier OOXML contient un chemin d’archive invalide.');
        }

        $path = str_ends_with($name, '/') ? substr($name, 0, -1) : $name;

        if ($path === '' || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            $this->fail('Le fichier OOXML contient un chemin d’archive invalide.');
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
                $this->fail('Le fichier OOXML contient un chemin d’archive invalide.');
            }
        }

        return $path;
    }

    private function assertValidContentTypes(string $contentTypes, DocumentFileFormat $format): void
    {
        $dom = $this->loadSafeXml($contentTypes);
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ct', 'http://schemas.openxmlformats.org/package/2006/content-types');
        $nodes = $xpath->query('/ct:Types/ct:Override | /ct:Types/ct:Default');

        if ($nodes === false) {
            $this->fail('Le fichier OOXML est invalide.');
        }

        $mainPart = $format === DocumentFileFormat::Docx ? 'word/document.xml' : 'xl/workbook.xml';
        $otherPart = $format === DocumentFileFormat::Docx ? 'xl/workbook.xml' : 'word/document.xml';
        $mainContentType = null;
        $hasOtherMainPart = false;

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            $contentType = $node->getAttribute('ContentType');

            if ($contentType !== ''
                && (stripos($contentType, 'macroEnabled') !== false || stripos($contentType, 'vbaProject') !== false)) {
                $this->fail('Le fichier OOXML contient une macro interdite.');
            }

            $partName = $node->getAttribute('PartName');

            if ($partName === '') {
                continue;
            }

            if (! str_starts_with($partName, '/')) {
                $this->fail('Le fichier OOXML contient un chemin de partie invalide.');
            }

            $normalizedPartName = $this->normalizeContentTypePartName($partName);

            if ($normalizedPartName === $mainPart) {
                if ($mainContentType !== null) {
                    $this->fail('Le fichier OOXML contient un type principal dupliqué.');
                }

                $mainContentType = $contentType;
            }

            if ($normalizedPartName === $otherPart) {
                $hasOtherMainPart = true;
            }

            if (str_contains(strtolower($normalizedPartName), 'vbaproject.bin')) {
                $this->fail('Le fichier OOXML contient une macro interdite.');
            }
        }

        if ($hasOtherMainPart || $mainContentType !== $format->mimeType().'.main+xml') {
            $this->fail('Le type OOXML du fichier est incohérent.');
        }
    }

    private function normalizeContentTypePartName(string $partName): string
    {
        $path = substr($partName, 1);

        if ($path === '' || str_contains($path, '\\') || str_contains($path, "\0")) {
            $this->fail('Le fichier OOXML contient un chemin de partie invalide.');
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
                $this->fail('Le fichier OOXML contient un chemin de partie invalide.');
            }
        }

        return $path;
    }

    private function loadSafeXml(string $xml): DOMDocument
    {
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            $this->fail('Le fichier OOXML contient une déclaration XML interdite.');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $dom = new DOMDocument;
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);

            libxml_clear_errors();

            if (! $loaded) {
                $this->fail('Le fichier OOXML est invalide.');
            }

            return $dom;
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    private function readBytes(string $pathname, int $offset, int $length): string
    {
        if ($length < 0) {
            $this->fail('La structure du fichier est invalide.');
        }

        if ($length === 0) {
            return '';
        }

        $handle = @fopen($pathname, 'rb');

        if ($handle === false) {
            $this->fail('Le fichier n’a pas pu être lu.');
        }

        try {
            if ($offset > 0 && fseek($handle, $offset) !== 0) {
                $this->fail('Le fichier n’a pas pu être lu.');
            }

            $data = '';

            while (strlen($data) < $length) {
                $remaining = $length - strlen($data);

                if ($remaining < 1) {
                    break;
                }

                $chunk = fread($handle, $remaining);

                if ($chunk === false) {
                    $this->fail('Le fichier n’a pas pu être lu.');
                }

                if ($chunk === '') {
                    break;
                }

                $data .= $chunk;
            }

            return $data;
        } finally {
            fclose($handle);
        }
    }

    private function unpackUint32(string $bytes): int
    {
        if (strlen($bytes) !== 4) {
            $this->fail('La structure du fichier est invalide.');
        }

        $value = unpack('Nvalue', $bytes);

        if ($value === false || ! isset($value['value'])) {
            $this->fail('La structure du fichier est invalide.');
        }

        return (int) $value['value'];
    }

    private function compensate(string $storagePath): void
    {
        try {
            /** @var FilesystemAdapter $disk */
            $disk = Storage::disk('documents');
            $disk->delete($storagePath);
        } catch (Throwable) {
            // L'échec du nettoyage ne doit pas masquer l'exception initiale.
            // Un fichier orphelin peut subsister et devra être réconcilié.
        }
    }

    private function fail(string $message = 'Le fichier est invalide.'): never
    {
        throw ValidationException::withMessages([
            'file' => [$message],
        ]);
    }
}
