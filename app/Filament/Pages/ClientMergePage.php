<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\MergeClients;
use App\Domains\Clients\Data\ClientMergeConflict;
use App\Domains\Clients\Data\ClientMergeConflictType;
use App\Domains\Clients\Data\ClientMergeDecision;
use App\Domains\Clients\Data\ClientMergeField;
use App\Domains\Clients\Data\ClientMergeFieldState;
use App\Domains\Clients\Data\ClientMergePlan;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Services\ClientMergeExecutor;
use App\Domains\Clients\Services\ClientMergePreflightService;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Filament screen driving the client merge engine.
 *
 * The page is read-only until the operator explicitly confirms: it only calls
 * `ClientMergePreflightService` to build the plan and `MergeClients` to execute
 * it. Every sensitive transition re-checks the permission and rebuilds the plan
 * from the database, and decisions are stored as opaque context (choice plus
 * value hashes) so no client value lives in a public Livewire property.
 */
class ClientMergePage extends Page
{
    protected string $view = 'filament.pages.clients.merge';

    protected static ?string $slug = 'clients/fusion/{target?}/{source?}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $step = 'select';

    #[Locked]
    public int $targetClientId = 0;

    #[Locked]
    public int $sourceClientId = 0;

    /**
     * Selected arbitrations, keyed by field or conflict key.
     *
     * Shape: kind (field|conflict), value (target|source or record identifier),
     * target/source identifiers, value hashes and conflict record identifiers.
     *
     * @var array<string, array<string, mixed>>
     */
    #[Locked]
    public array $decisions = [];

    #[Locked]
    public ?string $planFingerprint = null;

    /**
     * Identifiers, references, keys, dates and counters only.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $lastMergeResult = null;

    /** @var array<string, mixed>|null */
    public ?array $selection = null;

    public bool $confirmationChecked = false;

    /**
     * Per-request memoization of the loaded pair and of the evaluated plan.
     *
     * @var array{0: Client, 1: Client}|null
     */
    private ?array $cachedPair = null;

    private ?string $cachedPairKey = null;

    /** @var array<string, mixed>|null */
    private ?array $cachedEvaluation = null;

    private ?string $cachedEvaluationKey = null;

    public static function canAccess(): bool
    {
        $actor = Auth::user();

        return $actor instanceof User
            && $actor->can('clients.clients.merge')
            && $actor->can('clients.clients.view');
    }

    public function mount(int|string|null $target = null, int|string|null $source = null): void
    {
        $this->authorizeMerge();

        $this->resetSelectionState();

        if ($target !== null && $target !== '') {
            $this->prepareSelection((int) $target, $source !== null && $source !== '' ? (int) $source : null);
        }

        $this->selection = [
            'target' => $this->targetClientId > 0 ? $this->targetClientId : null,
            'source' => $this->sourceClientId > 0 ? $this->sourceClientId : null,
        ];
    }

    public function hydrate(): void
    {
        $this->authorizeMerge();
    }

    public function getTitle(): string
    {
        return 'Fusion de fiches clients';
    }

    public function getHeader(): ?View
    {
        $this->authorizeMerge();

        return view('filament.pages.clients.partials.merge-header', [
            'step' => $this->step,
            'clients_url' => ClientsPage::getUrl(),
        ]);
    }

    public function selectionForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('selection')
            ->components([
                Select::make('target')
                    ->label('Fiche cible (conservée)')
                    ->placeholder('Rechercher une fiche cliente')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $this->clientOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->clientOptionLabel($value))
                    ->required(),
                Select::make('source')
                    ->label('Fiche source (absorbée)')
                    ->placeholder('Rechercher une fiche cliente')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $this->clientOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->clientOptionLabel($value))
                    ->required(),
            ]);
    }

    public function preview(): void
    {
        $this->authorizeMerge();

        $validated = Validator::make(
            ['selection' => is_array($this->selection) ? $this->selection : []],
            [
                'selection.target' => ['required', 'integer', 'min:1'],
                'selection.source' => ['required', 'integer', 'min:1'],
            ],
            [
                'selection.target.required' => 'Sélectionnez la fiche cible.',
                'selection.source.required' => 'Sélectionnez la fiche source.',
                'selection.target.integer' => 'La fiche cible sélectionnée est invalide.',
                'selection.source.integer' => 'La fiche source sélectionnée est invalide.',
            ],
        )->validate();

        $targetId = (int) $validated['selection']['target'];
        $sourceId = (int) $validated['selection']['source'];

        if ($targetId === $sourceId) {
            $this->notify('danger', 'Sélection invalide', 'Une fiche client ne peut pas être fusionnée avec elle-même.');

            return;
        }

        $this->resetSelectionState();
        $this->prepareSelection($targetId, $sourceId);

        if ($this->loadPair() === null) {
            return;
        }

        $evaluation = $this->evaluatePlan();
        $this->planFingerprint = $evaluation['plan']->fingerprint;
        $this->step = 'preview';
    }

    public function refreshPreview(): void
    {
        $this->authorizeMerge();
        $this->assertStep(['preview', 'confirm']);

        $evaluation = $this->evaluatePlan();

        if ($evaluation['dropped'] !== []) {
            $this->decisions = $evaluation['valid'];
            $this->notify(
                'warning',
                'Arbitrages obsolètes',
                sprintf(
                    'Les décisions %s ne correspondent plus aux fiches : elles ont été supprimées.',
                    implode(', ', $evaluation['dropped']),
                ),
            );
        }

        $this->planFingerprint = $evaluation['plan']->fingerprint;
        $this->confirmationChecked = false;
        $this->step = 'preview';
    }

    public function chooseField(string $key, string $choice): void
    {
        $this->authorizeMerge();
        $this->assertStep(['preview', 'confirm']);

        abort_unless(
            in_array($choice, [ClientMergeDecision::CHOICE_TARGET, ClientMergeDecision::CHOICE_SOURCE], true),
            422,
        );

        $pair = $this->loadPair();

        if ($pair === null) {
            abort(404);
        }

        [$target, $source] = $pair;
        $field = app(ClientMergePreflightService::class)->prepare($target, $source)->field($key);

        abort_unless($field instanceof ClientMergeField && $field->requiresDecision(), 422);

        $value = $choice === ClientMergeDecision::CHOICE_TARGET
            ? $field->targetValue
            : $field->sourceValue;

        abort_if($value === null, 422);

        $this->decisions[$key] = [
            'kind' => 'field',
            'value' => $choice,
            'target_id' => (int) $target->getKey(),
            'source_id' => (int) $source->getKey(),
            'target_hash' => $this->valueHash($field->targetValue),
            'source_hash' => $this->valueHash($field->sourceValue),
            'conflict_record_ids' => [],
        ];

        $this->invalidateEvaluationCache();
        $this->refreshPlanFingerprint();
        $this->confirmationChecked = false;
        $this->step = 'preview';
    }

    public function chooseConflict(string $key, int $recordId): void
    {
        $this->authorizeMerge();
        $this->assertStep(['preview', 'confirm']);

        $pair = $this->loadPair();

        if ($pair === null) {
            abort(404);
        }

        [$target, $source] = $pair;

        $conflict = $this->conflictFor($key, app(ClientMergePreflightService::class)->prepare($target, $source));

        abort_unless($conflict instanceof ClientMergeConflict, 422);
        abort_unless(in_array($recordId, $conflict->recordIds, true), 422);

        if (! $this->canViewContacts()
            && in_array($conflict->type, [ClientMergeConflictType::PrimaryContact, ClientMergeConflictType::PrimaryContactFunction], true)) {
            abort(403);
        }

        $this->decisions[$key] = [
            'kind' => 'conflict',
            'value' => (string) $recordId,
            'target_id' => (int) $target->getKey(),
            'source_id' => (int) $source->getKey(),
            'target_hash' => null,
            'source_hash' => null,
            'conflict_record_ids' => $conflict->recordIds,
        ];

        $this->invalidateEvaluationCache();
        $this->refreshPlanFingerprint();
        $this->confirmationChecked = false;
        $this->step = 'preview';
    }

    public function openConfirmation(): void
    {
        $this->authorizeMerge();
        $this->assertStep(['preview']);

        $evaluation = $this->evaluatePlan();

        if ($evaluation['dropped'] !== []) {
            $this->decisions = $evaluation['valid'];
            $this->confirmationChecked = false;
            $this->step = 'preview';

            $this->notify(
                'warning',
                'Arbitrages obsolètes',
                sprintf(
                    'Les décisions %s ne correspondent plus aux fiches : elles ont été supprimées. Vérifiez à nouveau la prévisualisation.',
                    implode(', ', $evaluation['dropped']),
                ),
            );

            return;
        }

        if ($this->planFingerprint !== null
            && ! hash_equals($this->planFingerprint, $evaluation['plan']->fingerprint)) {
            $this->planFingerprint = $evaluation['plan']->fingerprint;
            $this->confirmationChecked = false;

            $this->notify(
                'warning',
                'Fiches modifiées',
                'Les fiches ont changé depuis la prévisualisation. Vérifiez à nouveau les informations puis confirmez.',
            );

            return;
        }

        if (! $evaluation['plan']->isExecutable()) {
            $this->notify(
                'danger',
                'Fusion impossible',
                $this->blockingMessage($evaluation['plan']),
            );

            return;
        }

        $this->planFingerprint = $evaluation['plan']->fingerprint;
        $this->confirmationChecked = false;
        $this->step = 'confirm';
    }

    public function backToPreview(): void
    {
        $this->authorizeMerge();
        $this->assertStep(['confirm']);

        $this->confirmationChecked = false;
        $this->step = 'preview';
    }

    public function merge(): void
    {
        $this->authorizeMerge();
        $this->assertStep(['confirm']);

        if (! $this->confirmationChecked) {
            $this->notify(
                'danger',
                'Confirmation requise',
                'Cochez la case de confirmation avant de lancer la fusion.',
            );

            return;
        }

        $pair = $this->loadPair();

        if ($pair === null) {
            $this->notify('danger', 'Fusion impossible', 'Les fiches sélectionnées sont introuvables ou incompatibles.');
            $this->step = 'select';

            return;
        }

        [$target, $source] = $pair;

        $evaluation = $this->evaluatePlan();

        if ($evaluation['dropped'] !== []) {
            $this->decisions = $evaluation['valid'];
            $this->confirmationChecked = false;
            $this->step = 'preview';

            $this->notify(
                'warning',
                'Arbitrages obsolètes',
                sprintf(
                    'Les décisions %s ne correspondent plus aux fiches : la fusion a été interrompue.',
                    implode(', ', $evaluation['dropped']),
                ),
            );

            return;
        }

        if ($this->planFingerprint === null
            || ! hash_equals($this->planFingerprint, $evaluation['plan']->fingerprint)) {
            $this->planFingerprint = $evaluation['plan']->fingerprint;
            $this->confirmationChecked = false;
            $this->step = 'preview';

            $this->notify(
                'warning',
                'Fiches modifiées',
                'Les fiches ont été modifiées depuis la prévisualisation : recommencez l’arbitrage.',
            );

            return;
        }

        if (! $evaluation['plan']->isExecutable()) {
            $this->confirmationChecked = false;
            $this->step = 'preview';

            $this->notify('danger', 'Fusion impossible', $this->blockingMessage($evaluation['plan']));

            return;
        }

        $decisionLabels = $this->decisionLabelMap($evaluation['base'], $evaluation['plan']);

        try {
            $result = app(MergeClients::class)->handle(
                $this->actor(),
                $target,
                $source,
                $evaluation['payload'],
                $this->planFingerprint,
            );
        } catch (AuthorizationException $exception) {
            $this->notify('danger', 'Fusion non autorisée', $exception->getMessage());

            return;
        } catch (ValidationException $exception) {
            $this->confirmationChecked = false;
            $this->step = 'preview';

            $this->notify(
                'danger',
                'Fusion refusée',
                implode(' ', array_map('strval', Arr::flatten($exception->errors()))),
            );

            return;
        } catch (Throwable $exception) {
            report($exception);

            $this->notify('danger', 'Fusion impossible', 'La fusion n’a pas pu être exécutée.');

            return;
        }

        $this->lastMergeResult = [
            'target_id' => $result->targetId,
            'source_id' => $result->sourceId,
            'target_reference' => $target->reference,
            'source_reference' => $source->reference,
            'merged_at' => $result->mergedAt->toIso8601String(),
            'applied_decisions' => $result->appliedDecisions,
            'applied_decision_labels' => array_map(
                static fn (string $key): string => $decisionLabels[$key] ?? $key,
                $result->appliedDecisions,
            ),
            'transferred' => $result->transferred,
            'activity_log_ids' => $result->activityLogIds,
        ];
        $this->invalidateEvaluationCache();
        $this->decisions = [];
        $this->confirmationChecked = false;
        $this->planFingerprint = null;
        $this->step = 'result';

        Notification::make()
            ->success()
            ->title('Fusion réalisée')
            ->body(sprintf(
                'La fiche %s a été fusionnée dans la fiche %s.',
                $this->lastMergeResult['source_reference'],
                $this->lastMergeResult['target_reference'],
            ))
            ->send();
    }

    public function restart(): void
    {
        $this->authorizeMerge();

        $this->resetSelectionState();
        $this->selection = ['target' => null, 'source' => null];
        $this->confirmationChecked = false;
        $this->step = 'select';
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        $this->authorizeMerge();

        $canViewContacts = $this->canViewContacts();
        $canViewArchives = $this->canViewArchives();

        $data = [
            'step' => $this->step,
            'can_view_contacts' => $canViewContacts,
            'confirmation_checked' => $this->confirmationChecked,
            'clients_url' => ClientsPage::getUrl(),
            'target' => null,
            'source' => null,
            'fields' => [],
            'standard_fields' => [],
            'custom_fields' => [],
            'conflicts' => [],
            'limitations' => [],
            'blocking_conflicts' => [],
            'locked_arbitrations' => 0,
            'decision_summary' => [],
            'pending_decision_keys' => [],
            'stale_decision_keys' => [],
            'fingerprint_changed' => false,
            'is_executable' => false,
            'can_confirm' => false,
            'establishments' => ['target' => [], 'source' => []],
            'contacts' => ['target' => [], 'source' => []],
            'addresses' => ['target' => [], 'source' => []],
            'notes' => ['target' => [], 'source' => []],
            'consequences' => [],
            'hidden_transfer_warning' => false,
            'history' => [],
            'result' => null,
        ];

        if ($this->step === 'result') {
            $data['result'] = $this->resultPresentation();

            return $data;
        }

        $pair = $this->targetClientId > 0 && $this->sourceClientId > 0 ? $this->loadPair() : null;

        if ($pair === null) {
            $data['step'] = 'select';

            return $data;
        }

        [$target, $source] = $pair;

        $evaluation = $this->evaluatePlan();
        $base = $evaluation['base'];
        $plan = $evaluation['plan'];
        $valid = $evaluation['valid'];

        if ($evaluation['dropped'] !== []) {
            $this->decisions = $valid;
            $this->confirmationChecked = false;

            if ($this->step === 'confirm') {
                $this->step = 'preview';
            }
        }

        $pending = array_values(array_filter(
            $base->requiredDecisionKeys(),
            static fn (string $key): bool => ! isset($valid[$key]),
        ));

        $isExecutable = $plan->isExecutable() && $pending === [];

        $fields = $this->fieldsPresentation($base, $valid);
        $standardFields = array_values(array_filter(
            $fields,
            static fn (array $field): bool => ! $field['is_custom_field'],
        ));
        $customFields = array_values(array_filter(
            $fields,
            static fn (array $field): bool => $field['is_custom_field'],
        ));
        $conflicts = $this->conflictsPresentation($plan, $valid, $canViewContacts);
        $blocking = $this->nonArbitrableBlockingConflicts($plan);
        $decisionLabels = $this->decisionLabelMap($base, $plan);
        $consequences = $this->consequencesPresentation($target, $source, $canViewArchives);
        $hiddenTransferWarning = ! $canViewContacts
            && ((int) ($consequences['contacts'] ?? 0) > 0 || (int) ($consequences['notes'] ?? 0) > 0);

        return array_merge($data, [
            'step' => $this->step,
            'target' => $this->clientCard($target),
            'source' => $this->clientCard($source),
            'fields' => $fields,
            'standard_fields' => $standardFields,
            'custom_fields' => $customFields,
            'conflicts' => $conflicts,
            'limitations' => $this->limitationsPresentation($plan),
            'blocking_conflicts' => array_map(fn (ClientMergeConflict $conflict): array => [
                'label' => $this->conflictLabel($conflict),
                'message' => $conflict->message,
            ], $blocking),
            'locked_arbitrations' => count(array_filter(
                $conflicts,
                static fn (array $conflict): bool => $conflict['requires_decision'] && ! $conflict['arbitrable'],
            )),
            'decision_summary' => $this->decisionSummary($fields, $conflicts),
            'pending_decision_keys' => $pending,
            'stale_decision_keys' => array_map(
                static fn (string $key): string => $decisionLabels[$key] ?? $key,
                $evaluation['dropped'],
            ),
            'fingerprint_changed' => $this->planFingerprint !== null
                && ! hash_equals($this->planFingerprint, $plan->fingerprint),
            'is_executable' => $isExecutable,
            'can_confirm' => $isExecutable,
            'establishments' => [
                'target' => $this->establishmentsPresentation($target),
                'source' => $this->establishmentsPresentation($source),
            ],
            'contacts' => $canViewContacts
                ? [
                    'target' => $this->contactsPresentation($target),
                    'source' => $this->contactsPresentation($source),
                ]
                : ['target' => [], 'source' => []],
            'addresses' => [
                'target' => $this->addressesPresentation($target),
                'source' => $this->addressesPresentation($source),
            ],
            'notes' => $canViewContacts
                ? [
                    'target' => $this->notesPresentation($target),
                    'source' => $this->notesPresentation($source),
                ]
                : ['target' => [], 'source' => []],
            'consequences' => $consequences,
            'hidden_transfer_warning' => $hiddenTransferWarning,
            'history' => $this->historyPresentation($target, $source),
        ]);
    }

    private function authorizeMerge(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    /**
     * @param  list<string>  $steps
     */
    private function assertStep(array $steps): void
    {
        abort_unless(in_array($this->step, $steps, true), 403);
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function canViewContacts(): bool
    {
        return Auth::user()?->can('clients.contacts.view') ?? false;
    }

    private function canViewArchives(): bool
    {
        return Auth::user()?->can('clients.archives.view') ?? false;
    }

    private function resetSelectionState(): void
    {
        $this->targetClientId = 0;
        $this->sourceClientId = 0;
        $this->decisions = [];
        $this->planFingerprint = null;
        $this->lastMergeResult = null;
        $this->confirmationChecked = false;
        $this->step = 'select';
        $this->cachedPair = null;
        $this->cachedPairKey = null;
        $this->invalidateEvaluationCache();
    }

    private function invalidateEvaluationCache(): void
    {
        $this->cachedEvaluation = null;
        $this->cachedEvaluationKey = null;
    }

    private function refreshPlanFingerprint(): void
    {
        $this->planFingerprint = $this->evaluatePlan()['plan']->fingerprint;
    }

    private function prepareSelection(int $targetId, ?int $sourceId): void
    {
        $target = $this->resolveSelectableClient($targetId);

        if ($target === null) {
            $this->notify('danger', 'Fiche indisponible', 'La fiche cible est introuvable, archivée ou déjà fusionnée.');

            return;
        }

        $this->targetClientId = (int) $target->getKey();

        if ($sourceId === null || $sourceId <= 0) {
            return;
        }

        if ($sourceId === $this->targetClientId) {
            $this->targetClientId = 0;
            $this->notify('danger', 'Sélection invalide', 'Une fiche client ne peut pas être fusionnée avec elle-même.');

            return;
        }

        $source = $this->resolveSelectableClient($sourceId);

        if ($source === null) {
            $this->targetClientId = 0;
            $this->notify('danger', 'Fiche indisponible', 'La fiche source est introuvable, archivée ou déjà fusionnée.');

            return;
        }

        $this->sourceClientId = (int) $source->getKey();
    }

    private function resolveSelectableClient(int $identifier): ?Client
    {
        if ($identifier <= 0) {
            return null;
        }

        $client = Client::withArchived()->whereKey($identifier)->first();

        if (! $client instanceof Client || ! $this->isSelectable($client)) {
            return null;
        }

        return $client;
    }

    private function isSelectable(Client $client): bool
    {
        return $client->archived_at === null
            && $client->merged_into_client_id === null
            && $client->merged_at === null;
    }

    /**
     * @return array{0: Client, 1: Client}|null
     */
    private function loadPair(): ?array
    {
        $cacheKey = $this->targetClientId.'|'.$this->sourceClientId;

        if ($this->cachedPairKey === $cacheKey) {
            return $this->cachedPair;
        }

        $this->cachedPairKey = $cacheKey;
        $this->cachedPair = null;

        if ($this->targetClientId <= 0 || $this->sourceClientId <= 0) {
            return null;
        }

        if ($this->targetClientId === $this->sourceClientId) {
            return null;
        }

        $clients = Client::withArchived()
            ->with($this->previewRelations())
            ->whereIn('id', [$this->targetClientId, $this->sourceClientId])
            ->get()
            ->keyBy(static fn (Client $client): int => (int) $client->getKey());

        $target = $clients->get($this->targetClientId);
        $source = $clients->get($this->sourceClientId);

        if (! $target instanceof Client || ! $source instanceof Client) {
            return null;
        }

        if (! $this->isSelectable($target) || ! $this->isSelectable($source)) {
            return null;
        }

        return $this->cachedPair = [$target, $source];
    }

    /**
     * @return array<int|string, mixed>
     */
    private function previewRelations(): array
    {
        $archivedScope = $this->canViewArchives()
            ? static function ($query) {
                return $query->withoutGlobalScope('active');
            }
        : static function ($query) {
            return $query;
        };

        $relations = [
            'companyDetails',
            'individualDetails',
            'mergedInto',
            'establishments' => $archivedScope,
            'establishments.addresses' => $archivedScope,
            'establishments.addresses.typeAssignments.addressType',
            'allAddresses' => $archivedScope,
            'allAddresses.types',
            'allAddresses.typeAssignments.addressType',
            'allAddresses.establishment',
        ];

        if ($this->canViewContacts()) {
            $relations['allContacts'] = $archivedScope;
            $relations['allContacts.methods'] = $archivedScope;
            $relations[] = 'allContacts.functions';
            $relations['allContacts.establishment'] = $archivedScope;
        }

        return $relations;
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluatePlan(): array
    {
        $cacheKey = $this->targetClientId.'|'.$this->sourceClientId.'|'.hash('sha256', (string) json_encode($this->decisions));

        if ($this->cachedEvaluationKey === $cacheKey && $this->cachedEvaluation !== null) {
            return $this->cachedEvaluation;
        }

        $pair = $this->loadPair();

        if ($pair === null) {
            abort(404);
        }

        [$target, $source] = $pair;
        $preflight = app(ClientMergePreflightService::class);
        $base = $preflight->prepare($target, $source);

        $valid = [];

        foreach ($this->decisions as $key => $decision) {
            if ($this->decisionIsCurrent((string) $key, $decision, $base)) {
                $valid[(string) $key] = $decision;
            }
        }

        $payload = $this->decisionPayloads($valid, $base);
        $plan = $preflight->prepare($target, $source, $payload);

        $dropped = array_values(array_diff(array_map('strval', array_keys($this->decisions)), array_keys($valid)));

        $evaluation = [
            'target' => $target,
            'source' => $source,
            'base' => $base,
            'plan' => $plan,
            'valid' => $valid,
            'payload' => $payload,
            'dropped' => $dropped,
        ];

        $this->cachedEvaluationKey = $cacheKey;
        $this->cachedEvaluation = $evaluation;

        return $evaluation;
    }

    private function decisionIsCurrent(string $key, mixed $decision, ClientMergePlan $base): bool
    {
        if (! is_array($decision)) {
            return false;
        }

        if ((int) ($decision['target_id'] ?? 0) !== $base->targetId
            || (int) ($decision['source_id'] ?? 0) !== $base->sourceId) {
            return false;
        }

        if (($decision['kind'] ?? null) === 'field') {
            $field = $base->field($key);

            if (! $field instanceof ClientMergeField || ! $field->requiresDecision()) {
                return false;
            }

            return match ($decision['value'] ?? null) {
                ClientMergeDecision::CHOICE_TARGET => $field->targetValue !== null
                    && hash_equals((string) $decision['target_hash'], $this->valueHash($field->targetValue)),
                ClientMergeDecision::CHOICE_SOURCE => $field->sourceValue !== null
                    && hash_equals((string) $decision['source_hash'], $this->valueHash($field->sourceValue)),
                default => false,
            };
        }

        if (($decision['kind'] ?? null) === 'conflict') {
            $conflict = $this->conflictFor($key, $base);

            if (! $conflict instanceof ClientMergeConflict) {
                return false;
            }

            $identifier = $decision['value'] ?? null;

            if (! is_string($identifier) || ! ctype_digit($identifier)) {
                return false;
            }

            $recordIds = array_map('intval', is_array($decision['conflict_record_ids'] ?? null) ? $decision['conflict_record_ids'] : []);

            return $conflict->recordIds === $recordIds
                && in_array((int) $identifier, $conflict->recordIds, true);
        }

        return false;
    }

    /**
     * @param  array<string, array<string, mixed>>  $valid
     * @return list<array<string, mixed>>
     */
    private function decisionPayloads(array $valid, ClientMergePlan $base): array
    {
        $payload = [];

        foreach ($valid as $key => $decision) {
            if (($decision['kind'] ?? null) === 'field') {
                $field = $base->field($key);

                if (! $field instanceof ClientMergeField) {
                    continue;
                }

                $payload[] = [
                    'key' => $key,
                    'value' => (string) $decision['value'],
                    'expected_target_value' => $field->targetValue,
                    'expected_source_value' => $field->sourceValue,
                ];

                continue;
            }

            $payload[] = [
                'key' => $key,
                'value' => (string) $decision['value'],
            ];
        }

        return $payload;
    }

    private function conflictFor(string $key, ClientMergePlan $plan): ?ClientMergeConflict
    {
        foreach ($plan->conflicts as $conflict) {
            if ($conflict->fieldKey === $key && $conflict->requiresDecision()) {
                return $conflict;
            }
        }

        return null;
    }

    private function valueHash(?string $value): string
    {
        return hash('sha256', $value ?? '');
    }

    /**
     * @return array<int, string>
     */
    private function clientOptions(string $search): array
    {
        $query = Client::query()
            ->whereNull('merged_into_client_id')
            ->whereNull('merged_at')
            ->with(['companyDetails', 'individualDetails'])
            ->orderBy('reference')
            ->limit(50);

        $search = trim($search);

        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query
                    ->where('reference', 'like', '%'.$search.'%')
                    ->orWhereHas('companyDetails', function (Builder $company) use ($search): void {
                        $company
                            ->where('legal_name', 'like', '%'.$search.'%')
                            ->orWhere('trade_name', 'like', '%'.$search.'%');
                    })
                    ->orWhereHas('individualDetails', function (Builder $individual) use ($search): void {
                        $individual
                            ->where('first_name', 'like', '%'.$search.'%')
                            ->orWhere('last_name', 'like', '%'.$search.'%');
                    });
            });
        }

        return $query->get()
            ->mapWithKeys(fn (Client $client): array => [
                (int) $client->getKey() => $this->clientOptionLabelFor($client),
            ])
            ->all();
    }

    private function clientOptionLabel(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        $client = $this->resolveSelectableClient((int) $value);

        return $client instanceof Client ? $this->clientOptionLabelFor($client) : null;
    }

    private function clientOptionLabelFor(Client $client): string
    {
        return sprintf('%s — %s', $client->reference, $this->displayName($client));
    }

    private function displayName(Client $client): string
    {
        if ($client->type === 'company') {
            $legalName = $client->companyDetails?->legal_name;
            $tradeName = $client->companyDetails?->trade_name;

            if (is_string($legalName) && trim($legalName) !== '') {
                return $legalName;
            }

            if (is_string($tradeName) && trim($tradeName) !== '') {
                return $tradeName;
            }

            return $client->reference;
        }

        $identity = trim(sprintf(
            '%s %s',
            (string) data_get($client, 'individualDetails.first_name', ''),
            (string) data_get($client, 'individualDetails.last_name', ''),
        ));

        return $identity !== '' ? $identity : $client->reference;
    }

    /**
     * @return array<string, mixed>
     */
    private function clientCard(Client $client): array
    {
        $merged = $client->merged_into_client_id !== null || $client->merged_at !== null;

        return [
            'id' => (int) $client->getKey(),
            'reference' => $client->reference,
            'type_label' => $client->type === 'company' ? 'Entreprise' : 'Particulier',
            'display_name' => $this->displayName($client),
            'archived' => $client->archived_at !== null,
            'merged' => $merged,
            'merged_into_reference' => $client->mergedInto?->reference,
            'url' => ViewClientPage::getUrl(['client' => $client->getKey()]),
            'details' => $client->type === 'company'
                ? [
                    ['label' => 'Raison sociale', 'value' => $this->dash($client->companyDetails?->legal_name)],
                    ['label' => 'Nom commercial', 'value' => $this->dash($client->companyDetails?->trade_name)],
                    ['label' => 'SIREN', 'value' => $this->dash($client->companyDetails?->siren)],
                    ['label' => 'N° de TVA', 'value' => $this->dash($client->companyDetails?->vat_number)],
                    ['label' => 'Forme juridique', 'value' => $this->dash($client->companyDetails?->legal_form)],
                    ['label' => 'Site internet', 'value' => $this->dash($client->companyDetails?->website)],
                ]
                : [
                    ['label' => 'Civilité', 'value' => $this->dash($client->individualDetails?->title)],
                    ['label' => 'Prénom', 'value' => $this->dash($client->individualDetails?->first_name)],
                    ['label' => 'Nom', 'value' => $this->dash($client->individualDetails?->last_name)],
                ],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $valid
     * @return list<array<string, mixed>>
     */
    private function fieldsPresentation(ClientMergePlan $plan, array $valid): array
    {
        $rows = [];

        foreach ($plan->fields as $field) {
            $choice = $valid[$field->key]['value'] ?? null;
            $state = $this->fieldStatePresentation($field->state);

            $rows[] = [
                'key' => $field->key,
                'label' => $field->label,
                'type_label' => $field->typeLabel,
                'target_value' => $field->targetDisplayValue ?? $field->targetValue,
                'source_value' => $field->sourceDisplayValue ?? $field->sourceValue,
                'state_label' => $state['label'],
                'state_color' => $state['color'],
                'decision_allowed' => $field->decisionAllowed,
                'requires_decision' => $field->requiresDecision(),
                'automatic_transfer' => $field->isCustomField()
                    && $field->state === ClientMergeFieldState::SourceOnly,
                'is_custom_field' => $field->isCustomField(),
                'source_value_present' => $field->sourceValue !== null,
                'source_value_deleted_on_merge' => $field->isCustomField()
                    && $field->targetValue !== null
                    && $field->sourceValue !== null,
                'choice' => is_string($choice) ? $choice : null,
                'can_choose_target' => $field->decisionAllowed && $field->targetValue !== null,
                'can_choose_source' => $field->decisionAllowed && $field->sourceValue !== null,
            ];
        }

        return $rows;
    }

    /**
     * @return array{label: string, color: string}
     */
    private function fieldStatePresentation(ClientMergeFieldState $state): array
    {
        return match ($state) {
            ClientMergeFieldState::Identical => ['label' => 'Identique', 'color' => 'success'],
            ClientMergeFieldState::TargetOnly => ['label' => 'Cible uniquement', 'color' => 'info'],
            ClientMergeFieldState::SourceOnly => ['label' => 'Source uniquement', 'color' => 'warning'],
            ClientMergeFieldState::Different => ['label' => 'Divergent', 'color' => 'warning'],
            ClientMergeFieldState::BothMissing => ['label' => 'Absent des deux côtés', 'color' => 'gray'],
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $valid
     * @return list<array<string, mixed>>
     */
    private function conflictsPresentation(ClientMergePlan $plan, array $valid, bool $canViewContacts): array
    {
        $rows = [];
        $blocking = $plan->blockingConflicts();
        $options = $this->conflictOptionsByKey($plan, $canViewContacts);

        foreach ($plan->conflicts as $conflict) {
            if (in_array($conflict->type, [
                ClientMergeConflictType::MissingDecision,
                ClientMergeConflictType::StaleDecision,
                ClientMergeConflictType::InvalidDecision,
            ], true)) {
                continue;
            }

            if (! $conflict->blocking) {
                continue;
            }

            $key = $conflict->fieldKey ?? $conflict->type->value;
            $requiresDecision = $conflict->requiresDecision();
            $permissionBlocked = ! $canViewContacts
                && in_array($conflict->type, [
                    ClientMergeConflictType::PrimaryContact,
                    ClientMergeConflictType::PrimaryContactFunction,
                ], true);

            $selectedId = null;

            if ($requiresDecision && isset($valid[$key]['value']) && ctype_digit((string) $valid[$key]['value'])) {
                $selectedId = (int) $valid[$key]['value'];
            }

            $decided = $selectedId !== null;
            $contactUnavailable = $permissionBlocked && ! $decided;

            [$stateLabel, $stateColor] = match (true) {
                $contactUnavailable => ['Arbitrage indisponible', 'danger'],
                $requiresDecision && $decided => ['Arbitrage enregistré', 'success'],
                $requiresDecision => ['Arbitrage requis', 'warning'],
                default => ['Bloquant', 'danger'],
            };

            $rows[] = [
                'key' => 'merge-conflict-'.$conflict->type->value.'-'.($conflict->fieldKey ?? 'none').'-'.implode('-', $conflict->recordIds),
                'type' => $conflict->type->value,
                'label' => $this->conflictLabel($conflict),
                'message' => $conflict->message,
                'state_label' => $stateLabel,
                'state_color' => $stateColor,
                'requires_decision' => $requiresDecision,
                'arbitrable' => $requiresDecision && ! $permissionBlocked,
                'unavailable_reason' => $contactUnavailable
                    ? 'Cet arbitrage porte sur des contacts masqués par vos permissions. Demandez à un utilisateur habilité aux contacts de réaliser la fusion.'
                    : null,
                'help' => $this->arbitrationHelp($conflict),
                'options' => $requiresDecision && ! $permissionBlocked ? ($options[$key] ?? []) : [],
                'selected_id' => $decided ? $selectedId : null,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function conflictLabels(): array
    {
        return [
            'same_client' => 'Même fiche',
            'source_archived' => 'Fiche source archivée',
            'target_archived' => 'Fiche cible archivée',
            'source_merged' => 'Fiche source déjà fusionnée',
            'target_merged' => 'Fiche cible déjà fusionnée',
            'type_mismatch' => 'Types incompatibles',
            'siren_mismatch' => 'SIREN incompatibles',
            'siret_mismatch' => 'SIRET incompatibles',
            'missing_target_details' => 'Informations cible manquantes',
            'primary_contact' => 'Contacts principaux en conflit',
            'primary_address_type' => 'Adresses principales en conflit',
            'primary_contact_function' => 'Contacts privilégiés en conflit',
            'missing_decision' => 'Arbitrage manquant',
            'stale_decision' => 'Arbitrage obsolète',
            'invalid_decision' => 'Arbitrage invalide',
            'data_changed' => 'Données modifiées',
            'identifier_retained_on_source' => 'Identifiant conservé sur la source',
            'identifier_divergence' => 'Identifiant divergent',
            'required_custom_field_missing' => 'Champ personnalisé obligatoire manquant',
        ];
    }

    private function conflictLabel(ClientMergeConflict $conflict): string
    {
        return $this->conflictLabels()[$conflict->type->value] ?? 'Conflit de fusion';
    }

    private function arbitrationHelp(ClientMergeConflict $conflict): ?string
    {
        return match ($conflict->type) {
            ClientMergeConflictType::PrimaryContact => 'Choisissez le contact qui perdra son statut principal ; l’autre conservera ce statut.',
            ClientMergeConflictType::PrimaryContactFunction => 'Choisissez le contact privilégié qui perdra ce statut pour cette fonction ; l’autre le conservera.',
            ClientMergeConflictType::PrimaryAddressType => 'Choisissez l’adresse qui perdra son statut principal pour ce type ; l’autre restera principale.',
            default => null,
        };
    }

    /**
     * Builds the arbitration options for every conflict, grouped by record type.
     *
     * @return array<string, list<array{id: int, label: string, side: ?string}>>
     */
    private function conflictOptionsByKey(ClientMergePlan $plan, bool $canViewContacts): array
    {
        $conflicts = array_values(array_filter(
            $plan->conflicts,
            static fn (ClientMergeConflict $conflict): bool => $conflict->requiresDecision(),
        ));

        if ($conflicts === []) {
            return [];
        }

        $contactIds = [];
        $functionAssignmentIds = [];
        $addressAssignmentIds = [];
        $establishmentIds = [];
        $clientIds = [];

        foreach ($conflicts as $conflict) {
            if (! $canViewContacts && in_array($conflict->type, [
                ClientMergeConflictType::PrimaryContact,
                ClientMergeConflictType::PrimaryContactFunction,
            ], true)) {
                continue;
            }

            foreach ($conflict->recordIds as $identifier) {
                match ($conflict->recordType) {
                    'client_contact' => $contactIds[] = $identifier,
                    'client_contact_function_assignment' => $functionAssignmentIds[] = $identifier,
                    'client_address_type_assignment' => $addressAssignmentIds[] = $identifier,
                    'client_establishment' => $establishmentIds[] = $identifier,
                    'client' => $clientIds[] = $identifier,
                    default => null,
                };
            }
        }

        $functionAssignments = $functionAssignmentIds === []
            ? collect()
            : ClientContactFunctionAssignment::query()
                ->with('contactFunction')
                ->whereIn('id', array_values(array_unique($functionAssignmentIds)))
                ->get()
                ->keyBy('id');

        foreach ($functionAssignments as $assignment) {
            $contactIds[] = (int) $assignment->client_contact_id;
        }

        $addressAssignments = $addressAssignmentIds === []
            ? collect()
            : ClientAddressTypeAssignment::query()
                ->with('addressType')
                ->whereIn('id', array_values(array_unique($addressAssignmentIds)))
                ->get()
                ->keyBy('id');

        $addressIds = [];

        foreach ($addressAssignments as $assignment) {
            $addressIds[] = (int) $assignment->client_address_id;
        }

        $addresses = $addressIds === []
            ? collect()
            : ClientAddress::withArchived()
                ->whereIn('id', array_values(array_unique($addressIds)))
                ->get()
                ->keyBy('id');

        foreach ($addresses as $address) {
            if ($address->client_establishment_id !== null) {
                $establishmentIds[] = (int) $address->client_establishment_id;
            }

            if ($address->client_id !== null) {
                $clientIds[] = (int) $address->client_id;
            }
        }

        $contacts = $contactIds === []
            ? collect()
            : ClientContact::withArchived()
                ->whereIn('id', array_values(array_unique($contactIds)))
                ->get()
                ->keyBy('id');

        foreach ($contacts as $contact) {
            if ($contact->client_establishment_id !== null) {
                $establishmentIds[] = (int) $contact->client_establishment_id;
            }

            if ($contact->client_id !== null) {
                $clientIds[] = (int) $contact->client_id;
            }
        }

        $establishments = $establishmentIds === []
            ? collect()
            : ClientEstablishment::withArchived()
                ->whereIn('id', array_values(array_unique($establishmentIds)))
                ->get()
                ->keyBy('id');

        foreach ($establishments as $establishment) {
            $clientIds[] = (int) $establishment->client_id;
        }

        $clients = $clientIds === []
            ? collect()
            : Client::withArchived()
                ->whereIn('id', array_values(array_unique($clientIds)))
                ->get()
                ->keyBy('id');

        $side = function (?int $ownerId) use ($plan): ?string {
            return match ($ownerId) {
                $plan->targetId => 'Cible',
                $plan->sourceId => 'Source',
                default => null,
            };
        };

        $options = [];

        foreach ($conflicts as $conflict) {
            if (! $canViewContacts && in_array($conflict->type, [
                ClientMergeConflictType::PrimaryContact,
                ClientMergeConflictType::PrimaryContactFunction,
            ], true)) {
                continue;
            }

            $key = $conflict->fieldKey ?? $conflict->type->value;
            $list = [];

            foreach ($conflict->recordIds as $identifier) {
                [$label, $ownerId] = $this->conflictRecordDescriptor(
                    $conflict,
                    $identifier,
                    $contacts,
                    $functionAssignments,
                    $addressAssignments,
                    $addresses,
                    $establishments,
                    $clients,
                );

                $list[] = [
                    'id' => $identifier,
                    'label' => $label,
                    'side' => $side($ownerId),
                ];
            }

            $options[$key] = $list;
        }

        return $options;
    }

    /**
     * @param  Collection<int, ClientContact>  $contacts
     * @param  Collection<int, ClientContactFunctionAssignment>  $functionAssignments
     * @param  Collection<int, ClientAddressTypeAssignment>  $addressAssignments
     * @param  Collection<int, ClientAddress>  $addresses
     * @param  Collection<int, ClientEstablishment>  $establishments
     * @param  Collection<int, Client>  $clients
     * @return array{0: string, 1: ?int}
     */
    private function conflictRecordDescriptor(
        ClientMergeConflict $conflict,
        int $identifier,
        Collection $contacts,
        Collection $functionAssignments,
        Collection $addressAssignments,
        Collection $addresses,
        Collection $establishments,
        Collection $clients,
    ): array {
        if ($conflict->recordType === 'client_contact') {
            $contact = $contacts->get($identifier);

            if (! $contact instanceof ClientContact) {
                return ['Contact #'.$identifier, null];
            }

            $ownerId = $this->recordOwnerId(
                $contact->client_id !== null ? (int) $contact->client_id : null,
                $contact->client_establishment_id !== null ? (int) $contact->client_establishment_id : null,
                $establishments,
            );

            return ['Contact « '.$this->contactName($contact, $identifier).' »', $ownerId];
        }

        if ($conflict->recordType === 'client_contact_function_assignment') {
            $assignment = $functionAssignments->get($identifier);

            if (! $assignment instanceof ClientContactFunctionAssignment) {
                return ['Contact privilégié #'.$identifier, null];
            }

            $contact = $contacts->get((int) $assignment->client_contact_id);
            $label = $contact instanceof ClientContact
                ? 'Contact « '.$this->contactName($contact, (int) $assignment->client_contact_id).' »'
                : 'Contact #'.$assignment->client_contact_id;

            $function = $assignment->contactFunction?->name;

            if ($function !== null && $function !== '') {
                $label .= ' — fonction '.$function;
            }

            $ownerId = $contact instanceof ClientContact
                ? $this->recordOwnerId(
                    $contact->client_id !== null ? (int) $contact->client_id : null,
                    $contact->client_establishment_id !== null ? (int) $contact->client_establishment_id : null,
                    $establishments,
                )
                : null;

            return [$label, $ownerId];
        }

        if ($conflict->recordType === 'client_address_type_assignment') {
            $assignment = $addressAssignments->get($identifier);

            if (! $assignment instanceof ClientAddressTypeAssignment) {
                return ['Adresse principale #'.$identifier, null];
            }

            $address = $addresses->get((int) $assignment->client_address_id);
            $label = $address instanceof ClientAddress
                ? ($address->label ?: 'Adresse #'.$address->getKey())
                : 'Adresse #'.$assignment->client_address_id;

            $type = $assignment->addressType?->name;

            if ($type !== null && $type !== '') {
                $label .= ' — type '.$type;
            }

            $ownerId = $address instanceof ClientAddress
                ? $this->recordOwnerId(
                    $address->client_id !== null ? (int) $address->client_id : null,
                    $address->client_establishment_id !== null ? (int) $address->client_establishment_id : null,
                    $establishments,
                )
                : null;

            return [$label, $ownerId];
        }

        if ($conflict->recordType === 'client_establishment') {
            $establishment = $establishments->get($identifier);

            if (! $establishment instanceof ClientEstablishment) {
                return ['Établissement #'.$identifier, null];
            }

            $label = $establishment->name ? 'Établissement « '.$establishment->name.' »' : 'Établissement #'.$identifier;

            return [$label, (int) $establishment->client_id];
        }

        if ($conflict->recordType === 'client') {
            $client = $clients->get($identifier);

            return [$client instanceof Client ? $client->reference : 'Client #'.$identifier, $identifier];
        }

        return ['Enregistrement #'.$identifier, null];
    }

    /**
     * @param  Collection<int, ClientEstablishment>  $establishments
     */
    private function recordOwnerId(?int $clientId, ?int $establishmentId, Collection $establishments): ?int
    {
        if ($clientId !== null) {
            return $clientId;
        }

        if ($establishmentId === null) {
            return null;
        }

        $establishment = $establishments->get($establishmentId);

        return $establishment instanceof ClientEstablishment
            ? (int) $establishment->client_id
            : null;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  list<array<string, mixed>>  $conflicts
     * @return list<array{label: string, value: string}>
     */
    private function decisionSummary(array $fields, array $conflicts): array
    {
        $summary = [];

        foreach ($fields as $field) {
            if (! $field['choice']) {
                continue;
            }

            $selected = $field['choice'] === ClientMergeDecision::CHOICE_SOURCE
                ? $field['source_value']
                : $field['target_value'];

            $summary[] = [
                'label' => (string) $field['label'],
                'value' => sprintf(
                    'Valeur de la %s retenue : %s',
                    $field['choice'] === ClientMergeDecision::CHOICE_SOURCE ? 'source' : 'cible',
                    $selected ?? '—',
                ),
            ];
        }

        foreach ($conflicts as $conflict) {
            if (! $conflict['requires_decision'] || $conflict['selected_id'] === null) {
                continue;
            }

            $selected = null;
            $other = null;

            foreach ($conflict['options'] as $option) {
                if ($option['id'] === $conflict['selected_id']) {
                    $selected = $option;

                    continue;
                }

                $other ??= $option;
            }

            if (! is_array($selected)) {
                $summary[] = [
                    'label' => (string) $conflict['label'],
                    'value' => 'Arbitrage enregistré sur un enregistrement masqué.',
                ];

                continue;
            }

            $summary[] = [
                'label' => (string) $conflict['label'],
                'value' => sprintf(
                    'Démarquer %s ; %s conserve le statut principal.',
                    $this->optionLabel($selected),
                    is_array($other) ? $this->optionLabel($other) : 'l’autre enregistrement',
                ),
            ];
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $option
     */
    private function optionLabel(array $option): string
    {
        $label = is_string($option['label'] ?? null) ? $option['label'] : '';
        $side = is_string($option['side'] ?? null) ? $option['side'] : null;

        return $side !== null
            ? sprintf('%s (%s)', $label, $side)
            : $label;
    }

    private function contactName(?ClientContact $contact, int $identifier): string
    {
        if (! $contact instanceof ClientContact) {
            return 'Contact #'.$identifier;
        }

        $name = trim(sprintf(
            '%s %s %s',
            (string) ($contact->title ?? ''),
            (string) ($contact->first_name ?? ''),
            (string) ($contact->last_name ?? ''),
        ));

        return $name !== '' ? $name : 'Contact #'.$identifier;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function limitationsPresentation(ClientMergePlan $plan): array
    {
        return array_map(fn (ClientMergeConflict $conflict): array => [
            'code' => $conflict->type->value,
            'label' => $this->conflictLabel($conflict),
            'message' => $conflict->message,
        ], $plan->limitations());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function establishmentsPresentation(Client $client): array
    {
        return $client->establishments
            ->map(fn (ClientEstablishment $establishment): array => [
                'name' => $establishment->name ?: 'Établissement sans nom',
                'siret' => $establishment->siret ?: '—',
                'head_office' => $establishment->is_head_office,
                'archived' => $establishment->archived_at !== null,
                'address' => $this->establishmentAddress($establishment),
            ])
            ->values()
            ->all();
    }

    private function establishmentAddress(ClientEstablishment $establishment): string
    {
        $address = $establishment->addresses->first(
            static fn (ClientAddress $address): bool => $address->typeAssignments->contains(
                static fn (ClientAddressTypeAssignment $assignment): bool => $assignment->is_primary,
            ),
        ) ?? $establishment->addresses->first();

        return $address instanceof ClientAddress ? $this->formatAddress($address) : '—';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function contactsPresentation(Client $client): array
    {
        return $client->allContacts
            ->map(fn (ClientContact $contact): array => [
                'name' => $this->contactName($contact, (int) $contact->getKey()),
                'job_title' => $contact->job_title,
                'owner' => data_get($contact, 'establishment.name') ?: 'Client',
                'primary' => (bool) $contact->is_primary,
                'archived' => $contact->archived_at !== null,
                'functions' => $contact->functions
                    ->map(static fn ($function): array => [
                        'name' => (string) $function->name,
                        'primary' => (bool) data_get($function, 'pivot.is_primary', false),
                    ])
                    ->values()
                    ->all(),
                'methods' => $contact->methods
                    ->map(static fn (ClientContactMethod $method): array => [
                        'channel' => match (mb_strtolower((string) $method->channel)) {
                            'email' => 'E-mail',
                            'phone' => 'Téléphone',
                            'fax' => 'Fax',
                            'website' => 'Site internet',
                            default => ucfirst((string) $method->channel),
                        },
                        'type' => $method->type,
                        'value' => $method->value,
                        'primary' => (bool) $method->is_primary,
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function addressesPresentation(Client $client): array
    {
        return $client->allAddresses
            ->map(fn (ClientAddress $address): array => [
                'label' => $address->label ?: 'Adresse',
                'types' => $address->typeAssignments
                    ->map(static fn (ClientAddressTypeAssignment $assignment): string => trim(
                        (string) data_get($assignment, 'addressType.name')
                        .($assignment->is_primary ? ' (principale)' : ''),
                    ))
                    ->filter()
                    ->implode(', ') ?: '—',
                'address' => $this->formatAddress($address),
                'owner' => data_get($address, 'establishment.name') ?: 'Client',
                'archived' => $address->archived_at !== null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function notesPresentation(Client $client): array
    {
        return $client->notes()
            ->with('user')
            ->orderByDesc('noted_at')
            ->orderByDesc('id')
            ->get()
            ->map(static function (ClientNote $note): array {
                $notedAt = $note->getAttribute('noted_at');

                return [
                    'content' => (string) $note->content,
                    'author' => data_get($note, 'user.name') ?: 'Utilisateur inconnu',
                    'noted_at' => $notedAt instanceof \DateTimeInterface ? $notedAt->format('d/m/Y H:i') : null,
                ];
            })
            ->values()
            ->all();
    }

    private function formatAddress(ClientAddress $address): string
    {
        $locality = trim(sprintf('%s %s', (string) ($address->postal_code ?? ''), (string) ($address->city ?? '')));

        $parts = [];

        foreach ([
            $address->line_1,
            $address->line_2,
            $address->line_3,
            $locality,
            $address->country,
        ] as $part) {
            if (is_string($part) && trim($part) !== '') {
                $parts[] = trim($part);
            }
        }

        return $parts === [] ? '—' : implode(', ', $parts);
    }

    /**
     * @return array<string, mixed>
     */
    private function consequencesPresentation(Client $target, Client $source, bool $canViewArchives): array
    {
        $establishments = $canViewArchives
            ? ClientEstablishment::withArchived()
            : ClientEstablishment::query();
        $contacts = $canViewArchives ? ClientContact::withArchived() : ClientContact::query();
        $addresses = $canViewArchives ? ClientAddress::withArchived() : ClientAddress::query();

        $establishmentIds = (clone $establishments)->where('client_id', $source->getKey())->select('id');

        $contactCount = (clone $contacts)->where(function (Builder $query) use ($source, $establishmentIds): void {
            $query->where('client_id', $source->getKey())
                ->orWhereIn('client_establishment_id', $establishmentIds);
        })->count();

        $addressCount = (clone $addresses)->where(function (Builder $query) use ($source, $establishmentIds): void {
            $query->where('client_id', $source->getKey())
                ->orWhereIn('client_establishment_id', $establishmentIds);
        })->count();

        $archivedCounts = null;

        if ($canViewArchives) {
            $archivedCounts = [
                'establishments' => ClientEstablishment::withArchived()
                    ->where('client_id', $source->getKey())
                    ->whereNotNull('archived_at')
                    ->count(),
                'contacts' => ClientContact::withArchived()
                    ->where(function (Builder $query) use ($source, $establishmentIds): void {
                        $query->where('client_id', $source->getKey())
                            ->orWhereIn('client_establishment_id', $establishmentIds);
                    })
                    ->whereNotNull('archived_at')
                    ->count(),
                'addresses' => ClientAddress::withArchived()
                    ->where(function (Builder $query) use ($source, $establishmentIds): void {
                        $query->where('client_id', $source->getKey())
                            ->orWhereIn('client_establishment_id', $establishmentIds);
                    })
                    ->whereNotNull('archived_at')
                    ->count(),
            ];
        }

        return [
            'establishments' => (clone $establishments)->where('client_id', $source->getKey())->count(),
            'contacts' => $contactCount,
            'addresses' => $addressCount,
            'notes' => $source->notes()->count(),
            'custom_fields' => ClientCustomFieldValue::query()
                ->where('client_id', $source->getKey())
                ->count(),
            'includes_archived' => $canViewArchives,
            'archived' => $archivedCounts,
            'merged_clients' => Client::withArchived()
                ->where('merged_into_client_id', $source->getKey())
                ->orderBy('reference')
                ->pluck('reference')
                ->all(),
            'target_reference' => $target->reference,
            'source_reference' => $source->reference,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function historyPresentation(Client $target, Client $source): array
    {
        return ClientActivityLog::query()
            ->with('actor')
            ->where('subject_type', $target->getMorphClass())
            ->whereIn('subject_id', [$target->getKey(), $source->getKey()])
            ->whereIn('action', [ClientMergeExecutor::ACTION_MERGED_IN, ClientMergeExecutor::ACTION_MERGED_INTO])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (ClientActivityLog $log): array => [
                'date' => $log->occurred_at->format('d/m/Y H:i'),
                'action' => $this->mergeActionLabel($log->action),
                'actor' => data_get($log, 'actor.name') ?: 'Utilisateur inconnu',
                'subject' => (int) $log->subject_id === (int) $source->getKey()
                    ? 'Source '.$source->reference
                    : 'Cible '.$target->reference,
                'target_reference' => data_get($log->context, 'target_reference'),
                'source_reference' => data_get($log->context, 'source_reference'),
                'transferred' => $this->transferredSummary(data_get($log->context, 'transferred')),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resultPresentation(): ?array
    {
        if (! is_array($this->lastMergeResult)) {
            return null;
        }

        $result = $this->lastMergeResult;
        $targetId = (int) $result['target_id'];
        $sourceId = (int) $result['source_id'];

        $target = Client::withArchived()->with(['companyDetails', 'individualDetails'])->whereKey($targetId)->first();
        $source = Client::withArchived()->whereKey($sourceId)->first();

        $logs = ClientActivityLog::query()
            ->with('actor')
            ->whereIn('id', is_array($result['activity_log_ids']) ? $result['activity_log_ids'] : [])
            ->orderBy('id')
            ->get();

        $mergedAt = is_string($result['merged_at'] ?? null)
            ? Carbon::parse($result['merged_at'])->format('d/m/Y à H:i')
            : null;

        $appliedDecisions = is_array($result['applied_decision_labels'] ?? null)
            ? $result['applied_decision_labels']
            : (is_array($result['applied_decisions'] ?? null) ? $result['applied_decisions'] : []);

        return [
            'target_reference' => $result['target_reference'],
            'source_reference' => $result['source_reference'],
            'target_id' => $targetId,
            'source_id' => $sourceId,
            'merged_at' => $mergedAt,
            'applied_decisions' => $appliedDecisions,
            'transferred' => $result['transferred'],
            'target_name' => $target instanceof Client ? $this->displayName($target) : null,
            'target_url' => ViewClientPage::getUrl(['client' => $targetId]),
            'source_merged' => $source instanceof Client
                && ($source->merged_into_client_id !== null || $source->merged_at !== null),
            'source_url' => $source instanceof Client && $this->canViewArchives()
                ? ViewClientPage::getUrl(['client' => $sourceId])
                : null,
            'can_view_source' => $this->canViewArchives(),
            'traceability' => $logs->map(fn (ClientActivityLog $log): array => [
                'date' => $log->occurred_at->format('d/m/Y H:i'),
                'action' => $this->mergeActionLabel($log->action),
                'actor' => data_get($log, 'actor.name') ?: 'Utilisateur inconnu',
                'transferred' => $this->transferredSummary(data_get($log->context, 'transferred')),
                'limitations' => $this->limitationContextSummary(data_get($log->context, 'limitations')),
            ])->values()->all(),
        ];
    }

    /**
     * @return list<string>
     */
    private function limitationContextSummary(mixed $limitations): array
    {
        if (! is_array($limitations)) {
            return [];
        }

        $messages = [];

        foreach ($limitations as $limitation) {
            $message = is_array($limitation) ? ($limitation['message'] ?? null) : null;

            if (is_string($message) && $message !== '') {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private function transferredSummary(mixed $transferred): array
    {
        if (! is_array($transferred)) {
            return [];
        }

        $labels = [
            'establishments' => 'établissement(s)',
            'contacts' => 'contact(s)',
            'addresses' => 'adresse(s)',
            'notes' => 'note(s)',
            'custom_fields' => 'champ(s) personnalisé(s) traité(s)',
        ];

        $summary = [];

        foreach ($transferred as $key => $count) {
            if (! is_numeric($count)) {
                continue;
            }

            $summary[] = sprintf('%d %s', (int) $count, $labels[$key] ?? (string) $key);
        }

        return $summary;
    }

    private function mergeActionLabel(string $action): string
    {
        return match ($action) {
            ClientMergeExecutor::ACTION_MERGED_IN => 'Fiche cible ayant absorbé une source',
            ClientMergeExecutor::ACTION_MERGED_INTO => 'Fiche source fusionnée',
            default => $action,
        };
    }

    private function blockingMessage(ClientMergePlan $plan): string
    {
        $messages = $plan->blockingMessages();

        return $messages === [] ? 'La fusion est refusée.' : implode(' ', $messages);
    }

    /**
     * Blocking conflicts that cannot be solved by an arbitration decision.
     *
     * @return list<ClientMergeConflict>
     */
    private function nonArbitrableBlockingConflicts(ClientMergePlan $plan): array
    {
        return array_values(array_filter(
            $plan->blockingConflicts(),
            static fn (ClientMergeConflict $conflict): bool => ! $conflict->requiresDecision()
                && ! in_array($conflict->type, [
                    ClientMergeConflictType::MissingDecision,
                    ClientMergeConflictType::StaleDecision,
                    ClientMergeConflictType::InvalidDecision,
                ], true),
        ));
    }

    /**
     * Business labels of the field and conflict keys, built before execution
     * so the result screen never displays technical keys.
     *
     * @return array<string, string>
     */
    private function decisionLabelMap(ClientMergePlan $base, ClientMergePlan $plan): array
    {
        $labels = [];

        foreach ($base->fields as $field) {
            $labels[$field->key] = $field->label;
        }

        foreach ($plan->conflicts as $conflict) {
            if ($conflict->fieldKey !== null) {
                $labels[$conflict->fieldKey] = $this->conflictLabel($conflict);
            }
        }

        return $labels;
    }

    private function dash(mixed $value): string
    {
        return is_string($value) && trim($value) !== '' ? $value : '—';
    }

    private function notify(string $level, string $title, string $body): void
    {
        $notification = Notification::make()->title($title)->body($body);

        match ($level) {
            'success' => $notification->success(),
            'warning' => $notification->warning(),
            'info' => $notification->info(),
            default => $notification->danger(),
        };

        $notification->send();
    }
}
