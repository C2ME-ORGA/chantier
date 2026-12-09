<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Data\ClientMergeConflict;
use App\Domains\Clients\Data\ClientMergeConflictType;
use App\Domains\Clients\Data\ClientMergeDecision;
use App\Domains\Clients\Data\ClientMergeField;
use App\Domains\Clients\Data\ClientMergeFieldState;
use App\Domains\Clients\Data\ClientMergePlan;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientCompanyDetail;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientIndividualDetail;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Read-only preparation of a client merge.
 *
 * The service never writes. It loads both aggregates with their archived
 * children, checks compatibility, exposes the arbitration grid, reports every
 * constraint conflict, validates the supplied decisions against the current
 * database state and builds a fingerprint of both aggregates.
 */
final class ClientMergePreflightService
{
    /** @var list<string> */
    private const COMPANY_FIELDS = [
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

    /** @var list<string> */
    private const INDIVIDUAL_FIELDS = ['title', 'first_name', 'last_name'];

    /** @var list<string> */
    private const NON_TRANSFERABLE_FIELDS = ['siren', 'vat_number'];

    /** @var array<string, string> */
    private const FIELD_LABELS = [
        'legal_name' => 'Raison sociale',
        'trade_name' => 'Nom commercial',
        'siren' => 'SIREN',
        'vat_number' => 'N° de TVA',
        'legal_form' => 'Forme juridique',
        'share_capital' => 'Capital social',
        'ape_code' => 'Code APE',
        'incorporation_date' => 'Date d’immatriculation',
        'website' => 'Site internet',
        'title' => 'Civilité',
        'first_name' => 'Prénom',
        'last_name' => 'Nom',
    ];

    public function __construct(
        private readonly SirenNormalizer $sirenNormalizer,
        private readonly ClientCustomFieldValueFormatter $customFieldValues,
    ) {}

    /**
     * @param  array<int, mixed>  $decisions
     */
    public function prepare(Client $target, Client $source, array $decisions = []): ClientMergePlan
    {
        $target = $this->reload($target);
        $source = $this->reload($source);

        $targetId = (int) $target->getKey();
        $sourceId = (int) $source->getKey();

        $conflicts = $this->compatibilityConflicts($target, $source);
        $fields = $targetId === $sourceId ? [] : $this->fields($target, $source);

        if ($targetId !== $sourceId) {
            $conflicts = array_merge(
                $conflicts,
                $this->primaryConflicts($targetId, $sourceId),
                $this->identifierLimitations($target, $source),
                $this->requiredCustomFieldConflicts($target, $source),
            );
        }

        [$conflicts, $accepted] = $this->validateDecisions($fields, $conflicts, $decisions);

        return new ClientMergePlan(
            targetId: $targetId,
            sourceId: $sourceId,
            fingerprint: $this->fingerprint($targetId, $sourceId, $accepted),
            fields: $fields,
            conflicts: $conflicts,
            decisions: $accepted,
        );
    }

    private function reload(Client $client): Client
    {
        $loaded = Client::withArchived()
            ->with(['companyDetails', 'individualDetails'])
            ->whereKey($client->getKey())
            ->first();

        if (! $loaded instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est introuvable.',
            ]);
        }

        return $loaded;
    }

    /**
     * @return list<ClientMergeConflict>
     */
    private function compatibilityConflicts(Client $target, Client $source): array
    {
        $targetId = (int) $target->getKey();
        $sourceId = (int) $source->getKey();

        if ($targetId === $sourceId) {
            return [
                new ClientMergeConflict(
                    type: ClientMergeConflictType::SameClient,
                    message: 'Une fiche client ne peut pas être fusionnée avec elle-même.',
                    fieldKey: 'target_client_id',
                ),
            ];
        }

        $conflicts = [];

        if ($source->archived_at !== null) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::SourceArchived,
                message: 'La fiche source est archivée : elle ne peut pas être fusionnée.',
                fieldKey: 'source_client_id',
            );
        }

        if ($target->archived_at !== null) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::TargetArchived,
                message: 'La fiche cible est archivée : elle ne peut pas être fusionnée.',
                fieldKey: 'target_client_id',
            );
        }

        if ($source->merged_into_client_id !== null || $source->merged_at !== null) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::SourceMerged,
                message: 'La fiche source est déjà fusionnée : elle ne peut pas être fusionnée à nouveau.',
                fieldKey: 'source_client_id',
            );
        }

        if ($target->merged_into_client_id !== null || $target->merged_at !== null) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::TargetMerged,
                message: 'La fiche cible est déjà fusionnée : elle ne peut pas absorber une autre fiche.',
                fieldKey: 'target_client_id',
            );
        }

        if ($target->type !== $source->type) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::TypeMismatch,
                message: 'Une société et un particulier ne peuvent pas être fusionnés.',
                fieldKey: 'type',
                recordIds: [$targetId, $sourceId],
            );
        }

        $targetDetails = $this->details($target);

        if ($targetDetails === null) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::MissingTargetDetails,
                message: 'Les informations principales de la fiche cible sont introuvables.',
                fieldKey: 'target_client_id',
            );

            return $conflicts;
        }

        if ($target->type === 'company') {
            $targetSiren = $this->normalizeSiren($targetDetails->getAttribute('siren'));
            $sourceSiren = $this->normalizeSiren($this->details($source)?->getAttribute('siren'));

            if ($targetSiren !== null && $sourceSiren !== null && $targetSiren !== $sourceSiren) {
                $conflicts[] = new ClientMergeConflict(
                    type: ClientMergeConflictType::SirenMismatch,
                    message: 'Les deux sociétés ont des SIREN connus différents et ne sont pas fusionnables.',
                    fieldKey: 'siren',
                    recordIds: [$targetId, $sourceId],
                );
            }

            $conflicts = array_merge($conflicts, $this->siretConflicts($source, $targetSiren));
        }

        return $conflicts;
    }

    /**
     * @return list<ClientMergeConflict>
     */
    private function siretConflicts(Client $source, ?string $targetSiren): array
    {
        if ($targetSiren === null) {
            return [];
        }

        $conflicts = [];

        $establishments = ClientEstablishment::withArchived()
            ->where('client_id', $source->getKey())
            ->orderBy('id')
            ->get();

        foreach ($establishments as $establishment) {
            $siret = $this->rawString($establishment, 'siret');

            if ($siret === null || substr($siret, 0, 9) === $targetSiren) {
                continue;
            }

            $label = $this->rawString($establishment, 'name') ?? '#'.$establishment->getKey();

            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::SiretMismatch,
                message: sprintf(
                    'Le SIRET de l’établissement « %s » ne correspond pas au SIREN de la fiche cible : la fusion est refusée.',
                    $label,
                ),
                fieldKey: 'siret',
                recordType: 'client_establishment',
                recordIds: [(int) $establishment->getKey()],
            );
        }

        return $conflicts;
    }

    /**
     * @return list<ClientMergeField>
     */
    private function fields(Client $target, Client $source): array
    {
        if ($target->type !== $source->type) {
            return [];
        }

        $targetDetails = $this->details($target);
        $sourceDetails = $this->details($source);

        $columns = $target->type === 'company' ? self::COMPANY_FIELDS : self::INDIVIDUAL_FIELDS;

        $fields = [];

        foreach ($columns as $column) {
            $targetValue = $this->rawString($targetDetails, $column);
            $sourceValue = $this->rawString($sourceDetails, $column);

            $fields[] = new ClientMergeField(
                key: $column,
                label: self::FIELD_LABELS[$column],
                targetValue: $targetValue,
                sourceValue: $sourceValue,
                state: $this->state($targetValue, $sourceValue),
                decisionAllowed: ! in_array($column, self::NON_TRANSFERABLE_FIELDS, true),
            );
        }

        return array_merge($fields, $this->customFields($target, $source));
    }

    /**
     * @return list<ClientMergeField>
     */
    private function customFields(Client $target, Client $source): array
    {
        $definitions = ClientCustomFieldDefinition::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($definitions->isEmpty()) {
            return [];
        }

        $values = ClientCustomFieldValue::query()
            ->whereIn('client_id', [$target->getKey(), $source->getKey()])
            ->get()
            ->keyBy(static fn (ClientCustomFieldValue $value): string => $value->client_id.'|'.$value->definition_id);

        $clientType = (string) $target->type;
        $fields = [];

        foreach ($definitions as $definition) {
            $targetValue = $values->get($target->getKey().'|'.$definition->getKey());
            $sourceValue = $values->get($source->getKey().'|'.$definition->getKey());

            $targetValue = $targetValue instanceof ClientCustomFieldValue ? $targetValue : null;
            $sourceValue = $sourceValue instanceof ClientCustomFieldValue ? $sourceValue : null;

            $applicable = $definition->is_active && $definition->scope->matches($clientType);

            if (! $applicable && ! $targetValue instanceof ClientCustomFieldValue && ! $sourceValue instanceof ClientCustomFieldValue) {
                continue;
            }

            $canonicalTarget = $this->customFieldValues->canonical($definition, $targetValue);
            $canonicalSource = $this->customFieldValues->canonical($definition, $sourceValue);
            $state = $this->state($canonicalTarget, $canonicalSource);

            $fields[] = new ClientMergeField(
                key: 'custom_field:'.$definition->getKey(),
                label: $definition->label,
                targetValue: $canonicalTarget,
                sourceValue: $canonicalSource,
                state: $state,
                decisionAllowed: true,
                customFieldDefinitionId: (int) $definition->getKey(),
                typeLabel: $definition->type->label(),
                decisionRequired: $state === ClientMergeFieldState::Different,
                targetDisplayValue: $this->customFieldValues->display($definition, $targetValue),
                sourceDisplayValue: $this->customFieldValues->display($definition, $sourceValue),
            );
        }

        return $fields;
    }

    /**
     * @return list<ClientMergeConflict>
     */
    private function requiredCustomFieldConflicts(Client $target, Client $source): array
    {
        if ($target->type !== $source->type) {
            return [];
        }

        $definitions = ClientCustomFieldDefinition::query()
            ->where('is_active', true)
            ->where('is_required', true)
            ->whereIn('scope', [ClientCustomFieldScope::All->value, (string) $target->type])
            ->orderBy('id')
            ->get();

        if ($definitions->isEmpty()) {
            return [];
        }

        $values = ClientCustomFieldValue::query()
            ->whereIn('client_id', [$target->getKey(), $source->getKey()])
            ->whereIn('definition_id', $definitions->pluck('id'))
            ->get()
            ->keyBy(static fn (ClientCustomFieldValue $value): string => $value->client_id.'|'.$value->definition_id);

        $conflicts = [];

        foreach ($definitions as $definition) {
            $targetValue = $values->get($target->getKey().'|'.$definition->getKey());
            $sourceValue = $values->get($source->getKey().'|'.$definition->getKey());

            $targetValue = $targetValue instanceof ClientCustomFieldValue ? $targetValue : null;
            $sourceValue = $sourceValue instanceof ClientCustomFieldValue ? $sourceValue : null;

            if ($this->customFieldValues->canonical($definition, $targetValue) !== null
                || $this->customFieldValues->canonical($definition, $sourceValue) !== null) {
                continue;
            }

            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::RequiredCustomFieldMissing,
                message: sprintf(
                    'Le champ personnalisé obligatoire « %s » doit être renseigné sur la fiche cible avant la fusion.',
                    $definition->label,
                ),
                fieldKey: 'custom_field:'.$definition->getKey(),
                recordType: 'client_custom_field_definition',
                recordIds: [(int) $definition->getKey()],
            );
        }

        return $conflicts;
    }

    /**
     * @return list<ClientMergeConflict>
     */
    private function primaryConflicts(int $targetId, int $sourceId): array
    {
        $conflicts = [];

        $activeEstablishmentIds = $this->identifierList(
            ClientEstablishment::query()
                ->whereIn('client_id', [$targetId, $sourceId])
                ->orderBy('id')
                ->pluck('id'),
        );

        $primaryContacts = ClientContact::query()
            ->where('is_primary', true)
            ->where(function (Builder $query) use ($targetId, $sourceId, $activeEstablishmentIds): void {
                $query->whereIn('client_id', [$targetId, $sourceId]);

                if ($activeEstablishmentIds !== []) {
                    $query->orWhereIn('client_establishment_id', $activeEstablishmentIds);
                }
            })
            ->orderBy('id')
            ->get();

        if ($primaryContacts->count() > 1) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::PrimaryContact,
                message: 'Les deux fiches possèdent un contact principal actif : une décision explicite est requise.',
                fieldKey: 'primary_contact',
                recordType: 'client_contact',
                recordIds: $this->identifierList($primaryContacts->map(
                    static fn (ClientContact $contact): mixed => $contact->getKey(),
                )),
            );
        }

        $directContactIds = $this->identifierList(
            ClientContact::query()
                ->whereIn('client_id', [$targetId, $sourceId])
                ->orderBy('id')
                ->pluck('id'),
        );

        foreach ($this->primaryFunctionGroups($directContactIds) as $functionId => $assignmentIds) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::PrimaryContactFunction,
                message: 'Les deux fiches possèdent un contact privilégié actif pour la même fonction : une décision explicite est requise.',
                fieldKey: 'primary_contact_function:'.$functionId,
                recordType: 'client_contact_function_assignment',
                recordIds: $assignmentIds,
            );
        }

        $directAddressIds = $this->identifierList(
            ClientAddress::query()
                ->whereIn('client_id', [$targetId, $sourceId])
                ->orderBy('id')
                ->pluck('id'),
        );

        foreach ($this->primaryAddressTypeGroups($directAddressIds) as $typeId => $assignmentIds) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::PrimaryAddressType,
                message: 'Les deux fiches possèdent une adresse principale active pour le même type : une décision explicite est requise.',
                fieldKey: 'primary_address_type:'.$typeId,
                recordType: 'client_address_type_assignment',
                recordIds: $assignmentIds,
            );
        }

        return $conflicts;
    }

    /**
     * @param  list<int>  $directContactIds
     * @return array<int, list<int>>
     */
    private function primaryFunctionGroups(array $directContactIds): array
    {
        if ($directContactIds === []) {
            return [];
        }

        $assignments = ClientContactFunctionAssignment::query()
            ->where('is_primary', true)
            ->whereIn('client_contact_id', $directContactIds)
            ->orderBy('id')
            ->get();

        /** @var array<int, list<int>> $groups */
        $groups = [];

        foreach ($assignments as $assignment) {
            $functionId = (int) $assignment->getAttribute('client_contact_function_id');
            $groups[$functionId][] = (int) $assignment->getKey();
        }

        return array_filter($groups, static fn (array $ids): bool => count($ids) > 1);
    }

    /**
     * @param  list<int>  $directAddressIds
     * @return array<int, list<int>>
     */
    private function primaryAddressTypeGroups(array $directAddressIds): array
    {
        if ($directAddressIds === []) {
            return [];
        }

        $assignments = ClientAddressTypeAssignment::query()
            ->where('is_primary', true)
            ->whereIn('client_address_id', $directAddressIds)
            ->orderBy('id')
            ->get();

        /** @var array<int, list<int>> $groups */
        $groups = [];

        foreach ($assignments as $assignment) {
            $typeId = (int) $assignment->getAttribute('client_address_type_id');
            $groups[$typeId][] = (int) $assignment->getKey();
        }

        return array_filter($groups, static fn (array $ids): bool => count($ids) > 1);
    }

    /**
     * Documents identifiers that cannot be copied without releasing a unique
     * constraint held by the source. These findings never block the merge.
     *
     * @return list<ClientMergeConflict>
     */
    private function identifierLimitations(Client $target, Client $source): array
    {
        if ($target->type !== 'company') {
            return [];
        }

        $targetDetails = $this->details($target);
        $sourceDetails = $this->details($source);

        if (! $targetDetails instanceof ClientCompanyDetail || ! $sourceDetails instanceof ClientCompanyDetail) {
            return [];
        }

        $conflicts = [];
        $targetId = (int) $target->getKey();
        $sourceId = (int) $source->getKey();

        $targetSiren = $this->rawString($targetDetails, 'siren');
        $sourceSiren = $this->rawString($sourceDetails, 'siren');

        if ($targetSiren === null && $sourceSiren !== null) {
            $conflicts[] = $this->retainedIdentifier($sourceId, 'siren', 'SIREN');
        }

        $targetVat = $this->rawString($targetDetails, 'vat_number');
        $sourceVat = $this->rawString($sourceDetails, 'vat_number');

        if ($targetVat === null && $sourceVat !== null) {
            $conflicts[] = $this->retainedIdentifier($sourceId, 'vat_number', 'numéro de TVA');
        }

        if ($targetVat !== null && $sourceVat !== null && $targetVat !== $sourceVat) {
            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::IdentifierDivergence,
                message: 'Les deux fiches portent un numéro de TVA différent : la valeur de la fiche source reste sur la source.',
                blocking: false,
                fieldKey: 'vat_number',
                recordType: 'client',
                recordIds: [$targetId, $sourceId],
            );
        }

        return $conflicts;
    }

    private function retainedIdentifier(int $sourceId, string $field, string $label): ClientMergeConflict
    {
        return new ClientMergeConflict(
            type: ClientMergeConflictType::IdentifierRetainedOnSource,
            message: sprintf(
                'Le %s de la fiche source reste sur la fiche source : il ne peut pas être repris sans libérer une contrainte d’unicité.',
                $label,
            ),
            blocking: false,
            fieldKey: $field,
            recordType: 'client',
            recordIds: [$sourceId],
        );
    }

    /**
     * @param  list<ClientMergeField>  $fields
     * @param  list<ClientMergeConflict>  $conflicts
     * @param  array<int, mixed>  $decisions
     * @return array{0: list<ClientMergeConflict>, 1: array<string, ClientMergeDecision>}
     */
    private function validateDecisions(array $fields, array $conflicts, array $decisions): array
    {
        /** @var array<string, ClientMergeDecision> $parsed */
        $parsed = [];

        foreach ($decisions as $rawDecision) {
            $decision = ClientMergeDecision::fromArray($rawDecision);

            if (! $decision instanceof ClientMergeDecision) {
                $conflicts[] = new ClientMergeConflict(
                    type: ClientMergeConflictType::InvalidDecision,
                    message: 'Une décision de fusion est malformée : une clé et une valeur sont obligatoires.',
                    fieldKey: 'decisions',
                );

                continue;
            }

            if (isset($parsed[$decision->key])) {
                $conflicts[] = new ClientMergeConflict(
                    type: ClientMergeConflictType::InvalidDecision,
                    message: sprintf('La décision « %s » est fournie plusieurs fois.', $decision->key),
                    fieldKey: $decision->key,
                );

                continue;
            }

            $parsed[$decision->key] = $decision;
        }

        $fieldsByKey = [];

        foreach ($fields as $field) {
            $fieldsByKey[$field->key] = $field;
        }

        /** @var array<string, ClientMergeConflict> $decisionConflicts */
        $decisionConflicts = [];

        foreach ($conflicts as $conflict) {
            if ($conflict->requiresDecision() && $conflict->fieldKey !== null) {
                $decisionConflicts[$conflict->fieldKey] = $conflict;
            }
        }

        /** @var array<string, ClientMergeDecision> $accepted */
        $accepted = [];

        foreach ($parsed as $key => $decision) {
            $conflict = $decisionConflicts[$key] ?? null;

            if ($conflict instanceof ClientMergeConflict) {
                if ($this->isValidDemotion($conflict, $decision)) {
                    $accepted[$key] = $decision;
                } else {
                    $conflicts[] = $this->staleDecision($key, 'La décision ne correspond plus au conflit détecté.');
                }

                continue;
            }

            $field = $fieldsByKey[$key] ?? null;

            if (! $field instanceof ClientMergeField || ! $field->requiresDecision()) {
                $conflicts[] = $this->staleDecision($key, 'La décision ne correspond à aucun arbitrage requis.');

                continue;
            }

            if ($decision->expectedTargetValue !== $field->targetValue
                || $decision->expectedSourceValue !== $field->sourceValue) {
                $conflicts[] = $this->staleDecision($key, 'Les valeurs de la fiche ont changé depuis la préparation du plan.');

                continue;
            }

            if (! $decision->isFieldChoice() || $decision->selectedValue($field) === null) {
                $conflicts[] = $this->staleDecision($key, 'La valeur retenue n’est plus disponible sur la fiche.');

                continue;
            }

            $accepted[$key] = $decision;
        }

        foreach ($fields as $field) {
            if (! $field->requiresDecision() || isset($parsed[$field->key])) {
                continue;
            }

            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::MissingDecision,
                message: sprintf('Une décision explicite est requise pour le champ « %s ».', $field->label),
                fieldKey: $field->key,
            );
        }

        foreach ($decisionConflicts as $key => $conflict) {
            if (isset($parsed[$key])) {
                continue;
            }

            $conflicts[] = new ClientMergeConflict(
                type: ClientMergeConflictType::MissingDecision,
                message: $conflict->message.' Aucune décision n’a été fournie.',
                fieldKey: $key,
            );
        }

        return [$conflicts, $accepted];
    }

    private function isValidDemotion(ClientMergeConflict $conflict, ClientMergeDecision $decision): bool
    {
        $identifier = $this->identifier($decision->value);

        if ($identifier === null || ! in_array($identifier, $conflict->recordIds, true)) {
            return false;
        }

        return match ($conflict->recordType) {
            'client_contact' => ClientContact::query()
                ->whereKey($identifier)
                ->where('is_primary', true)
                ->exists(),
            'client_contact_function_assignment' => ClientContactFunctionAssignment::query()
                ->whereKey($identifier)
                ->where('is_primary', true)
                ->exists(),
            'client_address_type_assignment' => ClientAddressTypeAssignment::query()
                ->whereKey($identifier)
                ->where('is_primary', true)
                ->exists(),
            default => false,
        };
    }

    private function staleDecision(string $key, string $message): ClientMergeConflict
    {
        return new ClientMergeConflict(
            type: ClientMergeConflictType::StaleDecision,
            message: sprintf('La décision « %s » est invalide ou obsolète : %s', $key, $message),
            fieldKey: $key,
        );
    }

    /**
     * @param  array<string, ClientMergeDecision>  $decisions
     */
    private function fingerprint(int $targetId, int $sourceId, array $decisions = []): string
    {
        $clientIds = [$targetId, $sourceId];

        $establishments = ClientEstablishment::withArchived()
            ->whereIn('client_id', $clientIds)
            ->orderBy('id')
            ->get();

        $establishmentIds = $this->identifierList($establishments->map(
            static fn (ClientEstablishment $establishment): mixed => $establishment->getKey(),
        ));

        $contacts = ClientContact::withArchived()
            ->where(function (Builder $query) use ($clientIds, $establishmentIds): void {
                $query->whereIn('client_id', $clientIds);

                if ($establishmentIds !== []) {
                    $query->orWhereIn('client_establishment_id', $establishmentIds);
                }
            })
            ->orderBy('id')
            ->get();

        $contactIds = $this->identifierList($contacts->map(
            static fn (ClientContact $contact): mixed => $contact->getKey(),
        ));

        $addresses = ClientAddress::withArchived()
            ->where(function (Builder $query) use ($clientIds, $establishmentIds): void {
                $query->whereIn('client_id', $clientIds);

                if ($establishmentIds !== []) {
                    $query->orWhereIn('client_establishment_id', $establishmentIds);
                }
            })
            ->orderBy('id')
            ->get();

        $addressIds = $this->identifierList($addresses->map(
            static fn (ClientAddress $address): mixed => $address->getKey(),
        ));

        $snapshot = [
            'clients' => $this->attributeRows(
                Client::withArchived()->whereIn('id', $clientIds)->orderBy('id')->get(),
            ),
            'company_details' => $this->attributeRows(
                ClientCompanyDetail::query()->whereIn('client_id', $clientIds)->orderBy('client_id')->get(),
            ),
            'individual_details' => $this->attributeRows(
                ClientIndividualDetail::query()->whereIn('client_id', $clientIds)->orderBy('client_id')->get(),
            ),
            'establishments' => $this->attributeRows($establishments),
            'contacts' => $this->attributeRows($contacts),
            'contact_methods' => $contactIds === [] ? [] : $this->attributeRows(
                ClientContactMethod::withArchived()->whereIn('client_contact_id', $contactIds)->orderBy('id')->get(),
            ),
            'contact_function_assignments' => $contactIds === [] ? [] : $this->attributeRows(
                ClientContactFunctionAssignment::query()->whereIn('client_contact_id', $contactIds)->orderBy('id')->get(),
            ),
            'addresses' => $this->attributeRows($addresses),
            'address_type_assignments' => $addressIds === [] ? [] : $this->attributeRows(
                ClientAddressTypeAssignment::query()->whereIn('client_address_id', $addressIds)->orderBy('id')->get(),
            ),
            'notes' => $this->attributeRows(
                ClientNote::query()->whereIn('client_id', $clientIds)->orderBy('id')->get(),
            ),
            'custom_field_definitions' => $this->attributeRows(
                ClientCustomFieldDefinition::query()->orderBy('id')->get(),
            ),
            'custom_field_values' => $this->attributeRows(
                ClientCustomFieldValue::query()->whereIn('client_id', $clientIds)->orderBy('id')->get(),
            ),
            'decisions' => $this->decisionSnapshot($decisions),
        ];

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, ClientMergeDecision>  $decisions
     * @return list<array{key: string, value: string, expected_target_value: string|null, expected_source_value: string|null}>
     */
    private function decisionSnapshot(array $decisions): array
    {
        $rows = [];

        foreach ($decisions as $key => $decision) {
            $rows[] = [
                'key' => $key,
                'value' => $decision->value,
                'expected_target_value' => $decision->expectedTargetValue,
                'expected_source_value' => $decision->expectedSourceValue,
            ];
        }

        usort($rows, static fn (array $left, array $right): int => strcmp($left['key'], $right['key']));

        return $rows;
    }

    /**
     * @param  iterable<Model>  $models
     * @return list<array<string, mixed>>
     */
    private function attributeRows(iterable $models): array
    {
        $rows = [];

        foreach ($models as $model) {
            $rows[] = $model->getAttributes();
        }

        return $rows;
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<int>
     */
    private function identifierList(iterable $values): array
    {
        $identifiers = [];

        foreach ($values as $value) {
            if (is_numeric($value)) {
                $identifiers[] = (int) $value;
            }
        }

        return $identifiers;
    }

    private function identifier(string $value): ?int
    {
        if (! ctype_digit($value)) {
            return null;
        }

        $identifier = (int) $value;

        return $identifier > 0 ? $identifier : null;
    }

    private function details(Client $client): ?Model
    {
        return $client->type === 'company' ? $client->companyDetails : $client->individualDetails;
    }

    private function normalizeSiren(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return $this->sirenNormalizer->normalize($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function rawString(?Model $model, string $attribute): ?string
    {
        if (! $model instanceof Model) {
            return null;
        }

        $value = $model->getAttribute($attribute);

        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function state(?string $targetValue, ?string $sourceValue): ClientMergeFieldState
    {
        if ($targetValue === null && $sourceValue === null) {
            return ClientMergeFieldState::BothMissing;
        }

        if ($targetValue === null) {
            return ClientMergeFieldState::SourceOnly;
        }

        if ($sourceValue === null) {
            return ClientMergeFieldState::TargetOnly;
        }

        return $targetValue === $sourceValue
            ? ClientMergeFieldState::Identical
            : ClientMergeFieldState::Different;
    }
}
