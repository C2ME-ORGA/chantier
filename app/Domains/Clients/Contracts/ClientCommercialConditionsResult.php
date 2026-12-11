<?php

namespace App\Domains\Clients\Contracts;

use Carbon\CarbonImmutable;

/**
 * Read model of a client's commercial and billing conditions.
 *
 * Decimal values are exposed as strings with two decimal places, matching the
 * Eloquent casts and avoiding floating-point precision loss.
 */
final readonly class ClientCommercialConditionsResult
{
    public function __construct(
        public int $conditionId,
        public int $clientId,
        public ?int $paymentTermDays,
        public ?string $paymentDueRule,
        public ?string $paymentMethod,
        public ?int $billingAddressId,
        public ?ClientCommercialConditionsBillingAddress $billingAddress,
        public bool $billingAddressUnavailable,
        public ?string $latePaymentPenaltyRate,
        public ?string $recoveryFeeAmount,
        public ?string $discountType,
        public ?string $discountValue,
        public ?string $pricingCategory,
        public string $currency,
        public ?string $billingNotes,
        public ?string $commercialNotes,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $updatedAt,
    ) {}
}
