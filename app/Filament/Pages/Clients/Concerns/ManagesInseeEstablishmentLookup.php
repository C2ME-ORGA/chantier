<?php

namespace App\Filament\Pages\Clients\Concerns;

use App\Domains\Clients\Data\InseeCompanySuggestion;
use App\Domains\Clients\Data\InseeFieldDecision;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use App\Domains\Clients\Rules\SiretRule;
use App\Domains\Clients\Services\InseeCompanyLookup;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Shared Livewire state and actions for the explicit INSEE SIRET search in
 * establishment modals.
 *
 * Mounted action data lives in `mountedActions.{index}.data`; no assumption is
 * made about the modal index. The state only contains whitelisted,
 * presentation-ready arrays built from domain DTOs. No raw INSEE payload, API
 * key or technical exception ever enters Livewire state. Proposals never
 * modify the form or persist anything until the user explicitly decides.
 */
trait ManagesInseeEstablishmentLookup
{
    /** @var array<string, string> */
    private const INSEE_ESTABLISHMENT_FIELD_LABELS = [
        'name' => 'Nom de l’établissement',
        'is_head_office' => 'Siège social',
    ];

    /** @var list<string> */
    private const INSEE_ESTABLISHMENT_ACTION_NAMES = [
        'createEstablishment',
        'editEstablishment',
    ];

    #[Locked]
    public string $inseeEstablishmentLookupStatus = 'idle';

    #[Locked]
    public ?string $inseeEstablishmentLookupMessage = null;

    /**
     * @var array{
     *     name: ?string,
     *     trade_name: ?string,
     *     legal_name: ?string,
     *     siren: ?string,
     *     siret: ?string,
     *     ape_code: ?string,
     *     legal_form_code: ?string,
     *     legal_unit_administrative_status: ?string,
     *     establishment_administrative_status: ?string,
     *     incorporation_date: ?string,
     *     address: array{
     *         line_1: ?string,
     *         line_2: ?string,
     *         line_3: ?string,
     *         postal_code: ?string,
     *         city: ?string,
     *         country_code: ?string,
     *         country: ?string
     *     }|null,
     *     is_head_office: ?bool
     * }|null
     */
    #[Locked]
    public ?array $inseeEstablishmentSuggestion = null;

    #[Locked]
    public ?string $inseeEstablishmentLookupSiret = null;

    /** @var array<string, string> */
    #[Locked]
    public array $inseeEstablishmentFieldDecisions = [];

    /** @var array<string, array{label: string, current: string, proposed: string}> */
    #[Locked]
    public array $inseeEstablishmentPendingReplacements = [];

    #[Locked]
    public ?string $inseeEstablishmentPendingConfirmationFingerprint = null;

    /**
     * @var array{
     *     applied_fields: list<string>,
     *     kept_fields: list<string>,
     *     ignored_fields: array<string, string>
     * }|null
     */
    #[Locked]
    public ?array $inseeEstablishmentApplicationResult = null;

    public function canUseInseeEstablishmentLookup(): bool
    {
        return isset($this->record)
            && $this->record->type === 'company'
            && $this->canUpdateClient();
    }

    /**
     * @return array<string, string>
     */
    public function inseeEstablishmentFieldLabels(): array
    {
        return self::INSEE_ESTABLISHMENT_FIELD_LABELS;
    }

    /**
     * @return list<array{field: string, label: string, current: string, proposed: string, decision: string, has_proposal: bool}>
     */
    public function inseeEstablishmentComparisonRows(): array
    {
        $proposal = $this->currentInseeEstablishmentProposal();

        if ($proposal === null) {
            return [];
        }

        $data = $this->inseeEstablishmentActionData();
        $rows = [];

        foreach (self::INSEE_ESTABLISHMENT_FIELD_LABELS as $field => $label) {
            $hasProposal = $this->hasInseeEstablishmentProposalForField($proposal, $field);
            $proposedValue = $this->inseeEstablishmentProposedValue($proposal, $field);
            $decision = $this->normalizeInseeEstablishmentDecision($this->inseeEstablishmentFieldDecisions[$field] ?? null);

            $rows[] = [
                'field' => $field,
                'label' => $label,
                'current' => $this->formatInseeEstablishmentFieldValue($field, $data[$field] ?? null),
                'proposed' => $hasProposal
                    ? $this->formatInseeEstablishmentFieldValue($field, $proposedValue)
                    : 'Non renseigné',
                'decision' => $decision,
                'has_proposal' => $hasProposal,
            ];
        }

        return $rows;
    }

    public function searchInseeEstablishment(): void
    {
        $context = $this->authorizeInseeEstablishmentLookup();
        $this->resetInseeEstablishmentLookupState();

        $data = is_array($this->mountedActions[$context['index']]['data'] ?? null)
            ? $this->mountedActions[$context['index']]['data']
            : [];

        $siret = $data['siret'] ?? null;

        if (! is_string($siret) || trim($siret) === '') {
            $this->inseeEstablishmentLookupStatus = 'invalid';
            $this->inseeEstablishmentLookupMessage = 'Saisissez un SIRET pour lancer la recherche dans l’INSEE.';

            return;
        }

        $siren = $this->currentClientSiren();

        if ($siren === null) {
            $this->inseeEstablishmentLookupStatus = 'invalid';
            $this->inseeEstablishmentLookupMessage = 'Le SIREN du client est manquant ou invalide. La recherche INSEE est impossible.';

            return;
        }

        $this->inseeEstablishmentLookupStatus = 'loading';

        try {
            $lookup = app(InseeCompanyLookup::class);
            $result = $lookup->searchBySiret(trim($siret), $siren);
        } catch (Throwable) {
            $this->setInseeEstablishmentLookupUnavailable();

            return;
        }

        if ($result->isInvalid()) {
            $this->inseeEstablishmentLookupStatus = 'invalid';
            $this->inseeEstablishmentLookupMessage = 'Le SIRET saisi est invalide ou incohérent avec le SIREN du client.';

            return;
        }

        if ($result->isNotFound()) {
            $this->inseeEstablishmentLookupStatus = 'not_found';
            $this->inseeEstablishmentLookupMessage = 'Aucun établissement trouvé dans le répertoire Sirene de l’INSEE pour ce SIRET. Vous pouvez poursuivre la saisie manuelle.';

            return;
        }

        if ($result->isUnavailable() || ! $result->isFound() || $result->suggestion === null) {
            $this->setInseeEstablishmentLookupUnavailable();

            return;
        }

        $suggestion = $result->suggestion;

        if (
            $suggestion->siret === null
            || $suggestion->siret !== $result->identifier
            || $suggestion->siren !== $siren
            || ! str_starts_with($suggestion->siret, $siren)
        ) {
            $this->setInseeEstablishmentLookupUnavailable();

            return;
        }

        $this->inseeEstablishmentLookupSiret = $suggestion->siret;
        $this->inseeEstablishmentSuggestion = $this->mapInseeEstablishmentSuggestion($suggestion);
        $this->inseeEstablishmentLookupStatus = 'found';
        $this->initializeInseeEstablishmentFieldDecisions($data);
    }

    public function setInseeEstablishmentFieldDecision(string $field, string $decision): void
    {
        $this->authorizeInseeEstablishmentLookup();
        $this->clearInseeEstablishmentPendingConfirmation();

        abort_unless(array_key_exists($field, self::INSEE_ESTABLISHMENT_FIELD_LABELS), 403);

        $resolved = InseeFieldDecision::tryFrom($decision);

        abort_if($resolved === null, 403);

        $proposal = $this->currentInseeEstablishmentProposal();

        abort_unless($proposal !== null, 403);

        if (! $this->hasInseeEstablishmentProposalForField($proposal, $field)
            && $resolved !== InseeFieldDecision::Keep) {
            abort(403);
        }

        $decisions = [];

        foreach (array_keys(self::INSEE_ESTABLISHMENT_FIELD_LABELS) as $allowedField) {
            $decisions[$allowedField] = $allowedField === $field
                ? $resolved->value
                : $this->normalizeInseeEstablishmentDecision($this->inseeEstablishmentFieldDecisions[$allowedField] ?? null);
        }

        $this->inseeEstablishmentFieldDecisions = $decisions;
    }

    public function applyInseeEstablishmentSuggestion(): void
    {
        $context = $this->authorizeInseeEstablishmentLookup();
        $this->clearInseeEstablishmentPendingConfirmation();

        $proposal = $this->currentInseeEstablishmentProposal();

        abort_unless($proposal !== null, 403);

        $decisions = $this->validatedInseeEstablishmentDecisions();
        $data = $context['data'];
        $replacements = $this->effectiveInseeEstablishmentReplacements($proposal, $decisions, $data);

        if ($replacements !== []) {
            $this->inseeEstablishmentPendingReplacements = $replacements;
            $this->inseeEstablishmentPendingConfirmationFingerprint = $this->inseeEstablishmentReplacementFingerprint(
                $proposal,
                $decisions,
                $data,
                $replacements,
            );

            return;
        }

        $this->performInseeEstablishmentSuggestionApplication($proposal, $decisions, $data);
    }

    public function confirmInseeEstablishmentSuggestionApplication(): void
    {
        $context = $this->authorizeInseeEstablishmentLookup();

        $pendingFingerprint = $this->inseeEstablishmentPendingConfirmationFingerprint;

        abort_if($pendingFingerprint === null || $this->inseeEstablishmentPendingReplacements === [], 403);

        $proposal = $this->currentInseeEstablishmentProposal();

        if ($proposal === null) {
            $this->clearInseeEstablishmentPendingConfirmation();
            abort(403);
        }

        $decisions = $this->validatedInseeEstablishmentDecisions();
        $data = $context['data'];
        $replacements = $this->effectiveInseeEstablishmentReplacements($proposal, $decisions, $data);
        $fingerprint = $this->inseeEstablishmentReplacementFingerprint($proposal, $decisions, $data, $replacements);

        if ($replacements === [] || ! hash_equals($pendingFingerprint, $fingerprint)) {
            $this->clearInseeEstablishmentPendingConfirmation();
            abort(403);
        }

        $this->performInseeEstablishmentSuggestionApplication($proposal, $decisions, $data);
    }

    public function cancelInseeEstablishmentSuggestionApplication(): void
    {
        $this->authorizeInseeEstablishmentLookup();
        $this->clearInseeEstablishmentPendingConfirmation();
    }

    /**
     * Livewire nested property hook for updates under `mountedActions`.
     */
    public function updatedMountedActions(mixed $value, ?string $key = null): void
    {
        $context = $this->inseeEstablishmentMountedAction();

        if ($context === null) {
            $this->clearInseeEstablishmentPendingConfirmation();

            return;
        }

        if (! is_string($key) || $key === '') {
            $this->clearInseeEstablishmentPendingConfirmation();
            $this->invalidateInseeEstablishmentLookupIfSiretChanged();

            return;
        }

        $prefix = $context['index'].'.data';

        if ($key === (string) $context['index']) {
            $this->clearInseeEstablishmentPendingConfirmation();
            $this->invalidateInseeEstablishmentLookupIfSiretChanged();

            return;
        }

        if ($key !== $prefix && ! str_starts_with($key, $prefix.'.')) {
            return;
        }

        $field = $key === $prefix ? null : substr($key, strlen($prefix) + 1);

        $this->handleInseeEstablishmentFieldUpdate($field);
    }

    /**
     * Keep invalidation working when Filament updates action schema state
     * through its own state hooks.
     */
    public function updatedInteractsWithSchemas(string $statePath): void
    {
        parent::updatedInteractsWithSchemas($statePath);

        $context = $this->inseeEstablishmentMountedAction();

        if ($context === null) {
            return;
        }

        $basePath = "mountedActions.{$context['index']}.data";

        if ($statePath !== $basePath && ! str_starts_with($statePath, $basePath.'.')) {
            return;
        }

        $field = $statePath === $basePath ? null : substr($statePath, strlen($basePath) + 1);

        $this->handleInseeEstablishmentFieldUpdate($field);
    }

    private function resetInseeEstablishmentLookupState(): void
    {
        $this->inseeEstablishmentLookupStatus = 'idle';
        $this->inseeEstablishmentLookupMessage = null;
        $this->inseeEstablishmentSuggestion = null;
        $this->inseeEstablishmentLookupSiret = null;
        $this->inseeEstablishmentFieldDecisions = [];
        $this->clearInseeEstablishmentPendingConfirmation();
        $this->inseeEstablishmentApplicationResult = null;
    }

    /**
     * @return array{index: int, name: string, arguments: array<string, mixed>, data: array<string, mixed>}
     */
    private function authorizeInseeEstablishmentLookup(): array
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.update'), 403);
        abort_unless(isset($this->record), 403);
        abort_unless($this->record->type === 'company', 403);
        abort_unless($this->canUpdateClient(), 403);

        $context = $this->inseeEstablishmentMountedAction();

        abort_unless($context !== null, 403);

        if ($context['name'] === 'editEstablishment') {
            $establishment = $this->findEstablishmentForLifecycle($context['arguments']);

            abort_unless(
                $establishment instanceof ClientEstablishment && $this->canEditEstablishment($establishment),
                403,
            );
        }

        return $context;
    }

    /**
     * @return array{index: int, name: string, arguments: array<string, mixed>, data: array<string, mixed>}|null
     */
    private function inseeEstablishmentMountedAction(): ?array
    {
        if (! is_array($this->mountedActions) || $this->mountedActions === []) {
            return null;
        }

        $index = array_key_last($this->mountedActions);

        if (! is_int($index)) {
            return null;
        }

        $mounted = $this->mountedActions[$index];
        $name = $mounted['name'] ?? null;

        if (! is_string($name) || ! in_array($name, self::INSEE_ESTABLISHMENT_ACTION_NAMES, true)) {
            return null;
        }

        $arguments = $mounted['arguments'] ?? [];
        $data = $this->mountedActions[$index]['data'] ?? [];

        return [
            'index' => $index,
            'name' => $name,
            'arguments' => is_array($arguments) ? $arguments : [],
            'data' => is_array($data) ? $data : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inseeEstablishmentActionData(): array
    {
        $context = $this->inseeEstablishmentMountedAction();

        return $context['data'] ?? [];
    }

    private function handleInseeEstablishmentFieldUpdate(?string $field): void
    {
        $this->clearInseeEstablishmentPendingConfirmation();

        if ($field === 'siret' || $field === null) {
            $this->invalidateInseeEstablishmentLookupIfSiretChanged();
        }
    }

    private function invalidateInseeEstablishmentLookupIfSiretChanged(): void
    {
        if ($this->inseeEstablishmentLookupSiret === null) {
            return;
        }

        if ($this->currentInseeEstablishmentFormSiret() === $this->inseeEstablishmentLookupSiret) {
            return;
        }

        $this->resetInseeEstablishmentLookupState();
    }

    private function currentInseeEstablishmentFormSiret(): ?string
    {
        $data = $this->inseeEstablishmentActionData();
        $siret = $data['siret'] ?? null;

        if (! is_string($siret) || trim($siret) === '') {
            return null;
        }

        try {
            return (new SiretNormalizer)->normalize($siret);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function currentClientSiren(): ?string
    {
        $siren = $this->record->companyDetails?->siren;

        if (! is_string($siren) || trim($siren) === '') {
            return null;
        }

        try {
            return (new SirenNormalizer)->normalize($siren);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function setInseeEstablishmentLookupUnavailable(): void
    {
        $this->resetInseeEstablishmentLookupState();
        $this->inseeEstablishmentLookupStatus = 'unavailable';
        $this->inseeEstablishmentLookupMessage = 'Le service de recherche dans le répertoire Sirene de l’INSEE est temporairement indisponible. Vous pouvez poursuivre la saisie manuelle.';
    }

    private function clearInseeEstablishmentPendingConfirmation(): void
    {
        $this->inseeEstablishmentPendingReplacements = [];
        $this->inseeEstablishmentPendingConfirmationFingerprint = null;
    }

    private function currentInseeEstablishmentProposal(): ?InseeCompanySuggestion
    {
        if (
            $this->inseeEstablishmentLookupStatus !== 'found'
            || $this->inseeEstablishmentLookupSiret === null
            || ! is_array($this->inseeEstablishmentSuggestion)
        ) {
            return null;
        }

        $currentSiret = $this->currentInseeEstablishmentFormSiret();

        if ($currentSiret === null || $currentSiret !== $this->inseeEstablishmentLookupSiret) {
            return null;
        }

        $siren = $this->currentClientSiren();

        if ($siren === null || substr($this->inseeEstablishmentLookupSiret, 0, 9) !== $siren) {
            return null;
        }

        if (! Validator::make(
            ['siret' => $this->inseeEstablishmentLookupSiret],
            ['siret' => [new SiretRule($siren)]],
        )->passes()) {
            return null;
        }

        $suggestion = $this->inseeEstablishmentSuggestion;

        if (($suggestion['siret'] ?? null) !== $this->inseeEstablishmentLookupSiret
            || ($suggestion['siren'] ?? null) !== $siren) {
            return null;
        }

        $isHeadOffice = $suggestion['is_head_office'] ?? null;

        return new InseeCompanySuggestion(
            legalName: $this->stringOrNull($suggestion['legal_name'] ?? null),
            tradeName: $this->stringOrNull($suggestion['trade_name'] ?? null),
            siren: $siren,
            siret: $this->inseeEstablishmentLookupSiret,
            apeCode: $this->stringOrNull($suggestion['ape_code'] ?? null),
            legalFormCode: $this->stringOrNull($suggestion['legal_form_code'] ?? null),
            legalUnitAdministrativeStatus: $this->stringOrNull($suggestion['legal_unit_administrative_status'] ?? null),
            establishmentAdministrativeStatus: $this->stringOrNull($suggestion['establishment_administrative_status'] ?? null),
            incorporationDate: $this->stringOrNull($suggestion['incorporation_date'] ?? null),
            address: $this->sanitizeInseeEstablishmentAddress($suggestion['address'] ?? null),
            isHeadOffice: $isHeadOffice,
        );
    }

    /**
     * @return array{
     *     name: ?string,
     *     trade_name: ?string,
     *     legal_name: ?string,
     *     siren: ?string,
     *     siret: ?string,
     *     ape_code: ?string,
     *     legal_form_code: ?string,
     *     legal_unit_administrative_status: ?string,
     *     establishment_administrative_status: ?string,
     *     incorporation_date: ?string,
     *     address: array{
     *         line_1: ?string,
     *         line_2: ?string,
     *         line_3: ?string,
     *         postal_code: ?string,
     *         city: ?string,
     *         country_code: ?string,
     *         country: ?string
     *     }|null,
     *     is_head_office: ?bool
     * }
     */
    private function mapInseeEstablishmentSuggestion(InseeCompanySuggestion $suggestion): array
    {
        return [
            'name' => $suggestion->tradeName ?? $suggestion->legalName,
            'trade_name' => $suggestion->tradeName,
            'legal_name' => $suggestion->legalName,
            'siren' => $suggestion->siren,
            'siret' => $suggestion->siret,
            'ape_code' => $suggestion->apeCode,
            'legal_form_code' => $suggestion->legalFormCode,
            'legal_unit_administrative_status' => $suggestion->legalUnitAdministrativeStatus,
            'establishment_administrative_status' => $suggestion->establishmentAdministrativeStatus,
            'incorporation_date' => $suggestion->incorporationDate,
            'address' => $this->sanitizeInseeEstablishmentAddress($suggestion->address),
            'is_head_office' => $suggestion->isHeadOffice,
        ];
    }

    /**
     * @return array{
     *     line_1: ?string,
     *     line_2: ?string,
     *     line_3: ?string,
     *     postal_code: ?string,
     *     city: ?string,
     *     country_code: ?string,
     *     country: ?string
     * }|null
     */
    private function sanitizeInseeEstablishmentAddress(mixed $address): ?array
    {
        if (! is_array($address)) {
            return null;
        }

        $sanitized = [
            'line_1' => $this->stringOrNull($address['line_1'] ?? null),
            'line_2' => $this->stringOrNull($address['line_2'] ?? null),
            'line_3' => $this->stringOrNull($address['line_3'] ?? null),
            'postal_code' => $this->stringOrNull($address['postal_code'] ?? null),
            'city' => $this->stringOrNull($address['city'] ?? null),
            'country_code' => $this->stringOrNull($address['country_code'] ?? null),
            'country' => $this->stringOrNull($address['country'] ?? null),
        ];

        foreach ($sanitized as $value) {
            if ($value !== null) {
                return $sanitized;
            }
        }

        return null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function initializeInseeEstablishmentFieldDecisions(array $data): void
    {
        $proposal = $this->currentInseeEstablishmentProposal();

        if ($proposal === null) {
            $this->inseeEstablishmentFieldDecisions = [];

            return;
        }

        $decisions = [];

        foreach (array_keys(self::INSEE_ESTABLISHMENT_FIELD_LABELS) as $field) {
            if (! $this->hasInseeEstablishmentProposalForField($proposal, $field)) {
                $decisions[$field] = InseeFieldDecision::Keep->value;

                continue;
            }

            $decisions[$field] = $this->hasInseeEstablishmentCurrentValue($field, $data[$field] ?? null)
                ? InseeFieldDecision::Keep->value
                : InseeFieldDecision::CompleteIfEmpty->value;
        }

        $this->inseeEstablishmentFieldDecisions = $decisions;
    }

    private function normalizeInseeEstablishmentDecision(mixed $decision): string
    {
        if (is_string($decision) && InseeFieldDecision::tryFrom($decision) !== null) {
            return $decision;
        }

        return InseeFieldDecision::Keep->value;
    }

    /**
     * @return array<string, string>
     */
    private function validatedInseeEstablishmentDecisions(): array
    {
        $raw = $this->inseeEstablishmentFieldDecisions;

        foreach (array_keys($raw) as $field) {
            abort_unless(array_key_exists($field, self::INSEE_ESTABLISHMENT_FIELD_LABELS), 403);
        }

        $decisions = [];

        foreach (array_keys(self::INSEE_ESTABLISHMENT_FIELD_LABELS) as $field) {
            $decision = $raw[$field] ?? InseeFieldDecision::Keep->value;

            abort_unless(InseeFieldDecision::tryFrom($decision) !== null, 403);

            $decisions[$field] = $decision;
        }

        return $decisions;
    }

    private function proposedInseeEstablishmentName(InseeCompanySuggestion $proposal): ?string
    {
        $name = $proposal->tradeName ?? $proposal->legalName;

        return $name === null ? null : $this->stringOrNull($name);
    }

    private function inseeEstablishmentProposedValue(InseeCompanySuggestion $proposal, string $field): mixed
    {
        return match ($field) {
            'name' => $this->proposedInseeEstablishmentName($proposal),
            'is_head_office' => $proposal->isHeadOffice,
            default => null,
        };
    }

    private function hasInseeEstablishmentProposalForField(InseeCompanySuggestion $proposal, string $field): bool
    {
        $value = $this->inseeEstablishmentProposedValue($proposal, $field);

        if ($field === 'is_head_office') {
            return is_bool($value);
        }

        return is_string($value) && trim($value) !== '';
    }

    private function hasInseeEstablishmentCurrentValue(string $field, mixed $value): bool
    {
        if ($field === 'is_head_office') {
            return $this->normalizeInseeEstablishmentBoolean($value) !== null;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }

    private function normalizeInseeEstablishmentBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }

        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }

        return null;
    }

    private function inseeEstablishmentValuesEqual(string $field, mixed $current, mixed $proposed): bool
    {
        if ($field === 'is_head_office') {
            return $this->normalizeInseeEstablishmentBoolean($current)
                === $this->normalizeInseeEstablishmentBoolean($proposed);
        }

        if (is_string($current) && is_string($proposed)) {
            return trim($current) === trim($proposed);
        }

        return $current === $proposed;
    }

    private function formatInseeEstablishmentFieldValue(string $field, mixed $value): string
    {
        if ($field === 'is_head_office') {
            return match ($this->normalizeInseeEstablishmentBoolean($value)) {
                true => 'Oui',
                false => 'Non',
                null => 'Non renseigné',
            };
        }

        if ($value === null) {
            return 'Non renseignée';
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? 'Non renseignée' : $trimmed;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return 'Non renseignée';
    }

    /**
     * @param  array<string, string>  $decisions
     * @param  array<string, mixed>  $data
     * @return array<string, array{label: string, current: string, proposed: string}>
     */
    private function effectiveInseeEstablishmentReplacements(
        InseeCompanySuggestion $proposal,
        array $decisions,
        array $data,
    ): array {
        $replacements = [];

        foreach (self::INSEE_ESTABLISHMENT_FIELD_LABELS as $field => $label) {
            if (($decisions[$field] ?? InseeFieldDecision::Keep->value) !== InseeFieldDecision::Replace->value) {
                continue;
            }

            if (! $this->hasInseeEstablishmentProposalForField($proposal, $field)) {
                continue;
            }

            $proposed = $this->inseeEstablishmentProposedValue($proposal, $field);
            $current = $data[$field] ?? null;

            if (! $this->hasInseeEstablishmentCurrentValue($field, $current)) {
                continue;
            }

            if ($this->inseeEstablishmentValuesEqual($field, $current, $proposed)) {
                continue;
            }

            $replacements[$field] = [
                'label' => $label,
                'current' => $this->formatInseeEstablishmentFieldValue($field, $current),
                'proposed' => $this->formatInseeEstablishmentFieldValue($field, $proposed),
            ];
        }

        return $replacements;
    }

    /**
     * @param  array<string, string>  $decisions
     * @param  array<string, mixed>  $data
     * @param  array<string, array{label: string, current: string, proposed: string}>  $replacements
     */
    private function inseeEstablishmentReplacementFingerprint(
        InseeCompanySuggestion $proposal,
        array $decisions,
        array $data,
        array $replacements,
    ): string {
        $decisionSnapshot = [];
        $currentSnapshot = [];

        foreach (array_keys(self::INSEE_ESTABLISHMENT_FIELD_LABELS) as $field) {
            $decisionSnapshot[$field] = $decisions[$field] ?? InseeFieldDecision::Keep->value;
            $current = $data[$field] ?? null;
            $currentSnapshot[$field] = $field === 'is_head_office'
                ? $this->normalizeInseeEstablishmentBoolean($current)
                : (is_scalar($current) ? (string) $current : $current);
        }

        $context = $this->inseeEstablishmentMountedAction();

        return hash('sha256', serialize([
            'action' => $context['name'] ?? null,
            'identifier' => $this->inseeEstablishmentLookupSiret,
            'siret' => $this->currentInseeEstablishmentFormSiret(),
            'proposal' => $this->inseeEstablishmentProposalSnapshot($proposal),
            'decisions' => $decisionSnapshot,
            'current' => $currentSnapshot,
            'replacements' => $replacements,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function inseeEstablishmentProposalSnapshot(InseeCompanySuggestion $proposal): array
    {
        return [
            'name' => $this->proposedInseeEstablishmentName($proposal),
            'legal_name' => $proposal->legalName,
            'trade_name' => $proposal->tradeName,
            'siren' => $proposal->siren,
            'siret' => $proposal->siret,
            'ape_code' => $proposal->apeCode,
            'legal_form_code' => $proposal->legalFormCode,
            'legal_unit_administrative_status' => $proposal->legalUnitAdministrativeStatus,
            'establishment_administrative_status' => $proposal->establishmentAdministrativeStatus,
            'incorporation_date' => $proposal->incorporationDate,
            'address' => $proposal->address,
            'is_head_office' => $proposal->isHeadOffice,
        ];
    }

    /**
     * @param  array<string, string>  $decisions
     * @param  array<string, mixed>  $data
     */
    private function performInseeEstablishmentSuggestionApplication(
        InseeCompanySuggestion $proposal,
        array $decisions,
        array $data,
    ): void {
        $decisionMap = [];

        foreach (array_keys(self::INSEE_ESTABLISHMENT_FIELD_LABELS) as $field) {
            $decisionMap[$field] = InseeFieldDecision::from(
                $decisions[$field] ?? InseeFieldDecision::Keep->value,
            );
        }

        $result = $proposal->applySelectedEstablishmentFields($data, $decisionMap);
        $updatedData = $data;

        foreach (array_keys(self::INSEE_ESTABLISHMENT_FIELD_LABELS) as $field) {
            if (! in_array($field, $result->appliedFields, true)) {
                continue;
            }

            $value = $result->values[$field] ?? null;

            if ($field === 'name' && is_string($value)) {
                $updatedData['name'] = $value;
            }

            if ($field === 'is_head_office' && is_bool($value)) {
                $updatedData['is_head_office'] = $value;
            }
        }

        $context = $this->inseeEstablishmentMountedAction();

        abort_unless($context !== null, 403);

        $this->mountedActions[$context['index']]['data'] = $updatedData;
        $this->inseeEstablishmentApplicationResult = [
            'applied_fields' => $result->appliedFields,
            'kept_fields' => $result->keptFields,
            'ignored_fields' => $result->ignoredFields,
        ];
        $this->clearInseeEstablishmentPendingConfirmation();
        $this->initializeInseeEstablishmentFieldDecisions($updatedData);
    }
}
