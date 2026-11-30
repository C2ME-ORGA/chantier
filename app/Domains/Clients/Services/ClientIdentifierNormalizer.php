<?php

namespace App\\Domains\\Clients\\Services;

use App\\Domains\\Clients\\Normalizers\\EmailNormalizer;
use App\\Domains\\Clients\\Normalizers\\PhoneNormalizer;
use App\\Domains\\Clients\\Normalizers\\SirenNormalizer;
use App\\Domains\\Clients\\Normalizers\\SiretNormalizer;
use App\\Domains\\Clients\\Normalizers\\VatNumberNormalizer;
use App\\Domains\\Clients\\Rules\\SirenRule;
use App\\Domains\\Clients\\Rules\\SiretRule;
use App\\Domains\\Clients\\Rules\\VatNumberRule;
use Illuminate\\Support\\Facades\\Validator;
use Illuminate\\Validation\\ValidationException;
use InvalidArgumentException;

final class ClientIdentifierNormalizer
{
    /**
     * Normalize and validate the client identifier/contact fields present in the payload.
     *
     * Unrelated payload fields are preserved. Missing, null and empty optional values
     * are left as null; requiredness remains the responsibility of the calling use case.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function normalizeAndValidate(array $attributes): array
    {
        $normalized = $attributes;

        $normalizers = [
            'siren' => SirenNormalizer::class,
            'siret' => SiretNormalizer::class,
            'vat_number' => VatNumberNormalizer::class,
            'email' => EmailNormalizer::class,
            'phone' => PhoneNormalizer::class,
        ];

        foreach ($normalizers as $field => $normalizerClass) {
            if (! array_key_exists($field, $normalized)) {
                continue;
            }

            $value = $normalized[$field];

            if ($value === null || $value === '') {
                $normalized[$field] = null;

                continue;
            }

            if (! is_string($value)) {
                throw ValidationException::withMessages([
                    $field => "Le champ {$field} doit être une chaîne de caractères.",
                ]);
            }

            try {
                $normalized[$field] = (new $normalizerClass)->normalize($value);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    $field => $exception->getMessage(),
                ]);
            }
        }

        $rules = [];

        if (array_key_exists('siren', $normalized)) {
            $rules['siren'] = ['nullable', 'string', new SirenRule];
        }

        if (array_key_exists('siret', $normalized)) {
            $siren = is_string($normalized['siren'] ?? null) ? $normalized['siren'] : null;
            $rules['siret'] = ['nullable', 'string', new SiretRule($siren)];
        }

        if (array_key_exists('vat_number', $normalized)) {
            $rules['vat_number'] = ['nullable', 'string', new VatNumberRule];
        }

        Validator::make($normalized, $rules)->validate();

        return $normalized;
    }
}
