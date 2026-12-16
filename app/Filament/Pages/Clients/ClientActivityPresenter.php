<?php

namespace App\Filament\Pages\Clients;

use App\Domains\Clients\Data\ClientActivityTimelineCategory;
use App\Domains\Clients\Data\ClientActivityTimelineEntry;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Services\ClientCommercialConditionPresenter;
use App\Filament\Pages\Documents\DocumentTypePresenter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Mise en forme métier de la timeline client.
 *
 * Les clés techniques du journal ne sont jamais exposées : seuls les champs
 * connus sont traduits et présentés. Les clés non interprétables sont ignorées
 * sans modifier les données stockées.
 */
final class ClientActivityPresenter
{
    private const CLIENT_FIELDS = [
        'type' => 'Type de client',
        'legal_name' => 'Raison sociale',
        'trade_name' => 'Nom commercial',
        'siren' => 'SIREN',
        'vat_number' => 'N° de TVA intracommunautaire',
        'legal_form' => 'Forme juridique',
        'share_capital' => 'Capital social',
        'ape_code' => 'Code APE',
        'incorporation_date' => 'Date de création',
        'website' => 'Site internet',
        'title' => 'Civilité',
        'first_name' => 'Prénom',
        'last_name' => 'Nom',
    ];

    private const ESTABLISHMENT_FIELDS = [
        'name' => 'Nom de l’établissement',
        'siret' => 'SIRET',
        'is_head_office' => 'Siège social',
    ];

    private const CONTACT_FIELDS = [
        'title' => 'Civilité',
        'first_name' => 'Prénom',
        'last_name' => 'Nom',
        'job_title' => 'Fonction',
        'is_primary' => 'Contact principal',
    ];

    private const ADDRESS_FIELDS = [
        'label' => 'Libellé',
        'line_1' => 'Ligne 1',
        'line_2' => 'Ligne 2',
        'line_3' => 'Ligne 3',
        'postal_code' => 'Code postal',
        'city' => 'Ville',
        'region' => 'Région',
        'country_code' => 'Code pays',
        'country' => 'Pays',
    ];

    private const COMMERCIAL_FIELDS = [
        'payment_term_days' => 'Délai de paiement',
        'payment_due_rule' => 'Mode de calcul de l’échéance',
        'payment_method' => 'Mode de paiement',
        'billing_address_id' => 'Adresse de facturation',
        'late_payment_penalty_rate' => 'Taux des pénalités de retard',
        'recovery_fee_amount' => 'Indemnité forfaitaire de recouvrement',
        'discount_type' => 'Type de remise',
        'discount_value' => 'Valeur de la remise',
        'pricing_category' => 'Catégorie tarifaire',
        'currency' => 'Devise',
        'billing_notes' => 'Notes de facturation',
        'commercial_notes' => 'Conditions particulières',
    ];

    /**
     * @param  Collection<int, ClientActivityTimelineEntry>  $entries
     * @param  array<int|string, string>  $establishmentNames
     * @return list<array{date_key: string, date_label: string, entries: list<array<string, mixed>>}>
     */
    public function present(
        Collection $entries,
        array $establishmentNames = [],
        string $defaultCurrency = 'EUR',
    ): array {
        $groups = [];

        foreach ($entries as $entry) {
            $presented = match (true) {
                $entry->interaction instanceof ClientInteraction => $this->presentInteraction($entry),
                $entry->note instanceof ClientNote => $this->presentNote($entry),
                default => $this->presentLog($entry, $establishmentNames, $defaultCurrency),
            };

            if ($presented === null) {
                continue;
            }

            $occurredAt = Carbon::parse($entry->occurredAt());
            $dateKey = $occurredAt->format('Y-m-d');

            if (! isset($groups[$dateKey])) {
                $localizedOccurredAt = $occurredAt->copy()->locale('fr');

                $groups[$dateKey] = [
                    'date_key' => $dateKey,
                    'date_label' => ucfirst(
                        $localizedOccurredAt instanceof Carbon
                            ? $localizedOccurredAt->translatedFormat('l j F Y')
                            : $occurredAt->copy()->translatedFormat('l j F Y'),
                    ),
                    'entries' => [],
                ];
            }

            $groups[$dateKey]['entries'][] = $presented;
        }

        return array_values($groups);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentNote(ClientActivityTimelineEntry $entry): array
    {
        $note = $entry->note;
        $occurredAt = Carbon::parse($entry->occurredAt());

        $createdAtLabel = null;
        $createdAt = $note->created_at;

        if ($createdAt !== null && ! Carbon::parse($createdAt)->equalTo(Carbon::parse($note->noted_at))) {
            $createdAtLabel = 'Créée le '.Carbon::parse($createdAt)->format('d/m/Y H:i');
        }

        return [
            'id' => 'note-'.$note->getKey(),
            'kind' => 'note',
            'is_note' => true,
            'is_interaction' => false,
            'category_label' => 'Note',
            'category_color' => 'primary',
            'icon' => 'heroicon-o-pencil-square',
            'action_label' => 'Note ajoutée',
            'subject_label' => $this->sanitizeSubjectLabel((string) $entry->subjectLabel, 'Note'),
            'occurred_at_label' => $occurredAt->format('d/m/Y H:i'),
            'actor_label' => $note->user?->name ?: 'Utilisateur inconnu',
            'content' => (string) $note->content,
            'contact_label' => null,
            'created_at_label' => $createdAtLabel,
            'summary' => null,
            'changes' => [],
            'has_details' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentInteraction(ClientActivityTimelineEntry $entry): array
    {
        $interaction = $entry->interaction;
        $occurredAt = Carbon::parse($entry->occurredAt());
        $category = $this->interactionCategory((string) $interaction->category);
        $contactLabel = null;

        if ($interaction->relationLoaded('contact') && $interaction->contact instanceof ClientContact) {
            $contactLabel = $this->interactionContactLabel($interaction->contact);
        }

        $description = is_string($interaction->description) ? trim($interaction->description) : '';

        return [
            'id' => 'interaction-'.$interaction->getKey(),
            'kind' => 'interaction',
            'is_note' => false,
            'is_interaction' => true,
            'category_label' => $category['label'],
            'category_color' => $category['color'],
            'icon' => $category['icon'],
            'action_label' => (string) $interaction->title,
            'subject_label' => $this->sanitizeSubjectLabel((string) $entry->subjectLabel, 'Client'),
            'occurred_at_label' => $occurredAt->format('d/m/Y H:i'),
            'actor_label' => $interaction->actor?->name ?: 'Utilisateur inconnu',
            'content' => $description !== '' ? $description : null,
            'contact_label' => $contactLabel,
            'created_at_label' => null,
            'summary' => null,
            'changes' => [],
            'has_details' => false,
        ];
    }

    /**
     * @return array{label: string, color: string, icon: string}
     */
    private function interactionCategory(string $category): array
    {
        return match ($category) {
            ClientInteraction::CATEGORY_CALL => [
                'label' => ClientInteraction::CATEGORY_LABELS[ClientInteraction::CATEGORY_CALL],
                'color' => 'info',
                'icon' => 'heroicon-o-phone',
            ],
            ClientInteraction::CATEGORY_EMAIL => [
                'label' => ClientInteraction::CATEGORY_LABELS[ClientInteraction::CATEGORY_EMAIL],
                'color' => 'primary',
                'icon' => 'heroicon-o-envelope',
            ],
            ClientInteraction::CATEGORY_MEETING => [
                'label' => ClientInteraction::CATEGORY_LABELS[ClientInteraction::CATEGORY_MEETING],
                'color' => 'warning',
                'icon' => 'heroicon-o-calendar-days',
            ],
            ClientInteraction::CATEGORY_EXCHANGE => [
                'label' => ClientInteraction::CATEGORY_LABELS[ClientInteraction::CATEGORY_EXCHANGE],
                'color' => 'success',
                'icon' => 'heroicon-o-arrows-right-left',
            ],
            default => [
                'label' => 'Interaction',
                'color' => 'neutral',
                'icon' => 'heroicon-o-chat-bubble-left-right',
            ],
        };
    }

    private function interactionContactLabel(ClientContact $contact): string
    {
        $name = trim(sprintf(
            '%s %s %s',
            (string) ($contact->title ?? ''),
            (string) ($contact->first_name ?? ''),
            (string) ($contact->last_name ?? ''),
        ));

        return $name !== '' ? $name : 'Contact #'.$contact->getKey();
    }

    /**
     * @param  array<int|string, string>  $establishmentNames
     * @return array<string, mixed>|null
     */
    private function presentLog(
        ClientActivityTimelineEntry $entry,
        array $establishmentNames,
        string $defaultCurrency,
    ): ?array {
        $log = $entry->log;

        if (! $log instanceof ClientActivityLog) {
            return null;
        }

        $action = (string) $log->action;
        $category = $this->category($entry, $action);
        $changes = $this->changesForLog($log, $establishmentNames, $defaultCurrency);
        $summary = $this->summary($action, $category['label'], $changes);

        return [
            'id' => 'log-'.$log->getKey(),
            'kind' => 'event',
            'is_note' => false,
            'is_interaction' => false,
            'category_label' => $category['label'],
            'category_color' => $category['color'],
            'icon' => $category['icon'],
            'action_label' => $this->actionLabel($action),
            'subject_label' => $this->sanitizeSubjectLabel((string) $entry->subjectLabel, $category['label']),
            'occurred_at_label' => Carbon::parse($entry->occurredAt())->format('d/m/Y H:i'),
            'actor_label' => $log->actor?->name ?: 'Utilisateur inconnu',
            'content' => null,
            'contact_label' => null,
            'created_at_label' => null,
            'summary' => $summary,
            'changes' => $changes,
            'has_details' => $changes !== [],
        ];
    }

    /**
     * @return array{label: string, color: string, icon: string}
     */
    private function category(ClientActivityTimelineEntry $entry, string $action): array
    {
        if (str_starts_with($action, ClientActivityTimelineCategory::ACTION_PREFIX_DOCUMENT)) {
            return ['label' => 'Document', 'color' => 'info', 'icon' => 'heroicon-o-document-text'];
        }

        if (str_starts_with($action, ClientActivityTimelineCategory::ACTION_PREFIX_COMMERCIAL_CONDITIONS)) {
            return ['label' => 'Conditions commerciales', 'color' => 'info', 'icon' => 'heroicon-o-banknotes'];
        }

        if (str_starts_with($action, ClientActivityTimelineCategory::ACTION_PREFIX_ESTABLISHMENT) || $entry->category === 'Établissement') {
            return ['label' => 'Établissement', 'color' => 'info', 'icon' => 'heroicon-o-building-office'];
        }

        if (str_starts_with($action, ClientActivityTimelineCategory::ACTION_PREFIX_CONTACT) || $entry->category === 'Contact') {
            return ['label' => 'Contact', 'color' => 'success', 'icon' => 'heroicon-o-user-group'];
        }

        if (str_starts_with($action, ClientActivityTimelineCategory::ACTION_PREFIX_ADDRESS) || $entry->category === 'Adresse') {
            return ['label' => 'Adresse', 'color' => 'neutral', 'icon' => 'heroicon-o-map-pin'];
        }

        if (str_starts_with($action, ClientActivityTimelineCategory::ACTION_PREFIX_CLIENT) || $entry->category === 'Client') {
            return ['label' => 'Client', 'color' => 'primary', 'icon' => 'heroicon-o-user-circle'];
        }

        $label = in_array($entry->category, ['Client', 'Établissement', 'Contact', 'Adresse', 'Document', 'Note', 'Conditions commerciales'], true)
            ? $entry->category
            : 'Autre';

        return ['label' => $label, 'color' => 'neutral', 'icon' => 'heroicon-o-clock'];
    }

    private function actionLabel(string $action): string
    {
        return match ($action) {
            'archived' => 'Archivage',
            'restored' => 'Restauration',
            'client.created' => 'Création du client',
            'client.updated' => 'Modification du client',
            'client_establishment.created' => 'Création d’un établissement',
            'client_establishment.updated' => 'Modification d’un établissement',
            'client_contact.created' => 'Création d’un contact',
            'client_contact.updated' => 'Modification d’un contact',
            'client_address.created' => 'Création d’une adresse',
            'client_address.updated' => 'Modification d’une adresse',
            'client_commercial_condition.created' => 'Création des conditions commerciales',
            'client_commercial_condition.updated' => 'Modification des conditions commerciales',
            'client.merged_in' => 'Fusion de fiches (fiche conservée)',
            'client.merged_into' => 'Fusion de fiches (fiche absorbée)',
            'client_document.created' => 'Document ajouté',
            'client_document.version_added' => 'Nouvelle version ajoutée',
            default => 'Événement enregistré',
        };
    }

    /**
     * @param  array<int|string, string>  $establishmentNames
     * @return list<array{label: string, before: string|null, after: string|null, is_change: bool}>
     */
    private function changesForLog(
        ClientActivityLog $log,
        array $establishmentNames,
        string $defaultCurrency,
    ): array {
        $action = (string) $log->action;
        $context = is_array($log->context) ? $log->context : [];

        if (str_starts_with($action, 'client_document.')) {
            return $this->documentChanges($action, $context);
        }

        $entity = $this->entityForAction($action);

        if ($entity === null) {
            if (in_array($action, ['client.merged_in', 'client.merged_into'], true)) {
                return $this->mergeChanges($context);
            }

            return [];
        }

        if (str_ends_with($action, '.created')) {
            return $this->createdChanges($entity, $context, $establishmentNames, $defaultCurrency);
        }

        if (! str_ends_with($action, '.updated')) {
            return [];
        }

        $changes = [];
        $changedFields = is_array($context['changed_fields'] ?? null) ? $context['changed_fields'] : [];

        foreach ($changedFields as $field) {
            if (! is_string($field)) {
                continue;
            }

            $label = $this->fieldLabels($entity)[$field] ?? null;

            if ($label === null) {
                continue;
            }

            $isAddress = $field === 'billing_address_id';
            $previousContext = $this->previousContext($context);

            $before = $isAddress
                ? $this->billingAddressLabel($context['previous_billing_address_label'] ?? null, $context['previous_billing_address_id'] ?? null)
                : $this->formatFieldValue($entity, $field, $context['previous_'.$field] ?? null, $previousContext, $defaultCurrency);
            $after = $isAddress
                ? $this->billingAddressLabel($context['billing_address_label'] ?? null, $context[$field] ?? null)
                : $this->formatFieldValue($entity, $field, $context[$field] ?? null, $context, $defaultCurrency);

            $changes[] = [
                'label' => $label,
                'before' => $before,
                'after' => $after,
                'is_change' => true,
            ];
        }

        if (($context['attachment_changed'] ?? false) === true && in_array($entity, ['contact', 'address'], true)) {
            $changes[] = [
                'label' => 'Établissement de rattachement',
                'before' => $this->establishmentLabel($context['previous_client_establishment_id'] ?? null, $establishmentNames),
                'after' => $this->establishmentLabel($context['client_establishment_id'] ?? null, $establishmentNames),
                'is_change' => true,
            ];
        }

        if (($context['address_types_changed'] ?? false) === true && $entity === 'address') {
            $changes[] = [
                'label' => 'Types d’adresse',
                'before' => $this->addressTypesLabel($context['previous_address_types'] ?? []),
                'after' => $this->addressTypesLabel($context['address_types'] ?? []),
                'is_change' => true,
            ];
        }

        return $changes;
    }

    /**
     * Document events expose display metadata only. The document title is
     * already used as the entry subject, so it is not repeated here.
     *
     * @param  array<string, mixed>  $context
     * @return list<array{label: string, before: string|null, after: string|null, is_change: bool}>
     */
    private function documentChanges(string $action, array $context): array
    {
        $changes = [];

        if ($action === 'client_document.created') {
            $categoryName = is_string($context['document_category_name'] ?? null)
                ? trim($context['document_category_name'])
                : '';
            $legacyType = is_string($context['document_type'] ?? null) ? trim($context['document_type']) : '';
            $categoryLabel = $categoryName !== ''
                ? $categoryName
                : DocumentTypePresenter::label($legacyType);

            $changes[] = $this->documentChange('Catégorie', $categoryLabel);
        } else {
            $versionNumber = $context['version_number'] ?? null;

            if (is_int($versionNumber) || (is_string($versionNumber) && ctype_digit($versionNumber))) {
                $changes[] = $this->documentChange('Version', 'Version '.(int) $versionNumber);
            }
        }

        $fileName = $context['file_name'] ?? null;

        if (is_string($fileName) && trim($fileName) !== '') {
            $changes[] = $this->documentChange('Fichier', trim($fileName));
        }

        return $changes;
    }

    /**
     * @return array{label: string, before: null, after: string, is_change: false}
     */
    private function documentChange(string $label, string $value): array
    {
        return [
            'label' => $label,
            'before' => null,
            'after' => $value,
            'is_change' => false,
        ];
    }

    private function entityForAction(string $action): ?string
    {
        return match (true) {
            str_starts_with($action, 'client_commercial_condition.') => 'commercial_condition',
            str_starts_with($action, 'client_establishment.') => 'establishment',
            str_starts_with($action, 'client_contact.') => 'contact',
            str_starts_with($action, 'client_address.') => 'address',
            str_starts_with($action, 'client.') => 'client',
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    private function fieldLabels(string $entity): array
    {
        return match ($entity) {
            'client' => self::CLIENT_FIELDS,
            'establishment' => self::ESTABLISHMENT_FIELDS,
            'contact' => self::CONTACT_FIELDS,
            'address' => self::ADDRESS_FIELDS,
            'commercial_condition' => self::COMMERCIAL_FIELDS,
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int|string, string>  $establishmentNames
     * @return list<array{label: string, before: string|null, after: string|null, is_change: bool}>
     */
    private function createdChanges(
        string $entity,
        array $context,
        array $establishmentNames,
        string $defaultCurrency,
    ): array {
        $changes = [];

        foreach ($this->fieldLabels($entity) as $field => $label) {
            if (! array_key_exists($field, $context) || $context[$field] === null) {
                continue;
            }

            if ($field === 'billing_address_id') {
                $value = $this->billingAddressLabel(
                    $context['billing_address_label'] ?? null,
                    $context[$field],
                );
            } else {
                $value = $this->formatFieldValue($entity, $field, $context[$field], $context, $defaultCurrency);
            }

            if ($value === 'Non renseigné') {
                continue;
            }

            $changes[] = [
                'label' => $label,
                'before' => null,
                'after' => $value,
                'is_change' => false,
            ];
        }

        if (in_array($entity, ['contact', 'address'], true) && array_key_exists('client_establishment_id', $context)) {
            $changes[] = [
                'label' => 'Établissement de rattachement',
                'before' => null,
                'after' => $this->establishmentLabel($context['client_establishment_id'], $establishmentNames),
                'is_change' => false,
            ];
        }

        if ($entity === 'address' && array_key_exists('address_types', $context)) {
            $changes[] = [
                'label' => 'Types d’adresse',
                'before' => null,
                'after' => $this->addressTypesLabel($context['address_types']),
                'is_change' => false,
            ];
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{label: string, before: string|null, after: string|null, is_change: bool}>
     */
    private function mergeChanges(array $context): array
    {
        $source = $context['source_reference'] ?? null;
        $target = $context['target_reference'] ?? null;

        if (! is_string($source) || ! is_string($target) || $source === '' || $target === '') {
            return [];
        }

        return [[
            'label' => 'Références concernées',
            'before' => null,
            'after' => 'Source '.$source.' → cible '.$target,
            'is_change' => false,
        ]];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function previousContext(array $context): array
    {
        if (array_key_exists('previous_currency', $context)) {
            $context['currency'] = $context['previous_currency'];
        }

        if (array_key_exists('previous_discount_type', $context)) {
            $context['discount_type'] = $context['previous_discount_type'];
        }

        return $context;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function formatFieldValue(
        string $entity,
        string $field,
        mixed $value,
        array $context,
        string $defaultCurrency,
    ): string {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return 'Non renseigné';
        }

        if (is_array($value)) {
            return 'Non renseigné';
        }

        if ($field === 'type') {
            return ClientDossierPresenter::typeLabel(is_string($value) ? $value : null);
        }

        if (in_array($field, ['is_head_office', 'is_primary'], true)) {
            return (bool) $value ? 'Oui' : 'Non';
        }

        if ($field === 'payment_term_days') {
            $days = (int) $value;

            return $days.' jour'.($days > 1 ? 's' : '');
        }

        if ($field === 'payment_due_rule') {
            return ClientCommercialConditionPresenter::paymentDueRuleLabel(is_string($value) ? $value : null);
        }

        if ($field === 'discount_type') {
            return ClientCommercialConditionPresenter::discountTypeLabel(is_string($value) ? $value : null);
        }

        if ($field === 'payment_method') {
            return ClientDossierPresenter::paymentMethodLabel(is_string($value) ? $value : null);
        }

        if ($field === 'late_payment_penalty_rate' && is_numeric($value)) {
            return number_format((float) $value, 2, ',', ' ').' %';
        }

        if ($field === 'recovery_fee_amount' && is_numeric($value)) {
            $formatted = number_format((float) $value, 2, ',', ' ');
            $currency = is_string($context['currency'] ?? null) && trim($context['currency']) !== ''
                ? ' '.trim($context['currency'])
                : ' '.$defaultCurrency;

            return $formatted.$currency;
        }

        if ($field === 'discount_value' && is_numeric($value)) {
            $formatted = number_format((float) $value, 2, ',', ' ');
            $type = is_string($context['discount_type'] ?? null) ? $context['discount_type'] : null;
            $currency = is_string($context['currency'] ?? null) && trim($context['currency']) !== ''
                ? ' '.trim($context['currency'])
                : ' '.$defaultCurrency;

            return match ($type) {
                'percentage' => $formatted.' %',
                'fixed_amount' => $formatted.$currency,
                default => $formatted,
            };
        }

        if ($field === 'share_capital' && is_numeric($value)) {
            return number_format((float) $value, 2, ',', ' ').' €';
        }

        if ($field === 'incorporation_date' && is_string($value)) {
            try {
                return Carbon::parse($value)->format('d/m/Y');
            } catch (\Throwable) {
                return $value;
            }
        }

        if ($field === 'billing_address_id') {
            return $this->billingAddressLabel($context['billing_address_label'] ?? null, $value);
        }

        return is_scalar($value) ? (string) $value : 'Non renseigné';
    }

    private function billingAddressLabel(mixed $label, mixed $id): string
    {
        if ($id === null || $id === '') {
            if (is_string($label) && trim($label) !== '' && $this->looksLikeInternalAddressLabel($label) === false) {
                return trim($label);
            }

            return 'Aucune adresse';
        }

        if (is_string($label) && trim($label) !== '' && $this->looksLikeInternalAddressLabel($label) === false) {
            return trim($label);
        }

        return 'Adresse de facturation indisponible';
    }

    private function looksLikeInternalAddressLabel(string $label): bool
    {
        return preg_match('/^Adresse\s*#\d+$/u', trim($label)) === 1;
    }

    /**
     * @param  array<int|string, string>  $establishmentNames
     */
    private function establishmentLabel(mixed $id, array $establishmentNames): string
    {
        if ($id === null || $id === '') {
            return 'Client (direct)';
        }

        if (is_numeric($id)) {
            $establishmentId = (int) $id;

            if (array_key_exists($establishmentId, $establishmentNames)) {
                $name = trim((string) $establishmentNames[$establishmentId]);

                return $name !== '' ? $name : 'Établissement sans nom';
            }
        }

        return 'Établissement archivé ou indisponible';
    }

    private function addressTypesLabel(mixed $types): string
    {
        if (! is_array($types) || $types === []) {
            return 'Aucun type';
        }

        $labels = [];

        foreach ($types as $type) {
            if (! is_array($type)) {
                continue;
            }

            $name = is_string($type['name'] ?? null) ? trim($type['name']) : '';

            if ($name === '') {
                continue;
            }

            if (($type['is_primary'] ?? false) === true) {
                $name .= ' (principale)';
            }

            $labels[] = $name;
        }

        return $labels === [] ? 'Aucun type' : implode(', ', $labels);
    }

    private function sanitizeSubjectLabel(string $label, string $category): string
    {
        $label = trim($label);

        if ($label === '' || preg_match('/^(?:Établissement|Contact|Adresse|Client)\s*#\d+$/u', $label) === 1) {
            return match ($category) {
                'Établissement' => 'Établissement',
                'Contact' => 'Contact',
                'Adresse' => 'Adresse',
                'Client' => 'Client',
                default => '',
            };
        }

        return $label;
    }

    /**
     * @param  list<array{label: string, before: string|null, after: string|null, is_change: bool}>  $changes
     */
    private function summary(string $action, string $categoryLabel, array $changes): ?string
    {
        if (str_starts_with($action, 'client_document.')) {
            return null;
        }

        if (str_ends_with($action, '.created')) {
            return $changes === [] ? null : 'Informations initiales renseignées';
        }

        if ($changes === []) {
            return match ($action) {
                'archived' => $categoryLabel.' archivé'.($categoryLabel === 'Adresse' ? 'e' : ''),
                'restored' => $categoryLabel.' restauré'.($categoryLabel === 'Adresse' ? 'e' : ''),
                default => str_ends_with($action, '.updated') ? 'Modification enregistrée' : null,
            };
        }

        $labels = array_values(array_unique(array_map(
            static fn (array $change): string => (string) $change['label'],
            $changes,
        )));

        return count($labels) === 1
            ? 'Champ modifié : '.$labels[0]
            : count($labels).' champs modifiés : '.implode(', ', $labels);
    }
}
