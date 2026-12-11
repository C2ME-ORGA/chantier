<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCommercialCondition;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientCommercialCondition> */
class ClientCommercialConditionFactory extends Factory
{
    protected $model = ClientCommercialCondition::class;

    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'payment_term_days' => 30,
            'payment_due_rule' => 'invoice_date',
            'payment_method' => 'bank_transfer',
            'billing_address_id' => null,
            'late_payment_penalty_rate' => '10.50',
            'recovery_fee_amount' => '40.00',
            'discount_type' => null,
            'discount_value' => null,
            'pricing_category' => null,
            'currency' => 'EUR',
            'billing_notes' => null,
            'commercial_notes' => null,
        ];
    }

    public function forClient(Client $client): static
    {
        return $this->state(fn (): array => ['client_id' => $client->getKey()]);
    }

    public function invoiceDate(): static
    {
        return $this->state(fn (): array => ['payment_due_rule' => 'invoice_date']);
    }

    public function endOfMonth(): static
    {
        return $this->state(fn (): array => ['payment_due_rule' => 'end_of_month']);
    }

    public function percentageDiscount(float $value = 5.0): static
    {
        return $this->state(fn (): array => [
            'discount_type' => 'percentage',
            'discount_value' => $value,
        ]);
    }

    public function fixedAmountDiscount(float $value = 100.0): static
    {
        return $this->state(fn (): array => [
            'discount_type' => 'fixed_amount',
            'discount_value' => $value,
        ]);
    }

    public function withoutOptionalFields(): static
    {
        return $this->state(fn (): array => [
            'payment_term_days' => null,
            'payment_due_rule' => null,
            'payment_method' => null,
            'billing_address_id' => null,
            'late_payment_penalty_rate' => null,
            'recovery_fee_amount' => null,
            'discount_type' => null,
            'discount_value' => null,
            'pricing_category' => null,
            'billing_notes' => null,
            'commercial_notes' => null,
        ]);
    }
}
