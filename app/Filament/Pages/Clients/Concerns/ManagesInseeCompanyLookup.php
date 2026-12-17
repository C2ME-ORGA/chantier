<?php

namespace App\Filament\Pages\Clients\Concerns;

use App\Domains\Clients\Data\InseeCompanySuggestion;
use App\Domains\Clients\Data\InseeEstablishmentSuggestion;
use App\Domains\Clients\Data\InseeFieldDecision;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Rules\SiretRule;
use App\Domains\Clients\Services\InseeCompanyLookup;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Shared Livewire state and actions for the explicit INSEE SIREN search.
 *
 * The state only contains whitelisted, presentation-ready arrays built from
 * domain DTOs. No raw INSEE payload, API key or technical exception ever enters
 * Livewire state. Search results are proposals only and never modify the form
 * data or persist anything.
 */
trait ManagesInseeCompanyLookup
{
    /** @var array<string, string> */
    private const INSEE_FIELD_LABELS = [
        'legal_name' => 'Raison sociale',
        'trade_name' => 'Nom commercial',
        'siren' => 'SIREN',
        'ape_code' => 'Code APE',
        'incorporation_date' => 'Date de création',
    ];

    #[Locked]
    public string $inseeLookupStatus = 'idle';

    #[Locked]
    public ?string $inseeLookupMessage = null;

    /** @var array<string, ?string>|null */
    #[Locked]
    public ?array $inseeCompanySuggestion = null;

    /** @var list<array{siret: string, name: ?string, ape_code: ?string, administrative_status: ?string, is_head_office: bool, address: ?string}> */
    #[Locked]
    public array $inseeEstablishments = [];

    public ?string $inseeSelectedEstablishmentSiret = null;

    #[Locked]
    public ?string $inseeLookupIdentifier = null;

    /** @var array<string, string> */
    #[Locked]
    public array $inseeFieldDecisions = [];

    /** @var array<string, array{label: string, current: string, proposed: string}> */
    #[Locked]
    public array $inseePendingReplacements = [];

    #[Locked]
    public ?string $inseePendingConfirmationFingerprint = null;

    /**
     * @var array{
     *     applied_fields: list<string>,
     *     kept_fields: list<string>,
     *     ignored_fields: array<string, string>
     * }|null
     */
    #[Locked]
    public ?array $inseeApplicationResult = null;

    abstract protected function authorizeInseeLookup(): void;

    abstract protected function inseeLookupPermission(): string;

    public function canUseInseeLookup(): bool
    {
        return Auth::user()?->can($this->inseeLookupPermission()) ?? false;
    }

    public function searchInseeCompany(): void
    {
        $this->authorizeInseeLookup();
        $this->resetInseeLookupState();

        $data = is_array($this->data) ? $this->data : [];

        if (($data['type'] ?? null) !== 'company') {
            return;
        }

        $siren = $data['siren'] ?? null;

        if (! is_string($siren) || trim($siren) === '') {
            $this->inseeLookupStatus = 'invalid';
            $this->inseeLookupMessage = 'Saisissez un SIREN pour lancer la recherche dans l’INSEE.';

            return;
        }

        $this->inseeLookupStatus = 'loading';

        try {
            $lookup = app(InseeCompanyLookup::class);
            $result = $lookup->searchBySiren(trim($siren));
        } catch (Throwable) {
            $this->setInseeLookupUnavailable();

            return;
        }

        $this->inseeLookupIdentifier = $result->identifier;

        if ($result->isInvalid()) {
            $this->inseeLookupStatus = 'invalid';
            $this->inseeLookupMessage = $result->explanation();

            return;
        }

        if ($result->isNotFound()) {
            $this->inseeLookupStatus = 'not_found';
            $this->inseeLookupMessage = $result->explanation();

            return;
        }

        if ($result->isUnavailable() || ! $result->isFound() || $result->suggestion === null) {
            $this->setInseeLookupUnavailable();

            return;
        }

        $this->inseeLookupStatus = 'found';
        $this->inseeCompanySuggestion = $this->mapInseeCompanySuggestion($result->suggestion);
        $this->initializeInseeFieldDecisions();

        try {
            $establishmentsResult = $lookup->searchEstablishmentsBySiren($result->identifier);
        } catch (Throwable) {
            $this->inseeLookupMessage = $this->establishmentsUnavailableMessage();

            return;
        }

        if ($establishmentsResult->isFound()) {
            $this->inseeEstablishments = array_map(
                fn (InseeEstablishmentSuggestion $establishment): array => $this->mapInseeEstablishment($establishment),
                $establishmentsResult->establishments,
            );

            if ($establishmentsResult->truncated) {
                $this->inseeLookupMessage = sprintf(
                    'Seuls %d établissements exploitables sont affichés sur un total INSEE de %d. Vous pouvez poursuivre la saisie manuelle.',
                    count($this->inseeEstablishments),
                    $establishmentsResult->total,
                );
            } elseif ($this->inseeEstablishments === []) {
                $this->inseeLookupMessage = $this->noEstablishmentMessage();
            }

            return;
        }

        if ($establishmentsResult->isNotFound()) {
            $this->inseeLookupMessage = $this->noEstablishmentMessage();

            return;
        }

        $this->inseeLookupMessage = $this->establishmentsUnavailableMessage();
    }

    public function selectInseeEstablishment(string $siret): void
    {
        $this->authorizeInseeLookup();
        $this->inseeSelectedEstablishmentSiret = null;

        $siret = trim($siret);

        abort_unless($this->isSelectableInseeEstablishment($siret), 403);

        $this->inseeSelectedEstablishmentSiret = $siret;
    }

    /**
     * @return array<string, string>
     */
    public function inseeFieldLabels(): array
    {
        return self::INSEE_FIELD_LABELS;
    }

    /**
     * @return list<array{field: string, label: string, current: string, proposed: string, decision: string, has_proposal: bool}>
     */
    public function inseeComparisonRows(): array
    {
        $company = $this->inseeCompanySuggestion;

        if ($this->inseeLookupStatus !== 'found' || ! is_array($company)) {
            return [];
        }

        $data = is_array($this->data) ? $this->data : [];
        $rows = [];

        foreach (self::INSEE_FIELD_LABELS as $field => $label) {
            $proposedValue = $this->stringOrNull($company[$field] ?? null);
            $proposedValue = $proposedValue === null ? '' : trim($proposedValue);
            $hasProposal = $proposedValue !== '';
            $decision = $this->normalizeInseeDecision($this->inseeFieldDecisions[$field] ?? null);

            $rows[] = [
                'field' => $field,
                'label' => $label,
                'current' => $this->formatInseeComparisonValue($data[$field] ?? null),
                'proposed' => $hasProposal ? $proposedValue : 'Non renseignée',
                'decision' => $decision,
                'has_proposal' => $hasProposal,
            ];
        }

        return $rows;
    }

    public function setInseeFieldDecision(string $field, string $decision): void
    {
        $this->authorizeInseeLookup();

        abort_unless(array_key_exists($field, self::INSEE_FIELD_LABELS), 403);

        $resolved = InseeFieldDecision::tryFrom($decision);

        abort_if($resolved === null, 403);

        abort_unless($this->currentInseeCompanyProposal() !== null, 403);

        $decisions = [];

        foreach (array_keys(self::INSEE_FIELD_LABELS) as $allowedField) {
            $decisions[$allowedField] = $allowedField === $field
                ? $resolved->value
                : $this->normalizeInseeDecision($this->inseeFieldDecisions[$allowedField] ?? null);
        }

        $this->inseeFieldDecisions = $decisions;
        $this->clearInseePendingConfirmation();
    }

    public function applyInseeCompanySuggestion(): void
    {
        $this->authorizeInseeLookup();
        $this->clearInseePendingConfirmation();

        $proposal = $this->currentInseeCompanyProposal();

        abort_unless($proposal !== null, 403);

        $decisions = $this->validatedInseeDecisions();
        $data = is_array($this->data) ? $this->data : [];
        $replacements = $this->effectiveInseeReplacements($proposal, $decisions, $data);

        if ($replacements !== []) {
            $this->inseePendingReplacements = $replacements;
            $this->inseePendingConfirmationFingerprint = $this->inseeReplacementFingerprint(
                $proposal,
                $decisions,
                $data,
                $replacements,
            );

            return;
        }

        $this->performInseeSuggestionApplication($proposal, $decisions, $data);
    }

    public function confirmInseeCompanySuggestionApplication(): void
    {
        $this->authorizeInseeLookup();

        $pendingFingerprint = $this->inseePendingConfirmationFingerprint;

        abort_if($pendingFingerprint === null || $this->inseePendingReplacements === [], 403);

        $proposal = $this->currentInseeCompanyProposal();

        if ($proposal === null) {
            $this->clearInseePendingConfirmation();
            abort(403);
        }

        $decisions = $this->validatedInseeDecisions();
        $data = is_array($this->data) ? $this->data : [];
        $replacements = $this->effectiveInseeReplacements($proposal, $decisions, $data);
        $fingerprint = $this->inseeReplacementFingerprint($proposal, $decisions, $data, $replacements);

        if ($replacements === [] || ! hash_equals($pendingFingerprint, $fingerprint)) {
            $this->clearInseePendingConfirmation();
            abort(403);
        }

        $this->performInseeSuggestionApplication($proposal, $decisions, $data);
    }

    public function cancelInseeCompanySuggestionApplication(): void
    {
        $this->authorizeInseeLookup();
        $this->clearInseePendingConfirmation();
    }

    public function updatedInseeSelectedEstablishmentSiret(mixed $value): void
    {
        if ($value === null) {
            return;
        }

        if (! is_string($value) || ! $this->isSelectableInseeEstablishment(trim($value))) {
            $this->inseeSelectedEstablishmentSiret = null;
        }
    }

    /**
     * Livewire nested property hook for `data.siren`.
     */
    public function updatedDataSiren(mixed $value): void
    {
        $this->clearInseePendingConfirmation();
        $this->invalidateInseeLookupIfSirenChanged();
    }

    /**
     * Generic nested property hook for updates under `data` (including a whole `data` update).
     */
    public function updatedData(mixed $value, ?string $key = null): void
    {
        $this->clearInseePendingConfirmation();

        if ($key === 'siren' || $key === null) {
            $this->invalidateInseeLookupIfSirenChanged();
        }
    }

    /**
     * Keep invalidation working when Filament updates schema state through its own state hooks.
     */
    public function updatedInteractsWithSchemas(string $statePath): void
    {
        parent::updatedInteractsWithSchemas($statePath);

        $this->clearInseePendingConfirmation();
        $this->invalidateInseeLookupIfSirenChanged();
    }

    private function invalidateInseeLookupIfSirenChanged(): void
    {
        if ($this->inseeLookupIdentifier === null) {
            return;
        }

        if ($this->currentFormSiren() === $this->inseeLookupIdentifier) {
            return;
        }

        $this->resetInseeLookupState();
    }

    private function resetInseeLookupState(): void
    {
        $this->inseeLookupStatus = 'idle';
        $this->inseeLookupMessage = null;
        $this->inseeCompanySuggestion = null;
        $this->inseeEstablishments = [];
        $this->inseeSelectedEstablishmentSiret = null;
        $this->inseeLookupIdentifier = null;
        $this->inseeFieldDecisions = [];
        $this->clearInseePendingConfirmation();
        $this->inseeApplicationResult = null;
    }

    private function setInseeLookupUnavailable(): void
    {
        $this->inseeLookupStatus = 'unavailable';
        $this->inseeLookupMessage = 'Le service de recherche dans le répertoire Sirene de l’INSEE est temporairement indisponible. Vous pouvez poursuivre la saisie manuelle.';
        $this->inseeCompanySuggestion = null;
        $this->inseeEstablishments = [];
        $this->inseeSelectedEstablishmentSiret = null;
        $this->inseeFieldDecisions = [];
        $this->clearInseePendingConfirmation();
        $this->inseeApplicationResult = null;
    }

    private function isSelectableInseeEstablishment(string $siret): bool
    {
        $siren = $this->currentInseeLookupSiren();

        if ($siren === null) {
            return false;
        }

        $isListed = false;

        foreach ($this->inseeEstablishments as $establishment) {
            if ($establishment['siret'] === $siret) {
                $isListed = true;
                break;
            }
        }

        if (! $isListed) {
            return false;
        }

        return Validator::make(
            ['siret' => $siret],
            ['siret' => [new SiretRule($siren)]],
        )->passes();
    }

    private function currentInseeLookupSiren(): ?string
    {
        if (
            $this->inseeLookupStatus !== 'found'
            || ! is_string($this->inseeLookupIdentifier)
            || $this->inseeLookupIdentifier === ''
        ) {
            return null;
        }

        if ($this->currentFormSiren() !== $this->inseeLookupIdentifier) {
            return null;
        }

        $company = $this->inseeCompanySuggestion;
        $siren = is_array($company) ? ($company['siren'] ?? null) : null;

        if (! is_string($siren) || $siren !== $this->inseeLookupIdentifier) {
            return null;
        }

        return $siren;
    }

    private function currentFormSiren(): ?string
    {
        $data = is_array($this->data) ? $this->data : [];
        $siren = $data['siren'] ?? null;

        if (! is_string($siren) || trim($siren) === '') {
            return null;
        }

        try {
            return (new SirenNormalizer)->normalize($siren);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function initializeInseeFieldDecisions(): void
    {
        $company = $this->inseeCompanySuggestion;
        $data = is_array($this->data) ? $this->data : [];
        $decisions = [];

        foreach (array_keys(self::INSEE_FIELD_LABELS) as $field) {
            $proposed = $this->stringOrNull(is_array($company) ? ($company[$field] ?? null) : null);

            if ($proposed === null || trim($proposed) === '') {
                $decisions[$field] = InseeFieldDecision::Keep->value;

                continue;
            }

            $decisions[$field] = $this->hasInseeCurrentValue($data[$field] ?? null)
                ? InseeFieldDecision::Keep->value
                : InseeFieldDecision::CompleteIfEmpty->value;
        }

        $this->inseeFieldDecisions = $decisions;
    }

    private function normalizeInseeDecision(mixed $decision): string
    {
        if (is_string($decision) && InseeFieldDecision::tryFrom($decision) !== null) {
            return $decision;
        }

        return InseeFieldDecision::Keep->value;
    }

    /**
     * @return array<string, string>
     */
    private function validatedInseeDecisions(): array
    {
        $raw = $this->inseeFieldDecisions;

        foreach (array_keys($raw) as $field) {
            abort_unless(array_key_exists($field, self::INSEE_FIELD_LABELS), 403);
        }

        $decisions = [];

        foreach (array_keys(self::INSEE_FIELD_LABELS) as $field) {
            $decision = $raw[$field] ?? InseeFieldDecision::Keep->value;

            abort_unless(InseeFieldDecision::tryFrom($decision) !== null, 403);

            $decisions[$field] = $decision;
        }

        return $decisions;
    }

    private function clearInseePendingConfirmation(): void
    {
        $this->inseePendingReplacements = [];
        $this->inseePendingConfirmationFingerprint = null;
    }

    private function currentInseeCompanyProposal(): ?InseeCompanySuggestion
    {
        if ($this->currentInseeLookupSiren() === null) {
            return null;
        }

        $company = $this->inseeCompanySuggestion;

        if (! is_array($company)) {
            return null;
        }

        return new InseeCompanySuggestion(
            legalName: $this->stringOrNull($company['legal_name'] ?? null),
            tradeName: $this->stringOrNull($company['trade_name'] ?? null),
            siren: $this->stringOrNull($company['siren'] ?? null),
            siret: null,
            apeCode: $this->stringOrNull($company['ape_code'] ?? null),
            legalFormCode: $this->stringOrNull($company['legal_form_code'] ?? null),
            legalUnitAdministrativeStatus: $this->stringOrNull($company['legal_unit_administrative_status'] ?? null),
            establishmentAdministrativeStatus: null,
            incorporationDate: $this->stringOrNull($company['incorporation_date'] ?? null),
            address: null,
        );
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<string, string>  $decisions
     * @param  array<string, mixed>  $data
     * @return array<string, array{label: string, current: string, proposed: string}>
     */
    private function effectiveInseeReplacements(
        InseeCompanySuggestion $proposal,
        array $decisions,
        array $data,
    ): array {
        $proposalValues = [
            'legal_name' => $proposal->legalName,
            'trade_name' => $proposal->tradeName,
            'siren' => $proposal->siren,
            'ape_code' => $proposal->apeCode,
            'incorporation_date' => $proposal->incorporationDate,
        ];

        $replacements = [];

        foreach (self::INSEE_FIELD_LABELS as $field => $label) {
            if (($decisions[$field] ?? InseeFieldDecision::Keep->value) !== InseeFieldDecision::Replace->value) {
                continue;
            }

            $proposed = $proposalValues[$field] ?? null;

            if (! is_string($proposed) || trim($proposed) === '') {
                continue;
            }

            $current = $data[$field] ?? null;

            if (! $this->hasInseeCurrentValue($current)) {
                continue;
            }

            if (is_string($current) && trim($current) === trim($proposed)) {
                continue;
            }

            $replacements[$field] = [
                'label' => $label,
                'current' => $this->formatInseeComparisonValue($current),
                'proposed' => trim($proposed),
            ];
        }

        return $replacements;
    }

    /**
     * @param  array<string, string>  $decisions
     * @param  array<string, mixed>  $data
     * @param  array<string, array{label: string, current: string, proposed: string}>  $replacements
     */
    private function inseeReplacementFingerprint(
        InseeCompanySuggestion $proposal,
        array $decisions,
        array $data,
        array $replacements,
    ): string {
        $proposalSnapshot = [
            'legal_name' => $proposal->legalName,
            'trade_name' => $proposal->tradeName,
            'siren' => $proposal->siren,
            'ape_code' => $proposal->apeCode,
            'incorporation_date' => $proposal->incorporationDate,
        ];
        $decisionSnapshot = [];
        $currentSnapshot = [];

        foreach (array_keys(self::INSEE_FIELD_LABELS) as $field) {
            $decisionSnapshot[$field] = $decisions[$field] ?? InseeFieldDecision::Keep->value;
            $currentSnapshot[$field] = $data[$field] ?? null;
        }

        return hash('sha256', serialize([
            'identifier' => $this->inseeLookupIdentifier,
            'proposal' => $proposalSnapshot,
            'decisions' => $decisionSnapshot,
            'current' => $currentSnapshot,
            'replacements' => $replacements,
        ]));
    }

    /**
     * @param  array<string, string>  $decisions
     * @param  array<string, mixed>  $data
     */
    private function performInseeSuggestionApplication(
        InseeCompanySuggestion $proposal,
        array $decisions,
        array $data,
    ): void {
        $decisionMap = [];

        foreach (array_keys(self::INSEE_FIELD_LABELS) as $field) {
            $decisionMap[$field] = InseeFieldDecision::from(
                $decisions[$field] ?? InseeFieldDecision::Keep->value,
            );
        }

        $result = $proposal->applySelectedFields($data, $decisionMap);
        $updatedData = $data;

        foreach (array_keys(self::INSEE_FIELD_LABELS) as $field) {
            if (! in_array($field, $result->appliedFields, true)) {
                continue;
            }

            $value = $result->values[$field] ?? null;

            if (is_string($value)) {
                $updatedData[$field] = $value;
            }
        }

        $this->data = $updatedData;
        $this->inseeApplicationResult = [
            'applied_fields' => $result->appliedFields,
            'kept_fields' => $result->keptFields,
            'ignored_fields' => $result->ignoredFields,
        ];
        $this->clearInseePendingConfirmation();
        $this->initializeInseeFieldDecisions();
    }

    private function hasInseeCurrentValue(mixed $value): bool
    {
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }

    private function formatInseeComparisonValue(mixed $value): string
    {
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
     * @return array{
     *     legal_name: ?string,
     *     trade_name: ?string,
     *     siren: ?string,
     *     ape_code: ?string,
     *     legal_form_code: ?string,
     *     legal_unit_administrative_status: ?string,
     *     incorporation_date: ?string
     * }
     */
    private function mapInseeCompanySuggestion(InseeCompanySuggestion $suggestion): array
    {
        return [
            'legal_name' => $suggestion->legalName,
            'trade_name' => $suggestion->tradeName,
            'siren' => $suggestion->siren,
            'ape_code' => $suggestion->apeCode,
            'legal_form_code' => $suggestion->legalFormCode,
            'legal_unit_administrative_status' => $suggestion->legalUnitAdministrativeStatus,
            'incorporation_date' => $suggestion->incorporationDate,
        ];
    }

    /**
     * @return array{siret: string, name: ?string, ape_code: ?string, administrative_status: ?string, is_head_office: bool, address: ?string}
     */
    private function mapInseeEstablishment(InseeEstablishmentSuggestion $establishment): array
    {
        return [
            'siret' => $establishment->siret,
            'name' => $establishment->name,
            'ape_code' => $establishment->apeCode,
            'administrative_status' => $establishment->administrativeStatus,
            'is_head_office' => $establishment->isHeadOffice,
            'address' => $this->formatInseeAddress($establishment->address),
        ];
    }

    /**
     * @param  array{
     *     line_1: ?string,
     *     line_2: ?string,
     *     line_3: ?string,
     *     postal_code: ?string,
     *     city: ?string,
     *     country_code: ?string,
     *     country: ?string
     * }|null  $address
     */
    private function formatInseeAddress(?array $address): ?string
    {
        if ($address === null) {
            return null;
        }

        $cityLine = trim(implode(' ', array_filter([
            $address['postal_code'],
            $address['city'],
        ], static fn (?string $value): bool => $value !== null && trim($value) !== '')));

        $lines = array_values(array_filter([
            $address['line_1'],
            $address['line_2'],
            $address['line_3'],
            $cityLine !== '' ? $cityLine : null,
            $address['country'],
        ], static fn (?string $value): bool => $value !== null && trim($value) !== ''));

        return $lines === [] ? null : implode(', ', array_map('trim', $lines));
    }

    private function noEstablishmentMessage(): string
    {
        return 'Aucun établissement associé à ce SIREN n’a été trouvé dans le répertoire Sirene. Vous pouvez poursuivre la saisie manuelle.';
    }

    private function establishmentsUnavailableMessage(): string
    {
        return 'Entreprise trouvée dans le répertoire Sirene, mais les établissements associés n’ont pas pu être chargés. Vous pouvez poursuivre la saisie manuelle.';
    }
}
