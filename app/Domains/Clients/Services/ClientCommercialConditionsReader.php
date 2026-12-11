<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Contracts\ClientCommercialConditionsBillingAddress;
use App\Domains\Clients\Contracts\ClientCommercialConditionsQuery;
use App\Domains\Clients\Contracts\ClientCommercialConditionsResult;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use Carbon\CarbonImmutable;

/**
 * Internal Eloquent implementation of the commercial conditions read contract.
 *
 * The billing address is resolved with the model active scopes. An archived
 * address, an address owned by an archived establishment, a missing address or
 * an address owned by another client is never exposed as a usable address.
 */
final class ClientCommercialConditionsReader
{
    public function read(ClientCommercialConditionsQuery $query): ?ClientCommercialConditionsResult
    {
        $condition = ClientCommercialCondition::query()
            ->where('client_id', $query->clientId)
            ->with(['billingAddress.establishment'])
            ->first();

        if (! $condition instanceof ClientCommercialCondition) {
            return null;
        }

        [$billingAddress, $billingAddressUnavailable] = $this->billingAddress($condition, $query->clientId);

        return new ClientCommercialConditionsResult(
            conditionId: (int) $condition->getKey(),
            clientId: (int) $condition->client_id,
            paymentTermDays: $condition->payment_term_days === null ? null : (int) $condition->payment_term_days,
            paymentDueRule: $this->nullableString($condition->payment_due_rule),
            paymentMethod: $this->nullableString($condition->payment_method),
            billingAddressId: $condition->billing_address_id === null ? null : (int) $condition->billing_address_id,
            billingAddress: $billingAddress,
            billingAddressUnavailable: $billingAddressUnavailable,
            latePaymentPenaltyRate: $this->nullableString($condition->late_payment_penalty_rate),
            recoveryFeeAmount: $this->nullableString($condition->recovery_fee_amount),
            discountType: $this->nullableString($condition->discount_type),
            discountValue: $this->nullableString($condition->discount_value),
            pricingCategory: $this->nullableString($condition->pricing_category),
            currency: $condition->currency,
            billingNotes: $this->nullableString($condition->billing_notes),
            commercialNotes: $this->nullableString($condition->commercial_notes),
            createdAt: $condition->created_at instanceof CarbonImmutable ? $condition->created_at : null,
            updatedAt: $condition->updated_at instanceof CarbonImmutable ? $condition->updated_at : null,
        );
    }

    /**
     * @return array{0: ?ClientCommercialConditionsBillingAddress, 1: bool}
     */
    private function billingAddress(ClientCommercialCondition $condition, int $clientId): array
    {
        if ($condition->billing_address_id === null) {
            return [null, false];
        }

        $address = $condition->billingAddress;

        if (! $address instanceof ClientAddress || ! $this->addressBelongsToClient($address, $clientId)) {
            return [null, true];
        }

        return [
            new ClientCommercialConditionsBillingAddress(
                id: (int) $address->getKey(),
                label: $this->nullableString($address->label),
                line1: $this->nullableString($address->line_1),
                line2: $this->nullableString($address->line_2),
                line3: $this->nullableString($address->line_3),
                postalCode: $this->nullableString($address->postal_code),
                city: $this->nullableString($address->city),
                region: $this->nullableString($address->region),
                countryCode: $this->nullableString($address->country_code),
                country: $this->nullableString($address->country),
                establishmentId: $address->client_establishment_id === null
                    ? null
                    : (int) $address->client_establishment_id,
            ),
            false,
        ];
    }

    private function addressBelongsToClient(ClientAddress $address, int $clientId): bool
    {
        if ($address->client_id !== null) {
            return (int) $address->client_id === $clientId;
        }

        $establishment = $address->establishment;

        return $establishment !== null
            && (int) $establishment->client_id === $clientId;
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
