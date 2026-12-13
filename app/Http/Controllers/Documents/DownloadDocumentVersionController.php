<?php

namespace App\Http\Controllers\Documents;

use App\Domains\Documents\Data\DocumentDownload;
use App\Domains\Documents\Data\DocumentFileFormat;
use App\Domains\Documents\Exceptions\DocumentFileUnavailable;
use App\Domains\Documents\Exceptions\DocumentFileUnavailableReason;
use App\Domains\Documents\Services\DocumentVersionDownload;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class DownloadDocumentVersionController extends Controller
{
    private const CHUNK_SIZE = 8_192;

    public function __construct(
        private readonly DocumentVersionDownload $download,
    ) {}

    public function __invoke(
        Request $request,
        int $document,
        int $version,
    ): StreamedResponse|Response {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        try {
            $download = $this->download->read($user, $document, $version);
        } catch (DocumentFileUnavailable $exception) {
            $this->logUnavailable($exception, $document, $version, $user);
            $this->abortForUnavailable($exception);
        }

        if ($download === null) {
            abort(404);
        }

        try {
            $headers = $this->responseHeaders($download, $document, $version, $user);
        } catch (Throwable $exception) {
            $this->closeStream($download);

            throw $exception;
        }

        if ($request->isMethod('HEAD')) {
            $this->closeStream($download);

            return response('', 200, $headers);
        }

        try {
            return response()->streamDownload(
                function () use ($download, $document, $version, $user): void {
                    $this->stream($download, $document, $version, $user);
                },
                null,
                $headers,
            );
        } catch (Throwable $exception) {
            $this->closeStream($download);

            throw $exception;
        }
    }

    /**
     * @return array<string, string>
     */
    private function responseHeaders(
        DocumentDownload $download,
        int $documentId,
        int $versionId,
        User $actor,
    ): array {
        return [
            'Content-Type' => $download->mimeType,
            'Content-Length' => (string) $download->sizeBytes,
            'Content-Disposition' => $this->contentDisposition($download, $documentId, $versionId, $actor),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
    }

    private function contentDisposition(
        DocumentDownload $download,
        int $documentId,
        int $versionId,
        User $actor,
    ): string {
        if (! $this->isSafeFilename($download->originalName)) {
            $this->logFilenameFallback($download, $documentId, $versionId, $actor);

            return $this->fallbackContentDisposition($download->mimeType);
        }

        $fallback = $this->asciiFallback($download->originalName);

        if ($fallback === '') {
            $fallback = $this->fallbackFilename($download->mimeType);
        }

        try {
            return HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $download->originalName,
                $fallback,
            );
        } catch (InvalidArgumentException) {
            $this->logFilenameFallback($download, $documentId, $versionId, $actor);

            return $this->fallbackContentDisposition($download->mimeType);
        }
    }

    private function fallbackContentDisposition(string $mimeType): string
    {
        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $this->fallbackFilename($mimeType),
        );
    }

    private function isSafeFilename(string $filename): bool
    {
        return $filename !== ''
            && strlen($filename) <= 255
            && preg_match('//u', $filename) === 1
            && preg_match('/[\x00-\x1F\x7F]/', $filename) === 0
            && ! str_contains($filename, '/')
            && ! str_contains($filename, '\\');
    }

    private function asciiFallback(string $filename): string
    {
        $fallback = Str::ascii($filename);
        $fallback = str_replace(['%', '/', '\\'], '', $fallback);
        $fallback = preg_replace('/[\x00-\x1F\x7F]/', '', $fallback) ?? '';

        return $fallback;
    }

    private function fallbackFilename(string $mimeType): string
    {
        foreach (DocumentFileFormat::cases() as $format) {
            if ($format->mimeType() === $mimeType) {
                return 'document.'.$format->storageExtension();
            }
        }

        return 'document.bin';
    }

    private function stream(
        DocumentDownload $download,
        int $documentId,
        int $versionId,
        User $actor,
    ): void {
        $stream = $download->stream;

        if (! is_resource($stream)) {
            $this->logStreamFailure($documentId, $versionId, $actor, RuntimeException::class);

            return;
        }

        try {
            while (! feof($stream)) {
                if (connection_aborted()) {
                    return;
                }

                $chunk = fread($stream, self::CHUNK_SIZE);

                if ($chunk === false) {
                    throw new RuntimeException('La lecture du flux documentaire a échoué.');
                }

                if ($chunk === '') {
                    break;
                }

                echo $chunk;
                flush();
            }
        } catch (Throwable $exception) {
            $this->logStreamFailure($documentId, $versionId, $actor, $exception::class);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function closeStream(DocumentDownload $download): void
    {
        if (is_resource($download->stream)) {
            fclose($download->stream);
        }
    }

    private function logUnavailable(
        DocumentFileUnavailable $exception,
        int $documentId,
        int $versionId,
        User $actor,
    ): void {
        if ($exception->reason === DocumentFileUnavailableReason::Missing) {
            return;
        }

        $previous = $exception->getPrevious();

        Log::error('documents.download.unavailable', [
            'reason' => $exception->reason->value,
            'document_id' => $documentId,
            'version_id' => $versionId,
            'actor_id' => $actor->getKey(),
            'exception' => $previous !== null ? $previous::class : $exception::class,
        ]);
    }

    private function logFilenameFallback(
        DocumentDownload $download,
        int $documentId,
        int $versionId,
        User $actor,
    ): void {
        Log::warning('documents.download.filename_fallback', [
            'document_id' => $documentId,
            'version_id' => $versionId,
            'actor_id' => $actor->getKey(),
            'mime_type' => $download->mimeType,
        ]);
    }

    private function logStreamFailure(
        int $documentId,
        int $versionId,
        User $actor,
        string $exceptionClass,
    ): void {
        Log::error('documents.download.stream_failed', [
            'document_id' => $documentId,
            'version_id' => $versionId,
            'actor_id' => $actor->getKey(),
            'exception' => $exceptionClass,
        ]);
    }

    private function abortForUnavailable(DocumentFileUnavailable $exception): never
    {
        if ($exception->reason === DocumentFileUnavailableReason::ReadFailure) {
            abort(500);
        }

        abort(404);
    }
}
