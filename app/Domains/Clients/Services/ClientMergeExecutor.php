<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientMergeConflict;
use App\Domains\Clients\Data\ClientMergeConflictType;
use App\Domains\Clients\Data\ClientMergeDecision;
use App\Domains\Clients\Data\ClientMergeField;
use App\Domains\Clients\Data\ClientMergeFieldState;
use App\Domains\Clients\Data\ClientMergePlan;
use App\Domains\Clients\Data\ClientMergeResult;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transactional execution of a client merge.
 *
 * Both clients are locked in ascending identifier order, the plan is rebuilt
 * from the locked rows, every decision is revalidated, then the children are
 * transferred before the source is archived and linked to the target. Any
 * exception rolls the whole merge back, including the activity logs.
 */
final class ClientMergeExecutor
{
    public const ACTION_MERGED_IN = 'client.merged_in';

    public const ACTION_MERGED_INTO = 'client.merged_into';

    public function __construct(
        private readonly ClientMergePreflightService $preflight,
        private readonly ClientCustomFieldRequirementValidator $customFieldRequirements,
    ) {}

    /**
     * @param  array<int, mixed>  $decisions
     */
    public function execute(
        User $actor,
        Client $target,
        Client $source,
        array $decisions = [],
        ?string $expectedFingerprint = null,
    ): ClientMergeResult {
        $prepared = $this->preflight->prepare($target, $source, $decisions);

        if ($expectedFingerprint !== null && ! hash_equals($expectedFingerprint, $prepared->fingerprint)) {
            $this->refuse(new ClientMergeConflict(
                type: ClientMergeConflictType::DataChanged,
                message: 'Les fiches ont été modifiées depuis la préparation de la fusion : recommencez l’arbitrage.',
            ));
        }

        return DB::transaction(function () use ($actor, $target, $source, $decisions, $prepared): ClientMergeResult {
            [$lockedTarget, $lockedSource] = $this->lockPair($target, $source);
            $this->lockCustomFieldData($lockedTarget, $lockedSource);

            $plan = $this->preflight->prepare($lockedTarget, $lockedSource, $decisions);

            if (! hash_equals($prepared->fingerprint, $plan->fingerprint)) {
                $this->refuse(new ClientMergeConflict(
                    type: ClientMergeConflictType::DataChanged,
                    message: 'Les fiches ont été modifiées entre la préparation et l’exécution de la fusion.',
                ));
            }

            if (! $plan->isExecutable()) {
                $this->refuse(...$plan->blockingConflicts());
            }

            $mergedAt = now();

            $this->applyPrimaryDecisions($plan);
            $transferred = $this->transferChildren($lockedTarget, $lockedSource, $plan);

            // The plan already refuses a merge with a missing required custom
            // field before any write. Revalidate the persisted final target
            // state inside the transaction as a second, non-bypassable guard.
            $this->customFieldRequirements->assertSatisfied($lockedTarget);

            $this->applyFieldDecisions($plan, $lockedTarget);

            $lockedSource->markMergedInto($lockedTarget, $mergedAt);

            $activityLogIds = $this->recordActivity(
                $actor,
                $lockedTarget,
                $lockedSource,
                $plan,
                $mergedAt,
                $transferred,
            );

            return new ClientMergeResult(
                targetId: (int) $lockedTarget->getKey(),
                sourceId: (int) $lockedSource->getKey(),
                mergedAt: $mergedAt,
                appliedDecisions: array_keys($plan->decisions),
                transferred: $transferred,
                activityLogIds: $activityLogIds,
            );
        }, attempts: 3);
    }

    /**
     * @return array{0: Client, 1: Client}
     */
    private function lockPair(Client $target, Client $source): array
    {
        $targetId = (int) $target->getKey();
        $sourceId = (int) $source->getKey();

        $identifiers = [$targetId, $sourceId];
        sort($identifiers);

        $locked = Client::withArchived()
            ->whereIn('id', $identifiers)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (Client $client): int => (int) $client->getKey());

        $lockedTarget = $locked->get($targetId);
        $lockedSource = $locked->get($sourceId);

        if (! $lockedTarget instanceof Client || ! $lockedSource instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est introuvable.',
            ]);
        }

        return [$lockedTarget, $lockedSource];
    }

    private function lockCustomFieldData(Client $target, Client $source): void
    {
        // Definition changes and value writes must not race the plan rebuilt
        // below. Custom value writes lock the client row first in the domain
        // actions, so locking both clients and the value rows is sufficient.
        ClientCustomFieldDefinition::query()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        ClientCustomFieldValue::query()
            ->whereIn('client_id', [$target->getKey(), $source->getKey()])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function applyPrimaryDecisions(ClientMergePlan $plan): void
    {
        foreach ($plan->decisions as $key => $decision) {
            $identifier = $this->identifier($decision->value);

            if ($identifier === null) {
                continue;
            }

            if ($key === 'primary_contact') {
                $this->demoteContact($identifier);

                continue;
            }

            if (str_starts_with($key, 'primary_contact_function:')) {
                $this->demoteFunctionAssignment($identifier);

                continue;
            }

            if (str_starts_with($key, 'primary_address_type:')) {
                $this->demoteAddressTypeAssignment($identifier);
            }
        }
    }

    private function demoteContact(int $identifier): void
    {
        $contact = ClientContact::query()->whereKey($identifier)->first();

        if (! $contact instanceof ClientContact) {
            throw ValidationException::withMessages([
                'primary_contact' => 'Le contact à démarquer est introuvable ou archivé.',
            ]);
        }

        $contact->is_primary = false;
        $contact->save();
    }

    private function demoteFunctionAssignment(int $identifier): void
    {
        $assignment = ClientContactFunctionAssignment::query()->whereKey($identifier)->first();

        if (! $assignment instanceof ClientContactFunctionAssignment) {
            throw ValidationException::withMessages([
                'primary_contact_function' => 'L’affectation de fonction à démarquer est introuvable.',
            ]);
        }

        $assignment->is_primary = false;
        $assignment->save();
    }

    private function demoteAddressTypeAssignment(int $identifier): void
    {
        $assignment = ClientAddressTypeAssignment::query()->whereKey($identifier)->first();

        if (! $assignment instanceof ClientAddressTypeAssignment) {
            throw ValidationException::withMessages([
                'primary_address_type' => 'L’affectation de type d’adresse à démarquer est introuvable.',
            ]);
        }

        $assignment->is_primary = false;
        $assignment->save();
    }

    /**
     * @return array<string, int>
     */
    private function transferChildren(Client $target, Client $source, ClientMergePlan $plan): array
    {
        $transferred = [
            'establishments' => $this->transferEstablishments($target, $source),
            'contacts' => $this->transferContacts($target, $source),
            'addresses' => $this->transferAddresses($target, $source),
            'notes' => $this->transferNotes($target, $source),
        ];

        $customFields = $this->mergeCustomFieldValues($target, $source, $plan);

        if ($customFields > 0) {
            $transferred['custom_fields'] = $customFields;
        }

        return $transferred;
    }

    private function transferEstablishments(Client $target, Client $source): int
    {
        $establishments = ClientEstablishment::withArchived()
            ->where('client_id', $source->getKey())
            ->orderBy('id')
            ->get();

        foreach ($establishments as $establishment) {
            $establishment->transferOwnershipToClient($target);
        }

        return $establishments->count();
    }

    private function transferContacts(Client $target, Client $source): int
    {
        $contacts = ClientContact::withArchived()
            ->where('client_id', $source->getKey())
            ->orderBy('id')
            ->get();

        foreach ($contacts as $contact) {
            $contact->transferOwnershipToClient($target);
        }

        return $contacts->count();
    }

    private function transferAddresses(Client $target, Client $source): int
    {
        $addresses = ClientAddress::withArchived()
            ->where('client_id', $source->getKey())
            ->orderBy('id')
            ->get();

        foreach ($addresses as $address) {
            $address->transferOwnershipToClient($target);
        }

        return $addresses->count();
    }

    private function transferNotes(Client $target, Client $source): int
    {
        $notes = ClientNote::query()
            ->where('client_id', $source->getKey())
            ->orderBy('id')
            ->get();

        foreach ($notes as $note) {
            $note->transferOwnershipToClient($target);
        }

        return $notes->count();
    }

    /**
     * Moves source custom values to the target.
     *
     * A source-only value is transferred automatically. When both sides carry
     * a value, the plan must contain an explicit decision; the source row is
     * then either copied onto the target or discarded, and is always removed
     * from the source aggregate before it is archived.
     */
    private function mergeCustomFieldValues(Client $target, Client $source, ClientMergePlan $plan): int
    {
        $sourceValues = ClientCustomFieldValue::query()
            ->where('client_id', $source->getKey())
            ->orderBy('id')
            ->get();

        if ($sourceValues->isEmpty()) {
            return 0;
        }

        $targetValues = ClientCustomFieldValue::query()
            ->where('client_id', $target->getKey())
            ->get()
            ->keyBy(static fn (ClientCustomFieldValue $value): int => (int) $value->definition_id);

        $handled = 0;

        foreach ($sourceValues as $sourceValue) {
            $definitionId = (int) $sourceValue->definition_id;
            $field = $plan->field('custom_field:'.$definitionId);

            if (! $field instanceof ClientMergeField) {
                throw ValidationException::withMessages([
                    'merge' => 'Une valeur de champ personnalisé ne correspond à aucune définition du plan.',
                ]);
            }

            $targetValue = $targetValues->get($definitionId);
            $targetValue = $targetValue instanceof ClientCustomFieldValue ? $targetValue : null;

            if (! $targetValue instanceof ClientCustomFieldValue) {
                $sourceValue->transferOwnershipToClient($target);
                $targetValues->put($definitionId, $sourceValue);
                $handled++;

                continue;
            }

            $decision = $plan->decisions[$field->key] ?? null;

            if ($field->state === ClientMergeFieldState::Different) {
                if (! $decision instanceof ClientMergeDecision) {
                    throw ValidationException::withMessages([
                        'merge' => 'Une décision explicite est requise pour un champ personnalisé divergent.',
                    ]);
                }

                if ($decision->value === ClientMergeDecision::CHOICE_SOURCE) {
                    $this->copyCustomFieldValue($sourceValue, $targetValue);
                }
            }

            $sourceValue->delete();
            $handled++;
        }

        return $handled;
    }

    private function copyCustomFieldValue(ClientCustomFieldValue $source, ClientCustomFieldValue $target): void
    {
        $target->fill([
            'value_text' => $source->getAttribute('value_text'),
            'value_integer' => $source->getAttribute('value_integer'),
            'value_decimal' => $source->getAttribute('value_decimal'),
            'value_date' => $source->getAttribute('value_date'),
            'value_boolean' => $source->getAttribute('value_boolean'),
        ])->save();
    }

    private function applyFieldDecisions(ClientMergePlan $plan, Client $target): void
    {
        $changes = [];

        foreach ($plan->fields as $field) {
            if ($field->isCustomField()) {
                continue;
            }

            if (! $field->decisionAllowed) {
                continue;
            }

            $decision = $plan->decisions[$field->key] ?? null;

            if (! $decision instanceof ClientMergeDecision) {
                continue;
            }

            $value = $decision->value === ClientMergeDecision::CHOICE_SOURCE
                ? $field->sourceValue
                : $field->targetValue;

            if ($value === null || $value === $field->targetValue) {
                continue;
            }

            $changes[$field->key] = $value;
        }

        if ($changes === []) {
            return;
        }

        $details = $target->type === 'company'
            ? $target->companyDetails
            : $target->individualDetails;

        if (! $details instanceof Model) {
            throw ValidationException::withMessages([
                'target_client_id' => 'Les informations principales de la fiche cible sont introuvables.',
            ]);
        }

        $details->fill($changes)->save();
    }

    /**
     * @param  array<string, int>  $transferred
     * @return list<int>
     */
    private function recordActivity(
        User $actor,
        Client $target,
        Client $source,
        ClientMergePlan $plan,
        CarbonInterface $mergedAt,
        array $transferred,
    ): array {
        $context = [
            'source_client_id' => (int) $source->getKey(),
            'target_client_id' => (int) $target->getKey(),
            'source_reference' => $source->reference,
            'target_reference' => $target->reference,
            'merged_at' => $mergedAt->toIso8601String(),
            'decisions' => $this->decisionContext($plan),
            'transferred' => $transferred,
            'limitations' => $this->limitationContext($plan),
            'fingerprint' => $plan->fingerprint,
        ];

        $targetLog = ClientActivityLog::create([
            'subject_type' => $target->getMorphClass(),
            'subject_id' => $target->getKey(),
            'action' => self::ACTION_MERGED_IN,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => $mergedAt,
            'context' => $context,
        ]);

        $sourceLog = ClientActivityLog::create([
            'subject_type' => $source->getMorphClass(),
            'subject_id' => $source->getKey(),
            'action' => self::ACTION_MERGED_INTO,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => $mergedAt,
            'context' => $context,
        ]);

        return [(int) $targetLog->getKey(), (int) $sourceLog->getKey()];
    }

    /**
     * @return list<array<string, string>>
     */
    private function decisionContext(ClientMergePlan $plan): array
    {
        $entries = [];

        foreach ($plan->decisions as $key => $decision) {
            /** @var array<string, string> $entry */
            $entry = [
                'key' => $key,
                'value' => $decision->value,
            ];

            $field = $plan->field($key);

            if ($field instanceof ClientMergeField) {
                $entry['target_value'] = $field->targetValue ?? '';
                $entry['source_value'] = $field->sourceValue ?? '';
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function limitationContext(ClientMergePlan $plan): array
    {
        $entries = [];

        foreach ($plan->limitations() as $limitation) {
            $entries[] = [
                'code' => $limitation->type->value,
                'message' => $limitation->message,
                'field' => $limitation->fieldKey,
            ];
        }

        return $entries;
    }

    private function identifier(string $value): ?int
    {
        if (! ctype_digit($value)) {
            return null;
        }

        $identifier = (int) $value;

        return $identifier > 0 ? $identifier : null;
    }

    private function refuse(ClientMergeConflict ...$conflicts): never
    {
        $messages = array_values(array_map(
            static fn (ClientMergeConflict $conflict): string => $conflict->message,
            $conflicts,
        ));

        throw ValidationException::withMessages([
            'merge' => $messages === [] ? ['La fusion est refusée.'] : $messages,
        ]);
    }
}
