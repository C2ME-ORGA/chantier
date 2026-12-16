<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Models\DocumentCategory;
use Illuminate\Support\Str;

/**
 * Generates the stable technical code of a document category.
 *
 * The code is derived from the label, transliterated to ASCII, lowercased and
 * reduced to underscore-separated tokens. It is never edited once created.
 */
final class DocumentCategoryCodeGenerator
{
    public const MAX_LENGTH = 50;

    private const FALLBACK = 'categorie';

    /**
     * @param  list<string>  $reservedCodes  Codes already attempted during the
     *                                       current creation, so a retry never
     *                                       reuses the same candidate.
     */
    public function generate(string $label, array $reservedCodes = []): string
    {
        $base = $this->baseCode($label);
        $reserved = array_fill_keys($reservedCodes, true);
        $candidate = $base;
        $suffix = 2;

        while (isset($reserved[$candidate]) || DocumentCategory::query()->where('code', $candidate)->exists()) {
            $suffixText = '_'.$suffix;
            $candidate = mb_substr($base, 0, self::MAX_LENGTH - strlen($suffixText)).$suffixText;
            $suffix++;
        }

        return $candidate;
    }

    private function baseCode(string $label): string
    {
        $ascii = Str::ascii(trim($label));
        $ascii = mb_strtolower($ascii);
        $ascii = (string) preg_replace('/[^a-z0-9]+/', '_', $ascii);
        $ascii = trim($ascii, '_');

        if ($ascii === '') {
            return self::FALLBACK;
        }

        if (ctype_digit($ascii)) {
            $prefix = self::FALLBACK.'_';

            return $prefix.mb_substr($ascii, 0, self::MAX_LENGTH - strlen($prefix));
        }

        return mb_substr($ascii, 0, self::MAX_LENGTH);
    }
}
