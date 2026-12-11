<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Models\User;

/**
 * Appends commercial condition events to the existing client activity log.
 *
 * The recorder only formats and persists traceability data. Authorization,
 * validation and business invariants remain in the calling actions, and the
 * caller is responsible for invoking it inside the business transaction.
 */
final class ClientCommercialConditionActivityRecorder
{
    public const ACTION_CREATED = 'client_commercial_condition.created';

    public const ACTION_UPDATED = 'client_commercial_condition.updated';

    /** @var list<string> */
    public const TRACKED_FIELDS = [
        'payment_term_days',
        'payment_due_rule',
        'payment_method',
        'billing_address_id',
        'late_payment_penalty_rate',
        'recovery_fee_amount',
        'discount_type',
        'discount_value',
        'pricing_category',
        'currency',
        'billing_notes',
        'commercial_notes',
    ];

    /**
     * @return array<string, int|string|null>
     */
    public function snapshot(ClientCommercialCondition $condition): array
    {
        return [
            'payment_term_days' => $condition->payment_term_days === null
                ? null
                : (int) $condition->payment_term_days,
            'payment_due_rule' => $condition->payment_due_rule === null
                ? null
                : (string) $condition->payment_due_rule,
            'payment_method' => $condition->payment_method === null
                ? null
                : (string) $condition->payment_method,
            'billing_address_id' => $condition->billing_address_id === null
                ? null
                : (int) $condition->billing_address_id,
            'late_payment_penalty_rate' => $condition->late_payment_penalty_rate === null
                ? null
                : (string) $condition->late_payment_penalty_rate,
            'recovery_fee_amount' => $condition->recovery_fee_amount === null
                ? null
                : (string) $condition->recovery_fee_amount,
            'discount_type' => $condition->discount_type === null
                ? null
                : (string) $condition->discount_type,
            'discount_value' => $condition->discount_value === null
                ? null
                : (string) $condition->discount_value,
            'pricing_category' => $condition->pricing_category === null
                ? null
                : (string) $condition->pricing_category,
            'currency' => (string) $condition->currency,
            'billing_notes' => $condition->billing_notes === null
                ? null
                : (string) $condition->billing_notes,
            'commercial_notes' => $condition->commercial_notes === null
                ? null
                : (string) $condition->commercial_notes,
        ];
    }

    public function recordCreated(
        User $actor,
        Client $client,
        ClientCommercialCondition $condition,
    ): ClientActivityLog {
        $snapshot = $this->snapshot($condition);

        $context = [
            'client_id' => (int) $client->getKey(),
            'client_commercial_condition_id' => (int) $condition->getKey(),
        ];

        foreach (self::TRACKED_FIELDS as $field) {
            $context[$field] = $snapshot[$field];

            if ($field === 'billing_address_id') {
                $context['billing_address_label'] = $this->billingAddressLabel(
                    is_int($snapshot[$field]) ? $snapshot[$field] : null,
                );
            }
        }

        return $this->record($client, $actor, self::ACTION_CREATED, $context);
    }

    /**
     * @param  array<string, int|string|null>  $before
     */
    public function recordUpdated(
        User $actor,
        Client $client,
        ClientCommercialCondition $condition,
        array $before,
    ): ?ClientActivityLog {
        $after = $this->snapshot($condition);
        $changedFields = [];
        $changes = [];

        foreach (self::TRACKED_FIELDS as $field) {
            $previous = $before[$field] ?? null;
            $current = $after[$field] ?? null;

            if ($previous === $current) {
                continue;
            }

            $changedFields[] = $field;
            $changes['previous_'.$field] = $previous;
            $changes[$field] = $current;

            if ($field === 'billing_address_id') {
                $changes['previous_billing_address_label'] = $this->billingAddressLabel(
                    is_int($previous) ? $previous : null,
                );
                $changes['billing_address_label'] = $this->billingAddressLabel(
                    is_int($current) ? $current : null,
                );
            }
        }

        if ($changedFields === []) {
            return null;
        }

        $context = [
            'client_id' => (int) $client->getKey(),
            'client_commercial_condition_id' => (int) $condition->getKey(),
            'changed_fields' => $changedFields,
        ] + $changes;

        return $this->record($client, $actor, self::ACTION_UPDATED, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function record(
        Client $client,
        User $actor,
        string $action,
        array $context,
    ): ClientActivityLog {
        return ClientActivityLog::create([
            'subject_type' => $client->getMorphClass(),
            'subject_id' => $client->getKey(),
            'action' => $action,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => now(),
            'context' => $context,
        ]);
    }

    private function billingAddressLabel(?int $addressId): ?string
    {
        if ($addressId === null) {
            return null;
        }

        $address = ClientAddress::withArchived()->find($addressId);

        if (! $address instanceof ClientAddress) {
            return 'Adresse #'.$addressId;
        }

        $label = trim((string) ($address->label ?: $address->line_1));
        $city = trim((string) ($address->city ?? ''));

        if ($label !== '' && $city !== '') {
            return $label.' — '.$city;
        }

        if ($label !== '') {
            return $label;
        }

        return $city !== '' ? $city : 'Adresse #'.$addressId;
    }
}
