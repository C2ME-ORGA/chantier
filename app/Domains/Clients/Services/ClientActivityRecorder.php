<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientCompanyDetail;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientIndividualDetail;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Appends created and updated events for the client aggregate.
 *
 * Only the explicitly whitelisted business fields are captured. The recorder
 * never writes an update event when no whitelisted field changed and never
 * derives values from request input: the caller passes the authenticated actor
 * and persisted snapshots.
 *
 * Authorization, business invariants and transaction management remain in the
 * calling actions, which must invoke this recorder inside their transaction.
 */
final class ClientActivityRecorder
{
    public const ACTION_CLIENT_CREATED = 'client.created';

    public const ACTION_CLIENT_UPDATED = 'client.updated';

    public const ACTION_ESTABLISHMENT_CREATED = 'client_establishment.created';

    public const ACTION_ESTABLISHMENT_UPDATED = 'client_establishment.updated';

    public const ACTION_CONTACT_CREATED = 'client_contact.created';

    public const ACTION_CONTACT_UPDATED = 'client_contact.updated';

    public const ACTION_ADDRESS_CREATED = 'client_address.created';

    public const ACTION_ADDRESS_UPDATED = 'client_address.updated';

    /**
     * Business fields historised for a client and its identity details.
     *
     * The generated `reference`, owner keys, timestamps, archive/merge state
     * and custom field values are deliberately excluded.
     *
     * @var list<string>
     */
    public const CLIENT_FIELDS = [
        'type',
        ...self::COMPANY_DETAIL_FIELDS,
        ...self::INDIVIDUAL_DETAIL_FIELDS,
    ];

    /**
     * @var list<string>
     */
    private const COMPANY_DETAIL_FIELDS = [
        'legal_name',
        'trade_name',
        'siren',
        'vat_number',
        'legal_form',
        'share_capital',
        'ape_code',
        'incorporation_date',
        'website',
    ];

    /**
     * @var list<string>
     */
    private const INDIVIDUAL_DETAIL_FIELDS = [
        'title',
        'first_name',
        'last_name',
    ];

    /**
     * @var list<string>
     */
    public const ESTABLISHMENT_FIELDS = [
        'name',
        'siret',
        'is_head_office',
    ];

    /**
     * @var list<string>
     */
    public const CONTACT_FIELDS = [
        'title',
        'first_name',
        'last_name',
        'job_title',
        'is_primary',
    ];

    /**
     * @var list<string>
     */
    public const ADDRESS_FIELDS = [
        'label',
        'line_1',
        'line_2',
        'line_3',
        'postal_code',
        'city',
        'region',
        'country_code',
        'country',
    ];

    /**
     * @return array<string, int|float|string|bool|null>
     */
    public function snapshotClient(Client $client): array
    {
        $snapshot = ['type' => $client->type];

        $company = $client->companyDetails()->first();

        if ($company instanceof ClientCompanyDetail) {
            $snapshot += $this->pick($company, self::COMPANY_DETAIL_FIELDS);
        }

        $individual = $client->individualDetails()->first();

        if ($individual instanceof ClientIndividualDetail) {
            $snapshot += $this->pick($individual, self::INDIVIDUAL_DETAIL_FIELDS);
        }

        return $snapshot;
    }

    /**
     * @return array<string, int|float|string|bool|null>
     */
    public function snapshotEstablishment(ClientEstablishment $establishment): array
    {
        return $this->pick($establishment, self::ESTABLISHMENT_FIELDS);
    }

    /**
     * @return array<string, int|float|string|bool|null>
     */
    public function snapshotContact(ClientContact $contact): array
    {
        return $this->pick($contact, self::CONTACT_FIELDS);
    }

    /**
     * @return array<string, int|float|string|bool|null>
     */
    public function snapshotAddress(ClientAddress $address): array
    {
        return $this->pick($address, self::ADDRESS_FIELDS);
    }

    /**
     * @param  array<string, int|float|string|bool|null>  $snapshot
     * @param  array<string, int|string|null>  $metadata
     */
    public function recordCreated(
        User $actor,
        Model $subject,
        string $action,
        array $snapshot,
        array $metadata = [],
    ): ClientActivityLog {
        return $this->record($actor, $subject, $action, $metadata + $snapshot);
    }

    /**
     * @param  array<string, int|float|string|bool|null>  $before
     * @param  array<string, int|float|string|bool|null>  $after
     * @param  array<string, int|string|null>  $metadata
     */
    public function recordUpdated(
        User $actor,
        Model $subject,
        string $action,
        array $before,
        array $after,
        array $metadata = [],
    ): ?ClientActivityLog {
        $changedFields = [];
        $changes = [];

        foreach (array_keys($before + $after) as $field) {
            $previous = $before[$field] ?? null;
            $current = $after[$field] ?? null;

            if ($previous === $current) {
                continue;
            }

            $changedFields[] = $field;
            $changes['previous_'.$field] = $previous;
            $changes[$field] = $current;
        }

        if ($changedFields === []) {
            return null;
        }

        return $this->record(
            $actor,
            $subject,
            $action,
            $metadata + ['changed_fields' => $changedFields] + $changes,
        );
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, int|float|string|bool|null>
     */
    private function pick(Model $model, array $fields): array
    {
        $snapshot = [];

        foreach ($fields as $field) {
            $snapshot[$field] = $this->normalize($model->getAttribute($field));
        }

        return $snapshot;
    }

    private function normalize(mixed $value): int|float|string|bool|null
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value === null || is_int($value) || is_float($value) || is_string($value) || is_bool($value)) {
            return $value;
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function record(
        User $actor,
        Model $subject,
        string $action,
        array $context,
    ): ClientActivityLog {
        return ClientActivityLog::create([
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'action' => $action,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => now(),
            'context' => $context,
        ]);
    }
}
