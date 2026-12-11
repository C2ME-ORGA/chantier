<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientEstablishment;

/**
 * Human-readable presentation of a client's commercial conditions.
 *
 * Technical codes are translated for display, while the stored values remain
 * unchanged. Null values stay explicit instead of being confused with empty
 * strings, and archived billing addresses remain visible without error.
 */
final class ClientCommercialConditionPresenter
{
    /** @var array<string, string> */
    private const PAYMENT_DUE_RULE_LABELS = [
        'invoice_date' => 'À compter de la date de facture',
        'end_of_month' => 'Fin de mois',
    ];

    /** @var array<string, string> */
    private const DISCOUNT_TYPE_LABELS = [
        'percentage' => 'Pourcentage',
        'fixed_amount' => 'Montant fixe',
    ];

    /**
     * @return array<string, string>
     */
    public static function paymentDueRuleOptions(): array
    {
        return self::PAYMENT_DUE_RULE_LABELS;
    }

    /**
     * @return array<string, string>
     */
    public static function discountTypeOptions(): array
    {
        return self::DISCOUNT_TYPE_LABELS;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forClient(Client $client): ?array
    {
        $condition = $client->commercialConditions;

        if (! $condition instanceof ClientCommercialCondition) {
            return null;
        }

        $billingAddressId = $condition->billing_address_id === null
            ? null
            : (int) $condition->billing_address_id;
        $billingAddress = $billingAddressId === null
            ? null
            : ClientAddress::withArchived()->find($billingAddressId);
        $billingAddressEstablishment = $billingAddress?->client_establishment_id === null
            ? null
            : ClientEstablishment::withArchived()->find($billingAddress->client_establishment_id);

        return [
            'condition' => $condition,
            'billing_address' => $billingAddress,
            'billing_address_id' => $billingAddressId,
            'billing_address_archived' => $billingAddress?->archived_at !== null,
            'billing_address_establishment_archived' => $billingAddressEstablishment?->archived_at !== null,
            'billing_address_missing' => $billingAddressId !== null && ! $billingAddress instanceof ClientAddress,
            'payment_term_days' => $this->paymentTermDays($condition->payment_term_days),
            'payment_due_rule' => $this->paymentDueRuleLabel($condition->payment_due_rule),
            'payment_method' => $this->nonEmpty($condition->payment_method, 'Non renseigné'),
            'late_payment_penalty_rate' => $this->rate($condition->late_payment_penalty_rate),
            'recovery_fee_amount' => $this->amount($condition->recovery_fee_amount, $condition->currency),
            'discount_type' => $this->discountTypeLabel($condition->discount_type),
            'discount_value' => $this->discountValue($condition),
            'pricing_category' => $this->nonEmpty($condition->pricing_category, 'Non renseigné'),
            'currency' => $this->nonEmpty($condition->currency, 'Non renseigné'),
            'billing_notes' => $this->nullableString($condition->billing_notes),
            'commercial_notes' => $this->nullableString($condition->commercial_notes),
        ];
    }

    public static function paymentDueRuleLabel(?string $code): string
    {
        return $code === null ? 'Non renseigné' : (self::PAYMENT_DUE_RULE_LABELS[$code] ?? 'Non renseigné');
    }

    public static function discountTypeLabel(?string $code): string
    {
        return $code === null ? 'Non renseignée' : (self::DISCOUNT_TYPE_LABELS[$code] ?? 'Non renseignée');
    }

    private function paymentTermDays(mixed $days): string
    {
        if ($days === null) {
            return 'Non renseigné';
        }

        $days = (int) $days;

        return $days.' jour'.($days > 1 ? 's' : '');
    }

    private function rate(mixed $value): string
    {
        if ($value === null) {
            return 'Non renseigné';
        }

        return $this->formatNumber((string) $value).' %';
    }

    private function amount(mixed $value, mixed $currency): string
    {
        if ($value === null) {
            return 'Non renseigné';
        }

        return $this->formatNumber((string) $value).' '.$this->nonEmpty($currency, 'EUR');
    }

    private function discountValue(ClientCommercialCondition $condition): ?string
    {
        if ($condition->discount_type === null || $condition->discount_value === null) {
            return null;
        }

        return match ($condition->discount_type) {
            'percentage' => $this->formatNumber((string) $condition->discount_value).' %',
            'fixed_amount' => $this->formatNumber((string) $condition->discount_value).' '.$this->nonEmpty($condition->currency, 'EUR'),
            default => null,
        };
    }

    private function formatNumber(string $value): string
    {
        return number_format((float) $value, 2, ',', ' ');
    }

    private function nonEmpty(mixed $value, string $fallback): string
    {
        if (! is_string($value)) {
            return $fallback;
        }

        $value = trim($value);

        return $value === '' ? $fallback : $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return $value === '' ? null : $value;
    }
}
