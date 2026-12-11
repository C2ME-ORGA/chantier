<?php

namespace App\Domains\Clients\Actions\Concerns;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Server-side input guards shared by the client commercial condition actions.
 *
 * Transport-level format validation remains the responsibility of the calling
 * interface. These guards are the authority for business invariants.
 */
trait ValidatesClientCommercialConditionInput
{
    private const DEFAULT_CURRENCY = 'EUR';

    private const MAX_PAYMENT_TERM_DAYS = 365;

    private const MAX_NOTE_LENGTH = 5000;

    /** @var list<string> */
    private const PAYMENT_DUE_RULES = ['invoice_date', 'end_of_month'];

    /** @var list<string> */
    private const DISCOUNT_TYPES = ['percentage', 'fixed_amount'];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function commercialConditionAttributes(array $data, bool $creating): array
    {
        $attributes = [];

        if ($creating || array_key_exists('payment_term_days', $data)) {
            $attributes['payment_term_days'] = $this->commercialPaymentTermDays($data['payment_term_days'] ?? null);
        }

        if ($creating || array_key_exists('payment_due_rule', $data)) {
            $attributes['payment_due_rule'] = $this->commercialPaymentDueRule($data['payment_due_rule'] ?? null);
        }

        if ($creating || array_key_exists('payment_method', $data)) {
            $attributes['payment_method'] = $this->commercialStringOrNull(
                $data['payment_method'] ?? null,
                'payment_method',
                'Le mode de paiement',
                50,
            );
        }

        if ($creating || array_key_exists('billing_address_id', $data)) {
            $attributes['billing_address_id'] = $this->commercialBillingAddressId($data['billing_address_id'] ?? null);
        }

        if ($creating || array_key_exists('late_payment_penalty_rate', $data)) {
            $attributes['late_payment_penalty_rate'] = $this->commercialDecimalOrNull(
                $data['late_payment_penalty_rate'] ?? null,
                'late_payment_penalty_rate',
                'Le taux des pénalités de retard',
                3,
            );
        }

        if ($creating || array_key_exists('recovery_fee_amount', $data)) {
            $attributes['recovery_fee_amount'] = $this->commercialDecimalOrNull(
                $data['recovery_fee_amount'] ?? null,
                'recovery_fee_amount',
                'L’indemnité forfaitaire de recouvrement',
                13,
            );
        }

        $hasDiscountType = array_key_exists('discount_type', $data);
        $hasDiscountValue = array_key_exists('discount_value', $data);

        if ($creating || $hasDiscountType || $hasDiscountValue) {
            $attributes += $this->commercialDiscountAttributes(
                $data['discount_type'] ?? null,
                $data['discount_value'] ?? null,
                $creating || $hasDiscountType,
                $creating || $hasDiscountValue,
            );
        }

        if ($creating || array_key_exists('pricing_category', $data)) {
            $attributes['pricing_category'] = $this->commercialStringOrNull(
                $data['pricing_category'] ?? null,
                'pricing_category',
                'La catégorie tarifaire',
                100,
            );
        }

        if ($creating || array_key_exists('currency', $data)) {
            $attributes['currency'] = $this->commercialCurrency($data['currency'] ?? null);
        }

        if ($creating || array_key_exists('billing_notes', $data)) {
            $attributes['billing_notes'] = $this->commercialStringOrNull(
                $data['billing_notes'] ?? null,
                'billing_notes',
                'Les informations de facturation',
                self::MAX_NOTE_LENGTH,
            );
        }

        if ($creating || array_key_exists('commercial_notes', $data)) {
            $attributes['commercial_notes'] = $this->commercialStringOrNull(
                $data['commercial_notes'] ?? null,
                'commercial_notes',
                'Les informations commerciales',
                self::MAX_NOTE_LENGTH,
            );
        }

        return $attributes;
    }

    /**
     * Locks the client and refuses any write on an archived or merged client.
     */
    protected function lockWritableClient(Client $client): Client
    {
        $lockedClient = Client::withArchived()
            ->whereKey($client->getKey())
            ->lockForUpdate()
            ->first();

        if (! $lockedClient instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est introuvable.',
            ]);
        }

        if ($lockedClient->merged_into_client_id !== null || $lockedClient->merged_at !== null) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est fusionné : aucune modification n’est autorisée.',
            ]);
        }

        if ($lockedClient->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est archivé : aucune modification n’est autorisée.',
            ]);
        }

        return $lockedClient;
    }

    /**
     * Resolves a billing address owned directly by the client or by one of its
     * active establishments. The active scope excludes archived addresses and
     * archived establishments.
     */
    protected function resolveBillingAddress(Client $client, ?int $addressId): ?ClientAddress
    {
        if ($addressId === null) {
            return null;
        }

        $address = ClientAddress::query()
            ->whereKey($addressId)
            ->where(function ($query) use ($client): void {
                $query->where('client_id', $client->getKey())
                    ->orWhereHas(
                        'establishment',
                        fn ($establishment) => $establishment->where('client_id', $client->getKey()),
                    );
            })
            ->first();

        if (! $address instanceof ClientAddress) {
            throw ValidationException::withMessages([
                'billing_address_id' => 'L’adresse de facturation est introuvable, archivée ou n’appartient pas à ce client.',
            ]);
        }

        return $address;
    }

    protected function isCommercialConditionUniqueViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        if ($sqlState !== '23000') {
            return false;
        }

        $message = $exception->getMessage();

        return str_contains($message, 'client_commercial_conditions_client_id_unique')
            || str_contains($message, 'client_commercial_conditions.client_id');
    }

    private function commercialPaymentTermDays(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);

            if ($value === '') {
                return null;
            }
        }

        $days = null;

        if (is_int($value)) {
            $days = $value;
        } elseif (is_string($value) && ctype_digit($value)) {
            $days = (int) $value;
        }

        if ($days === null || $days < 0 || $days > self::MAX_PAYMENT_TERM_DAYS) {
            throw ValidationException::withMessages([
                'payment_term_days' => sprintf(
                    'Le nombre de jours de règlement doit être un nombre entier compris entre 0 et %d.',
                    self::MAX_PAYMENT_TERM_DAYS,
                ),
            ]);
        }

        return $days;
    }

    private function commercialPaymentDueRule(mixed $value): ?string
    {
        $rule = $this->commercialStringOrNull($value, 'payment_due_rule', 'Le mode d’échéance', 20);

        if ($rule !== null && ! in_array($rule, self::PAYMENT_DUE_RULES, true)) {
            throw ValidationException::withMessages([
                'payment_due_rule' => 'Le mode d’échéance est invalide.',
            ]);
        }

        return $rule;
    }

    /**
     * @return array{discount_type: ?string, discount_value: ?string}
     */
    private function commercialDiscountAttributes(
        mixed $typeValue,
        mixed $valueValue,
        bool $hasType,
        bool $hasValue,
    ): array {
        if ($hasType !== $hasValue) {
            throw ValidationException::withMessages([
                'discount_type' => 'Le type et la valeur de la remise doivent être renseignés ensemble ou laissés vides.',
            ]);
        }

        if (! $hasType) {
            return ['discount_type' => null, 'discount_value' => null];
        }

        $type = $this->commercialDiscountType($typeValue);
        $value = $this->commercialDecimalOrNull(
            $valueValue,
            'discount_value',
            'La valeur de la remise',
            13,
        );

        if ($type === null && $value === null) {
            return ['discount_type' => null, 'discount_value' => null];
        }

        if ($type === null) {
            throw ValidationException::withMessages([
                'discount_type' => 'Le type de remise est obligatoire lorsque la valeur est renseignée.',
            ]);
        }

        if ($value === null) {
            throw ValidationException::withMessages([
                'discount_value' => 'La valeur de la remise est obligatoire lorsque le type est renseigné.',
            ]);
        }

        if ($type === 'percentage' && (float) $value > 100.0) {
            throw ValidationException::withMessages([
                'discount_value' => 'La remise en pourcentage ne peut pas dépasser 100.',
            ]);
        }

        return ['discount_type' => $type, 'discount_value' => $value];
    }

    private function commercialDiscountType(mixed $value): ?string
    {
        $type = $this->commercialStringOrNull($value, 'discount_type', 'Le type de remise', 20);

        if ($type !== null && ! in_array($type, self::DISCOUNT_TYPES, true)) {
            throw ValidationException::withMessages([
                'discount_type' => 'Le type de remise est invalide.',
            ]);
        }

        return $type;
    }

    private function commercialCurrency(mixed $value): string
    {
        $currency = $this->commercialStringOrNull($value, 'currency', 'La devise', 3);

        if ($currency === null) {
            return self::DEFAULT_CURRENCY;
        }

        $currency = strtoupper($currency);

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw ValidationException::withMessages([
                'currency' => 'La devise doit être un code ISO 4217 de trois lettres.',
            ]);
        }

        return $currency;
    }

    private function commercialBillingAddressId(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);

            if ($value === '') {
                return null;
            }
        }

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            $identifier = (int) $value;

            if ($identifier > 0) {
                return $identifier;
            }
        }

        throw ValidationException::withMessages([
            'billing_address_id' => 'L’identifiant de l’adresse de facturation est invalide.',
        ]);
    }

    private function commercialDecimalOrNull(mixed $value, string $field, string $label, int $maxIntegerDigits): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            if (! is_finite($value)) {
                throw ValidationException::withMessages([
                    $field => sprintf('%s doit être un nombre positif ou nul.', $label),
                ]);
            }

            $value = (string) $value;
        } elseif (is_string($value)) {
            $value = trim($value);
        } else {
            throw ValidationException::withMessages([
                $field => sprintf('%s doit être un nombre positif ou nul.', $label),
            ]);
        }

        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches) !== 1) {
            throw ValidationException::withMessages([
                $field => sprintf(
                    '%s doit être un nombre positif ou nul avec au maximum deux décimales et %d chiffres entiers.',
                    $label,
                    $maxIntegerDigits,
                ),
            ]);
        }

        $integerPart = ltrim($matches[1], '0');
        $integerPart = $integerPart === '' ? '0' : $integerPart;

        if (strlen($integerPart) > $maxIntegerDigits) {
            throw ValidationException::withMessages([
                $field => sprintf(
                    '%s doit être un nombre positif ou nul avec au maximum deux décimales et %d chiffres entiers.',
                    $label,
                    $maxIntegerDigits,
                ),
            ]);
        }

        return $integerPart.'.'.str_pad($matches[2] ?? '', 2, '0');
    }

    private function commercialStringOrNull(mixed $value, string $field, string $label, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                $field => sprintf('%s doit être une chaîne de caractères.', $label),
            ]);
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > $maxLength) {
            throw ValidationException::withMessages([
                $field => sprintf('%s ne peut pas dépasser %d caractères.', $label, $maxLength),
            ]);
        }

        return $value;
    }
}
