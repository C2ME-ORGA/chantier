<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientCompanyDetail;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientIndividualDetail;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Appends created, updated and document events for the client aggregate.
 *
 * Business values are captured only from the explicitly whitelisted fields.
 * Attachment identifiers and address type assignments are captured as separate
 * metadata and never mixed with those business fields. Contact coordinates are
 * never recorded. The recorder never derives values from request input: the
 * caller passes the authenticated actor and persisted snapshots.
 *
 * An update event is written only when a whitelisted business field, an
 * attachment or an address type assignment changed.
 *
 * Document events are attached to the client aggregate because the client
 * timeline owns their presentation. Only display metadata is stored: no
 * storage path, storage name or file content ever reaches the journal.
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

    public const ACTION_DOCUMENT_CREATED = 'client_document.created';

    public const ACTION_DOCUMENT_VERSION_ADDED = 'client_document.version_added';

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
     * Attachment metadata is kept outside the business field whitelists so it
     * can never be mistaken for an ordinary historised attribute.
     *
     * @return array{client_establishment_id: int|null}
     */
    public function snapshotContactAttachment(ClientContact $contact): array
    {
        return [
            'client_establishment_id' => $this->identifierOrNull($contact->client_establishment_id),
        ];
    }

    /**
     * @return array{
     *     client_establishment_id: int|null,
     *     address_types: list<array{id: int, code: string, name: string, is_primary: bool}>
     * }
     */
    public function snapshotAddressAttachment(ClientAddress $address): array
    {
        return [
            'client_establishment_id' => $this->identifierOrNull($address->client_establishment_id),
            'address_types' => $this->snapshotAddressTypes($address),
        ];
    }

    /**
     * Snapshot of the persisted address type assignments.
     *
     * Pivot identifiers and timestamps are deliberately excluded. The list is
     * sorted by type code and identifier so assignment order cannot produce a
     * false change.
     *
     * @return list<array{id: int, code: string, name: string, is_primary: bool}>
     */
    public function snapshotAddressTypes(ClientAddress $address): array
    {
        $assignments = $address->typeAssignments()->get();

        $typeIds = $assignments
            ->pluck('client_address_type_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $types = ClientAddressType::withArchived()->whereKey($typeIds)->get()->keyBy('id');

        return array_values($assignments
            ->map(function (ClientAddressTypeAssignment $assignment) use ($types): array {
                $typeId = (int) $assignment->client_address_type_id;
                $type = $types->get($typeId);

                return [
                    'id' => $typeId,
                    'code' => (string) $type->code,
                    'name' => (string) $type->name,
                    'is_primary' => (bool) $assignment->is_primary,
                ];
            })
            ->sortBy(static fn (array $type): string => sprintf('%s|%010d', $type['code'], $type['id']))
            ->all());
    }

    /**
     * @param  array<string, int|float|string|bool|null>  $snapshot
     * @param  array<string, mixed>  $metadata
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
     * Records the creation of a document attached to the client.
     *
     * The document domain owns the document and passes only the persisted
     * display values after its insert. The category name is stored as an
     * immutable historical snapshot so a later rename never rewrites the
     * journal. Storage locations and file content are deliberately absent.
     */
    public function recordDocumentCreated(
        User $actor,
        Client $client,
        string $title,
        string $categoryName,
        string $fileName,
    ): ClientActivityLog {
        return $this->record($actor, $client, self::ACTION_DOCUMENT_CREATED, [
            'document_title' => $title,
            'document_category_name' => $categoryName,
            // Miroir compatible N-1 : l'ancien présentateur lit encore cette clé
            // pendant la fenêtre de rollback applicatif.
            'document_type' => $categoryName,
            'file_name' => $fileName,
        ]);
    }

    /**
     * Records a new version of a document attached to the client.
     *
     * The version number must be the one actually persisted by the document
     * domain. Only display metadata is retained.
     */
    public function recordDocumentVersionAdded(
        User $actor,
        Client $client,
        string $title,
        int $versionNumber,
        string $fileName,
    ): ClientActivityLog {
        return $this->record($actor, $client, self::ACTION_DOCUMENT_VERSION_ADDED, [
            'document_title' => $title,
            'version_number' => $versionNumber,
            'file_name' => $fileName,
        ]);
    }

    /**
     * @param  array<string, int|float|string|bool|null>  $before
     * @param  array<string, int|float|string|bool|null>  $after
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $previousMetadata
     */
    public function recordUpdated(
        User $actor,
        Model $subject,
        string $action,
        array $before,
        array $after,
        array $metadata = [],
        array $previousMetadata = [],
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

        $attachmentChanged = array_key_exists('client_establishment_id', $metadata)
            && array_key_exists('client_establishment_id', $previousMetadata)
            && $previousMetadata['client_establishment_id'] !== $metadata['client_establishment_id'];

        $addressTypesChanged = false;

        if (
            array_key_exists('address_types', $metadata)
            && array_key_exists('address_types', $previousMetadata)
            && is_array($metadata['address_types'])
            && is_array($previousMetadata['address_types'])
        ) {
            $addressTypesChanged = $this->addressTypeSignature($previousMetadata['address_types'])
                !== $this->addressTypeSignature($metadata['address_types']);
        }

        if ($changedFields === [] && ! $attachmentChanged && ! $addressTypesChanged) {
            return null;
        }

        $context = $metadata + ['changed_fields' => $changedFields] + $changes;

        if ($attachmentChanged) {
            $context['attachment_changed'] = true;
            $context['previous_client_establishment_id'] = $previousMetadata['client_establishment_id'];
        }

        if ($addressTypesChanged) {
            $context['address_types_changed'] = true;
            $context['previous_address_types'] = $previousMetadata['address_types'];
        }

        return $this->record($actor, $subject, $action, $context);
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

    private function identifierOrNull(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $identifier = (int) $value;

        return $identifier > 0 ? $identifier : null;
    }

    /**
     * Stable identity of the address type assignments used for change
     * detection. Labels are kept in the event context but cannot turn a type
     * rename into an address modification.
     *
     * @param  array<mixed>  $types
     * @return list<string>
     */
    private function addressTypeSignature(array $types): array
    {
        $signature = [];

        foreach ($types as $type) {
            if (! is_array($type)) {
                continue;
            }

            $signature[] = sprintf(
                '%d:%d',
                (int) ($type['id'] ?? 0),
                (bool) ($type['is_primary'] ?? false) ? 1 : 0,
            );
        }

        sort($signature);

        return $signature;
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
