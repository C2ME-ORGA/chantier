<?php

namespace App\Domains\Clients\Actions\Concerns;

use Illuminate\Validation\ValidationException;

trait BuildsClientDetails
{
    use InteractsWithClientRelations;

    protected function clientType(mixed $type): string
    {
        if (! is_string($type) || ! in_array($type, ['company', 'individual'], true)) {
            throw ValidationException::withMessages([
                'type' => 'Le type de client est invalide.',
            ]);
        }

        return $type;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function companyAttributes(array $data): array
    {
        return [
            'legal_name' => $this->requiredString(
                $data['legal_name'] ?? null,
                'legal_name',
                'La raison sociale est obligatoire pour un client entreprise.',
            ),
            'trade_name' => $this->stringOrNull($data['trade_name'] ?? null),
            'siren' => $this->stringOrNull($data['siren'] ?? null),
            'vat_number' => $this->stringOrNull($data['vat_number'] ?? null),
            'legal_form' => $this->stringOrNull($data['legal_form'] ?? null),
            'share_capital' => $this->decimalOrNull($data['share_capital'] ?? null),
            'ape_code' => $this->stringOrNull($data['ape_code'] ?? null),
            'incorporation_date' => $this->stringOrNull($data['incorporation_date'] ?? null),
            'website' => $this->stringOrNull($data['website'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function individualAttributes(array $data): array
    {
        return [
            'title' => $this->stringOrNull($data['title'] ?? null),
            'first_name' => $this->requiredString(
                $data['first_name'] ?? null,
                'first_name',
                'Le prénom est obligatoire pour un client particulier.',
            ),
            'last_name' => $this->requiredString(
                $data['last_name'] ?? null,
                'last_name',
                'Le nom est obligatoire pour un client particulier.',
            ),
        ];
    }

    private function decimalOrNull(mixed $value): int|float|string|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return trim($value);
        }

        return null;
    }
}
