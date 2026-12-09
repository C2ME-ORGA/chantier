<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use Illuminate\Support\Str;

/**
 * Generates the stable technical code of a custom field definition.
 *
 * The code is derived from the label, transliterated to ASCII, lowercased and
 * reduced to underscore-separated tokens. It is never edited by the user once
 * the definition exists.
 */
final class ClientCustomFieldCodeGenerator
{
    private const MAX_LENGTH = 64;

    private const FALLBACK = 'champ';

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

        while (isset($reserved[$candidate]) || ClientCustomFieldDefinition::query()->where('code', $candidate)->exists()) {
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
            // A purely numeric code would be indistinguishable from a
            // definition identifier in array payloads. Keep it a string.
            return 'champ_'.mb_substr($ascii, 0, self::MAX_LENGTH - strlen('champ_'));
        }

        return mb_substr($ascii, 0, self::MAX_LENGTH);
    }
}
