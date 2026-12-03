<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Normalizers\EmailNormalizer;
use App\Domains\Clients\Normalizers\PhoneNormalizer;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use App\Domains\Clients\Normalizers\VatNumberNormalizer;
use App\Domains\Clients\Rules\EmailRule;
use App\Domains\Clients\Rules\PhoneRule;
use App\Domains\Clients\Rules\SirenRule;
use App\Domains\Clients\Rules\SiretRule;
use App\Domains\Clients\Rules\VatNumberRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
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

        foreach (['siren', 'siret', 'vat_number', 'email', 'phone'] as $field) {
            if (! array_key_exists($field, $normalized)) {
                continue;
            }

            $value = $normalized[$field];

            if ($value === null || (is_string($value) && trim($value) === '')) {
                $normalized[$field] = null;

                continue;
            }

            if (! is_string($value)) {
                throw ValidationException::withMessages([
                    $field => "Le champ {$field} doit être une chaîne de caractères.",
                ]);
            }

            try {
                $normalized[$field] = match ($field) {
                    'siren' => (new SirenNormalizer)->normalize($value),
                    'siret' => (new SiretNormalizer)->normalize($value),
                    'vat_number' => (new VatNumberNormalizer)->normalize($value),
                    'email' => (new EmailNormalizer)->normalize($value),
                    'phone' => (new PhoneNormalizer)->normalize($value),
                };
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    $field => $exception->getMessage(),
                ]);
            }
        }

        $rules = [];

        if (array_key_exists('email', $normalized)) {
            $rules['email'] = ['nullable', 'string', new EmailRule];
        }

        if (array_key_exists('phone', $normalized)) {
            $rules['phone'] = ['nullable', 'string', new PhoneRule];
        }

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
