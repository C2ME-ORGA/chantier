<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\DismissClientDuplicateCandidate;
use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Data\ClientDuplicateCandidateComparison;
use App\Domains\Clients\Data\ClientDuplicateCandidateComparisonState;
use App\Domains\Clients\Data\ClientDuplicateCandidateReasons;
use App\Domains\Clients\Data\ClientDuplicateCandidateReasonsState;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Data\ClientDuplicateComparedValue;
use App\Domains\Clients\Data\ClientDuplicateComparisonFieldState;
use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateIncompatibility;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Data\ClientDuplicateScoreContribution;
use App\Domains\Clients\Data\ClientDuplicateScoreFamily;
use App\Domains\Clients\Data\ClientDuplicateSignal;
use App\Domains\Clients\Data\ClientDuplicateSignalCategory;
use App\Domains\Clients\Data\ClientDuplicateSignalStrength;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressTypeAssignment;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientDuplicateCandidateComparisonService;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use UnexpectedValueException;

class ViewClientDuplicatePage extends Page
{
    protected string $view = 'filament.pages.clients.duplicate-detail';

    protected static ?string $slug = 'clients/doublons/{candidate}';

    protected static bool $shouldRegisterNavigation = false;

    public int $candidateId = 0;

    #[Url(as: 'tab', history: true)]
    public string $activeTab = 'synthese';

    #[Url(as: 'conserver', history: true)]
    public string $preservedSide = 'left';

    /** @var array<string, mixed>|null */
    private ?array $viewDataCache = null;

    public static function canAccess(): bool
    {
        $actor = Auth::user();

        return $actor instanceof User
            && $actor->can('clients.doublons.view')
            && $actor->can('clients.clients.view');
    }

    public function getTitle(): string
    {
        return 'Comparaison de doublons';
    }

    public function mount(int|string $candidate): void
    {
        $this->authorizeAccess();
        $this->candidateId = (int) $candidate;
        $this->activeTab = self::normalizeTab($this->activeTab);
        $this->preservedSide = self::normalizePreservedSide($this->preservedSide);

        $context = $this->resolveContext();

        $this->assertArchivesAccessible($context['clients'], $this->canViewArchives());
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
        $this->viewDataCache = null;
    }

    public function updatedActiveTab(string $tab): void
    {
        $this->activeTab = self::normalizeTab($tab);
        $this->viewDataCache = null;
    }

    public function updatedPreservedSide(string $side): void
    {
        $this->preservedSide = self::normalizePreservedSide($side);
        $this->viewDataCache = null;
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.clients.partials.duplicate-header', $this->getViewData());
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        if ($this->viewDataCache !== null) {
            return $this->viewDataCache;
        }

        $this->authorizeAccess();

        $context = $this->resolveContext();
        $candidate = $context['candidate'];
        $canViewArchives = $this->canViewArchives();
        $canViewContacts = $this->canViewContacts();

        $this->assertArchivesAccessible($context['clients'], $canViewArchives);

        $comparison = app(ClientDuplicateCandidateComparisonService::class)->compare(
            $candidate,
            $canViewArchives ? ClientComparisonMode::Archives : ClientComparisonMode::Active,
        );

        $richClients = $this->loadPresentationClients(
            $context['first_id'],
            $context['second_id'],
            $canViewArchives,
            $canViewContacts,
        );
        $comparisonState = $this->comparisonStatePresentation($comparison);
        $contactValues = $canViewContacts ? [] : $this->contactValuesForRedaction($comparison);
        $reasons = $this->reasonsPresentation($comparison->reasons, $canViewContacts, $contactValues);
        $fields = $comparison->isComparable()
            ? $this->fieldsPresentation($comparison, $canViewContacts)
            : [];

        $preservedSide = self::normalizePreservedSide($this->preservedSide);
        $mergeUrls = [
            'left' => ClientMergePage::getUrl([
                'target' => $context['first_id'],
                'source' => $context['second_id'],
            ]),
            'right' => ClientMergePage::getUrl([
                'target' => $context['second_id'],
                'source' => $context['first_id'],
            ]),
        ];
        $canMerge = $this->canMerge($comparison, $context['clients'], $context['first_id'], $context['second_id']);

        return $this->viewDataCache = [
            'candidate' => [
                'id' => (int) $candidate->getKey(),
                'show_score' => $canViewContacts,
                'score' => $canViewContacts ? $this->formatScore($comparison->score) : null,
                'level' => $canViewContacts ? ($comparison->level?->label() ?? 'Inconnu') : null,
                'level_color' => $canViewContacts ? $this->levelColor($comparison->level) : null,
                'status' => $this->statusLabel($comparison->status),
                'status_color' => $this->statusColor($comparison->status),
                'detected_at' => $candidate->detected_at->format('d/m/Y H:i'),
                'historical_fusionability' => $reasons['fusionability'],
                'historical_fusionability_color' => $reasons['fusionability_color'],
            ],
            'comparison_state' => $comparisonState,
            'is_comparable' => $comparison->isComparable(),
            'is_merged' => $comparison->state === ClientDuplicateCandidateComparisonState::NotComparableMerged,
            'can_dismiss' => $this->canDismissCandidate(),
            'clients' => [
                'left' => $this->clientCard($richClients[0]),
                'right' => $this->clientCard($richClients[1]),
            ],
            'fields' => $fields,
            'section_states' => $this->sectionStates($fields),
            'establishments' => $comparison->isComparable()
                ? [
                    'left' => $this->establishmentsPresentation($richClients[0]),
                    'right' => $this->establishmentsPresentation($richClients[1]),
                ]
                : ['left' => [], 'right' => []],
            'addresses' => $comparison->isComparable()
                ? [
                    'left' => $this->addressesPresentation($richClients[0]),
                    'right' => $this->addressesPresentation($richClients[1]),
                ]
                : ['left' => [], 'right' => []],
            'contacts' => [
                'visible' => $canViewContacts,
                'message' => 'Les informations détaillées des contacts ne sont pas accessibles avec vos permissions actuelles.',
                'left' => $canViewContacts ? $this->contactsPresentation($richClients[0]) : [],
                'right' => $canViewContacts ? $this->contactsPresentation($richClients[1]) : [],
            ],
            'current_incompatibilities' => $comparison->isComparable()
                ? $this->incompatibilitiesPresentation($comparison->incompatibilities, $contactValues)
                : [],
            'reasons' => $reasons,
            'can_view_archives' => $canViewArchives,
            'can_view_contacts' => $canViewContacts,
            'can_merge' => $canMerge,
            'activeTab' => self::normalizeTab($this->activeTab),
            'preserved_side' => $preservedSide,
            'merge_urls' => $mergeUrls,
            'merge_url' => $mergeUrls[$preservedSide],
            'list_url' => ClientDuplicatesPage::getUrl(),
        ];
    }

    /**
     * @return array{candidate: ClientDuplicateCandidate, clients: Collection<int, Client>, first_id: int, second_id: int}
     */
    private function resolveContext(): array
    {
        $candidate = ClientDuplicateCandidate::query()->findOrFail($this->candidateId);
        $firstId = (int) min((int) $candidate->client_id, (int) $candidate->candidate_client_id);
        $secondId = (int) max((int) $candidate->client_id, (int) $candidate->candidate_client_id);

        $clients = Client::withArchived()
            ->whereIn('id', [$firstId, $secondId])
            ->get()
            ->keyBy(static fn (Client $client): int => (int) $client->getKey());

        return [
            'candidate' => $candidate,
            'clients' => $clients,
            'first_id' => $firstId,
            'second_id' => $secondId,
        ];
    }

    /**
     * @param  Collection<int, Client>  $clients
     */
    private function assertArchivesAccessible(Collection $clients, bool $canViewArchives): void
    {
        if ($canViewArchives) {
            return;
        }

        abort_if(
            $clients->contains(static fn (Client $client): bool => $client->archived_at !== null),
            403,
        );
    }

    /**
     * @return array{0: ?Client, 1: ?Client}
     */
    private function loadPresentationClients(
        int $firstId,
        int $secondId,
        bool $canViewArchives,
        bool $canViewContacts,
    ): array {
        $relations = ['companyDetails', 'individualDetails'];

        $relations['mergedInto'] = $canViewArchives
            ? static fn ($query) => $query->withoutGlobalScope('active')
            : static fn ($query) => $query;

        foreach ([
            'establishments',
            'establishments.addresses',
            'establishments.addresses.typeAssignments.addressType',
            'allAddresses',
            'allAddresses.typeAssignments.addressType',
            'allAddresses.establishment',
        ] as $relation) {
            $relations[$relation] = $canViewArchives
                ? static fn ($query) => $query->withoutGlobalScope('active')
                : static fn ($query) => $query;
        }

        if ($canViewContacts) {
            foreach ([
                'allContacts',
                'allContacts.methods',
                'allContacts.establishment',
            ] as $relation) {
                $relations[$relation] = $canViewArchives
                    ? static fn ($query) => $query->withoutGlobalScope('active')
                    : static fn ($query) => $query;
            }
        }

        $loaded = Client::withArchived()
            ->with($relations)
            ->whereIn('id', [$firstId, $secondId])
            ->get()
            ->keyBy(static fn (Client $client): int => (int) $client->getKey());

        return [$loaded->get($firstId), $loaded->get($secondId)];
    }

    /**
     * @return array<string, mixed>
     */
    private function clientCard(?Client $client): array
    {
        if (! $client instanceof Client) {
            return [
                'id' => null,
                'reference' => '—',
                'type' => '—',
                'display_name' => 'Client introuvable',
                'details' => [],
                'archived' => false,
                'merged' => false,
                'merged_into_reference' => null,
                'url' => null,
            ];
        }

        $details = [];

        if ($client->type === 'company') {
            $details = [
                ['label' => 'Raison sociale', 'value' => $this->dash(data_get($client, 'companyDetails.legal_name'))],
                ['label' => 'Nom commercial', 'value' => $this->dash(data_get($client, 'companyDetails.trade_name'))],
                ['label' => 'Forme juridique', 'value' => $this->dash(data_get($client, 'companyDetails.legal_form'))],
                ['label' => 'SIREN', 'value' => $this->dash(data_get($client, 'companyDetails.siren'))],
                ['label' => 'N° de TVA', 'value' => $this->dash(data_get($client, 'companyDetails.vat_number'))],
                ['label' => 'Site internet', 'value' => $this->dash(data_get($client, 'companyDetails.website'))],
            ];
        } else {
            $details = [
                ['label' => 'Prénom', 'value' => $this->dash(data_get($client, 'individualDetails.first_name'))],
                ['label' => 'Nom', 'value' => $this->dash(data_get($client, 'individualDetails.last_name'))],
            ];
        }

        $merged = $client->merged_into_client_id !== null || $client->merged_at !== null;
        $mergedIntoReference = $client->relationLoaded('mergedInto')
            ? data_get($client, 'mergedInto.reference')
            : null;

        return [
            'id' => (int) $client->getKey(),
            'reference' => $client->reference,
            'type' => $client->type === 'company' ? 'Entreprise' : 'Particulier',
            'display_name' => $this->clientDisplayName($client),
            'details' => $details,
            'archived' => $client->archived_at !== null,
            'merged' => $merged,
            'merged_into_reference' => is_string($mergedIntoReference) && $mergedIntoReference !== ''
                ? $mergedIntoReference
                : null,
            'url' => ViewClientPage::getUrl(['client' => $client->getKey()]),
        ];
    }

    private function clientDisplayName(Client $client): string
    {
        if ($client->type === 'company') {
            $legalName = data_get($client, 'companyDetails.legal_name');
            $tradeName = data_get($client, 'companyDetails.trade_name');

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
     * @return list<array{key: string, label: string, left: string, right: string, state_label: string, state_color: string}>
     */
    private function fieldsPresentation(ClientDuplicateCandidateComparison $comparison, bool $canViewContacts): array
    {
        $rows = [];

        foreach ($comparison->fields as $field) {
            if (! $canViewContacts && $field->key === 'contacts') {
                continue;
            }

            $state = $this->fieldStatePresentation($field->state);

            $rows[] = [
                'key' => $field->key,
                'label' => $field->label,
                'left' => $this->fieldValue($field->key, $field->leftOriginal),
                'right' => $this->fieldValue($field->key, $field->rightOriginal),
                'state_label' => $state['label'],
                'state_color' => $state['color'],
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{key: string, label: string, left: string, right: string, state_label: string, state_color: string}>  $fields
     * @return array{establishments: ?array{label: string, color: string}, addresses: ?array{label: string, color: string}, contacts: ?array{label: string, color: string}}
     */
    private function sectionStates(array $fields): array
    {
        $states = [];

        foreach ($fields as $field) {
            $states[$field['key']] = [
                'label' => $field['state_label'],
                'color' => $field['state_color'],
            ];
        }

        return [
            'establishments' => $states['establishments_siret'] ?? null,
            'addresses' => $states['addresses'] ?? null,
            'contacts' => $states['contacts'] ?? null,
        ];
    }

    private function fieldValue(string $key, ?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '—';
        }

        if ($key === 'type') {
            return match ($value) {
                'company' => 'Entreprise',
                'individual' => 'Particulier',
                default => $value,
            };
        }

        return $value;
    }

    /**
     * @return array{label: string, color: string}
     */
    private function fieldStatePresentation(ClientDuplicateComparisonFieldState $state): array
    {
        return match ($state) {
            ClientDuplicateComparisonFieldState::Same => ['label' => 'Identique', 'color' => 'success'],
            ClientDuplicateComparisonFieldState::Different => ['label' => 'Différent', 'color' => 'warning'],
            ClientDuplicateComparisonFieldState::MissingLeft => ['label' => 'Absent chez A', 'color' => 'gray'],
            ClientDuplicateComparisonFieldState::MissingRight => ['label' => 'Absent chez B', 'color' => 'gray'],
            ClientDuplicateComparisonFieldState::BothMissing => ['label' => 'Absent des deux côtés', 'color' => 'gray'],
        };
    }

    /**
     * @return array<int, array{name: string, siret: string, archived: bool, address: string}>
     */
    private function establishmentsPresentation(?Client $client): array
    {
        if (! $client instanceof Client) {
            return [];
        }

        return $client->establishments
            ->map(function (ClientEstablishment $establishment): array {
                $address = $establishment->addresses->first(
                    static fn (ClientAddress $address): bool => $address->typeAssignments->contains(
                        static fn (ClientAddressTypeAssignment $assignment): bool => $assignment->is_primary,
                    ),
                ) ?? $establishment->addresses->first();

                return [
                    'name' => $establishment->name ?: 'Établissement sans nom',
                    'siret' => $establishment->siret ?: '—',
                    'archived' => $establishment->archived_at !== null,
                    'address' => $address instanceof ClientAddress ? $this->formatAddress($address) : '—',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{label: string, types: string, address: string, owner: string, archived: bool}>
     */
    private function addressesPresentation(?Client $client): array
    {
        if (! $client instanceof Client) {
            return [];
        }

        return $client->allAddresses
            ->map(function (ClientAddress $address): array {
                return [
                    'label' => $address->label ?: 'Adresse',
                    'types' => $this->addressTypes($address),
                    'address' => $this->formatAddress($address),
                    'owner' => $address->establishment?->name ?: 'Client',
                    'archived' => $address->archived_at !== null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{name: string, job_title: ?string, owner: string, archived: bool, methods: array<int, array{channel: string, type: ?string, value: string}>}>
     */
    private function contactsPresentation(?Client $client): array
    {
        if (! $client instanceof Client) {
            return [];
        }

        return $client->allContacts
            ->map(function (ClientContact $contact): array {
                $name = trim(sprintf(
                    '%s %s %s',
                    (string) ($contact->title ?? ''),
                    (string) ($contact->first_name ?? ''),
                    (string) ($contact->last_name ?? ''),
                ));

                return [
                    'name' => $name !== '' ? $name : 'Contact sans nom',
                    'job_title' => $contact->job_title,
                    'owner' => $contact->establishment?->name ?: 'Client',
                    'archived' => $contact->archived_at !== null,
                    'methods' => $contact->methods
                        ->map(static fn ($method): array => [
                            'channel' => self::channelLabel((string) $method->channel),
                            'type' => $method->type,
                            'value' => $method->value,
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function comparisonStatePresentation(ClientDuplicateCandidateComparison $comparison): array
    {
        return match ($comparison->state) {
            ClientDuplicateCandidateComparisonState::Comparable => [
                'label' => 'Comparaison possible',
                'color' => 'success',
                'message' => 'Les deux fiches sont comparables. Une revue humaine reste nécessaire ; la fusion se prépare depuis l’onglet Fusion.',
            ],
            ClientDuplicateCandidateComparisonState::NotComparableMerged => [
                'label' => 'Comparaison impossible',
                'color' => 'danger',
                'message' => 'Un client fusionné ne peut plus être comparé normalement. La comparaison n’est plus exploitable dans son état actuel.',
            ],
            ClientDuplicateCandidateComparisonState::NotComparableArchived => [
                'label' => 'Comparaison impossible',
                'color' => 'danger',
                'message' => 'La comparaison nécessite le mode archives et une autorisation dédiée.',
            ],
            ClientDuplicateCandidateComparisonState::Unavailable => [
                'label' => 'Comparaison indisponible',
                'color' => 'gray',
                'message' => 'Un client de la paire est introuvable ou inaccessible.',
            ],
        };
    }

    /**
     * @param  list<string>  $contactValues
     * @return array<string, mixed>
     */
    private function reasonsPresentation(
        ClientDuplicateCandidateReasons $reasons,
        bool $canViewContacts,
        array $contactValues,
    ): array {
        $fusionability = $reasons->fusionability;

        if (! $reasons->isAvailable()) {
            return [
                'available' => false,
                'state' => $reasons->state->value,
                'message' => match ($reasons->state) {
                    ClientDuplicateCandidateReasonsState::Unavailable => 'L’historique de détection est indisponible pour ce candidat.',
                    ClientDuplicateCandidateReasonsState::UnsupportedVersion => 'Le format de l’historique de détection n’est pas pris en charge.',
                    ClientDuplicateCandidateReasonsState::Invalid => 'Les données historiques de détection sont invalides.',
                    ClientDuplicateCandidateReasonsState::Available => null,
                },
                'fusionability' => 'Indisponible',
                'fusionability_color' => 'gray',
                'blocking_reasons' => [],
                'explanations' => [],
                'retained_signals' => [],
                'ignored_signals' => [],
                'contributions' => [],
                'incompatibilities' => [],
            ];
        }

        $retainedSignals = $this->filterContactSignals($reasons->retainedSignals, $canViewContacts);
        $ignoredSignals = $this->filterContactSignals($reasons->ignoredSignals, $canViewContacts);
        $ignoredContactSignalsWereRemoved = count($ignoredSignals) !== count($reasons->ignoredSignals);

        return [
            'available' => true,
            'state' => ClientDuplicateCandidateReasonsState::Available->value,
            'message' => null,
            'fusionability' => $this->fusionabilityLabel($fusionability?->value),
            'fusionability_color' => $this->fusionabilityColor($fusionability?->value),
            'blocking_reasons' => $this->redactStringList($reasons->blockingReasons, $contactValues),
            'explanations' => $this->redactStringList(
                $this->filterContactExplanations(
                    $reasons->explanations,
                    $canViewContacts,
                    $ignoredContactSignalsWereRemoved,
                    $contactValues,
                ),
                $contactValues,
            ),
            'retained_signals' => $this->signalsPresentation($retainedSignals, $contactValues),
            'ignored_signals' => $this->signalsPresentation($ignoredSignals, $contactValues),
            'contributions' => $this->contributionsPresentation(
                $this->filterContactContributions($reasons->contributions, $canViewContacts),
                $contactValues,
            ),
            'incompatibilities' => $this->incompatibilitiesPresentation(
                $reasons->incompatibilities,
                $contactValues,
            ),
        ];
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     * @return list<ClientDuplicateSignal>
     */
    private function filterContactSignals(array $signals, bool $canViewContacts): array
    {
        if ($canViewContacts) {
            return $signals;
        }

        return array_values(array_filter(
            $signals,
            fn (ClientDuplicateSignal $signal): bool => ! $this->isContactSignal($signal),
        ));
    }

    private function isContactSignal(ClientDuplicateSignal $signal): bool
    {
        return in_array(
            $signal->category,
            [ClientDuplicateSignalCategory::Email, ClientDuplicateSignalCategory::Phone],
            true,
        ) || preg_match('/^(email|phone)\./i', $signal->code) === 1;
    }

    /**
     * @return list<string>
     */
    private function contactSignalValues(ClientDuplicateCandidateReasons $reasons): array
    {
        $values = [];

        foreach ([...$reasons->retainedSignals, ...$reasons->ignoredSignals] as $signal) {
            if (! $this->isContactSignal($signal)) {
                continue;
            }

            foreach ($signal->values as $value) {
                foreach ([
                    $value->leftOriginal,
                    $value->leftNormalized,
                    $value->rightOriginal,
                    $value->rightNormalized,
                ] as $contactValue) {
                    if (is_string($contactValue) && mb_strlen(trim($contactValue)) >= 4) {
                        $values[mb_strtolower(trim($contactValue))] = true;
                    }
                }
            }
        }

        return array_keys($values);
    }

    /**
     * @return list<string>
     */
    private function contactValuesForRedaction(ClientDuplicateCandidateComparison $comparison): array
    {
        $values = $this->contactSignalValues($comparison->reasons);

        foreach ([$comparison->firstProfile, $comparison->secondProfile] as $profile) {
            if (! $profile instanceof ClientComparisonProfile) {
                continue;
            }

            foreach ($profile->contacts as $contact) {
                foreach ($contact->methods as $method) {
                    if (! in_array(mb_strtolower($method->channel), ['email', 'phone'], true)) {
                        continue;
                    }

                    foreach ([$method->value, $method->normalizedValue] as $value) {
                        if (is_string($value) && mb_strlen(trim($value)) >= 4) {
                            $values[] = trim($value);
                        }
                    }
                }
            }
        }

        $values = array_values(array_filter(
            array_unique($values),
            static fn (string $value): bool => mb_strlen($value) >= 4,
        ));

        usort($values, static fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

        return $values;
    }

    /**
     * @param  list<string>  $contactValues
     */
    private function redactText(string $text, array $contactValues): string
    {
        if ($contactValues === []) {
            return $text;
        }

        return str_ireplace($contactValues, '[information masquée]', $text);
    }

    /**
     * @param  list<string>  $contactValues
     */
    private function redactNullableText(?string $text, array $contactValues): ?string
    {
        return $text === null ? null : $this->redactText($text, $contactValues);
    }

    /**
     * @param  list<string>  $strings
     * @param  list<string>  $contactValues
     * @return list<string>
     */
    private function redactStringList(array $strings, array $contactValues): array
    {
        return array_map(
            fn (string $value): string => $this->redactText($value, $contactValues),
            $strings,
        );
    }

    /**
     * @param  list<ClientDuplicateScoreContribution>  $contributions
     * @return list<ClientDuplicateScoreContribution>
     */
    private function filterContactContributions(array $contributions, bool $canViewContacts): array
    {
        if ($canViewContacts) {
            return $contributions;
        }

        $filtered = [];

        foreach ($contributions as $contribution) {
            if (in_array(
                $contribution->family,
                [ClientDuplicateScoreFamily::Email, ClientDuplicateScoreFamily::Phone],
                true,
            )) {
                continue;
            }

            $includedCodes = $this->filterContactSignalCodes($contribution->includedSignalCodes);
            $ignoredCodes = $this->filterContactSignalCodes($contribution->ignoredSignalCodes);

            if ($includedCodes === $contribution->includedSignalCodes && $ignoredCodes === $contribution->ignoredSignalCodes) {
                $filtered[] = $contribution;

                continue;
            }

            $filtered[] = new ClientDuplicateScoreContribution(
                family: $contribution->family,
                rawScore: $contribution->rawScore,
                score: $contribution->score,
                cap: $contribution->cap,
                includedSignalCodes: $includedCodes,
                ignoredSignalCodes: $ignoredCodes,
                explanation: $contribution->explanation,
            );
        }

        return $filtered;
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function filterContactSignalCodes(array $codes): array
    {
        return array_values(array_filter(
            $codes,
            static fn (string $code): bool => preg_match('/^(email|phone)\./i', $code) !== 1,
        ));
    }

    /**
     * @param  list<string>  $explanations
     * @param  list<string>  $contactValues
     * @return list<string>
     */
    private function filterContactExplanations(
        array $explanations,
        bool $canViewContacts,
        bool $ignoredContactSignalsWereRemoved,
        array $contactValues,
    ): array {
        if ($canViewContacts) {
            return $explanations;
        }

        $contactPrefixes = [
            mb_strtolower(ClientDuplicateScoreFamily::Email->label().' :'),
            mb_strtolower(ClientDuplicateScoreFamily::Phone->label().' :'),
        ];

        $filtered = [];

        foreach ($explanations as $explanation) {
            $normalized = mb_strtolower($explanation);
            $mustHide = false;

            if (str_starts_with($normalized, 'score de ressemblance')) {
                $mustHide = true;
            }

            foreach ($contactPrefixes as $prefix) {
                if (str_starts_with($normalized, $prefix)) {
                    $mustHide = true;

                    break;
                }
            }

            if (! $mustHide && preg_match('/(^|\s)(email|phone)\./i', $explanation) === 1) {
                $mustHide = true;
            }

            if (
                ! $mustHide
                && $ignoredContactSignalsWereRemoved
                && str_contains($normalized, 'signal(aux) ignoré(s)')
            ) {
                $mustHide = true;
            }

            if (! $mustHide) {
                foreach ($contactValues as $contactValue) {
                    if (str_contains($normalized, $contactValue)) {
                        $mustHide = true;

                        break;
                    }
                }
            }

            if (! $mustHide) {
                $filtered[] = $explanation;
            }
        }

        return $filtered;
    }

    /**
     * @param  list<ClientDuplicateSignal>  $signals
     * @param  list<string>  $contactValues
     * @return list<array<string, mixed>>
     */
    private function signalsPresentation(array $signals, array $contactValues): array
    {
        return array_map(fn (ClientDuplicateSignal $signal): array => [
            'code' => $signal->code,
            'description' => $this->redactText($signal->description, $contactValues),
            'category' => self::categoryLabel($signal->category),
            'strength' => self::strengthLabel($signal->strength),
            'values' => $this->comparedValuesPresentation($signal->values, $contactValues),
        ], $signals);
    }

    /**
     * @param  list<ClientDuplicateScoreContribution>  $contributions
     * @param  list<string>  $contactValues
     * @return list<array<string, mixed>>
     */
    private function contributionsPresentation(array $contributions, array $contactValues): array
    {
        return array_map(fn (ClientDuplicateScoreContribution $contribution): array => [
            'family' => $contribution->family->label(),
            'explanation' => $this->redactText($contribution->explanation, $contactValues),
            'score' => $contribution->score,
            'raw_score' => $contribution->rawScore,
            'cap' => $contribution->cap,
            'included' => $contribution->includedSignalCodes,
            'ignored' => $contribution->ignoredSignalCodes,
        ], $contributions);
    }

    /**
     * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
     * @param  list<string>  $contactValues
     * @return list<array<string, mixed>>
     */
    private function incompatibilitiesPresentation(array $incompatibilities, array $contactValues): array
    {
        return array_map(fn (ClientDuplicateIncompatibility $incompatibility): array => [
            'code' => $incompatibility->code,
            'description' => $this->redactText($incompatibility->description, $contactValues),
            'values' => $this->comparedValuesPresentation($incompatibility->values, $contactValues),
        ], $incompatibilities);
    }

    /**
     * @param  list<ClientDuplicateComparedValue>  $values
     * @param  list<string>  $contactValues
     * @return list<array{field: string, left: string, right: string}>
     */
    private function comparedValuesPresentation(array $values, array $contactValues): array
    {
        return array_map(fn (ClientDuplicateComparedValue $value): array => [
            'field' => self::fieldLabel((string) $value->field),
            'left' => $this->redactNullableText($value->leftOriginal, $contactValues) ?? '—',
            'right' => $this->redactNullableText($value->rightOriginal, $contactValues) ?? '—',
        ], $values);
    }

    private function addressTypes(ClientAddress $address): string
    {
        $types = $address->typeAssignments
            ->map(static fn (ClientAddressTypeAssignment $assignment): string => trim(
                (string) $assignment->addressType->name
                .($assignment->is_primary ? ' (principale)' : ''),
            ))
            ->filter()
            ->implode(', ');

        return $types !== '' ? $types : '—';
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

    private function formatScore(?string $score): string
    {
        if ($score === null || ! is_numeric($score)) {
            return '—';
        }

        return number_format((float) $score, 2, ',', ' ').' / 100';
    }

    private function levelColor(?ClientDuplicateLevel $level): string
    {
        return match ($level) {
            ClientDuplicateLevel::Certain => 'danger',
            ClientDuplicateLevel::Probable => 'warning',
            ClientDuplicateLevel::Possible => 'info',
            ClientDuplicateLevel::Weak => 'gray',
            default => 'gray',
        };
    }

    private function statusLabel(?ClientDuplicateCandidateStatus $status): string
    {
        return match ($status) {
            ClientDuplicateCandidateStatus::Open => 'Ouvert',
            ClientDuplicateCandidateStatus::Dismissed => 'Rejeté',
            default => 'Inconnu',
        };
    }

    private function statusColor(?ClientDuplicateCandidateStatus $status): string
    {
        return match ($status) {
            ClientDuplicateCandidateStatus::Open => 'success',
            ClientDuplicateCandidateStatus::Dismissed => 'gray',
            default => 'gray',
        };
    }

    private function fusionabilityLabel(?string $value): string
    {
        return match (ClientDuplicateFusionability::tryFrom((string) $value)) {
            ClientDuplicateFusionability::EligibleForReview => 'Éligible à l’examen',
            ClientDuplicateFusionability::Blocked => 'Bloqué',
            ClientDuplicateFusionability::NotEvaluated => 'Non évaluée',
            default => 'Indisponible',
        };
    }

    private function fusionabilityColor(?string $value): string
    {
        return match (ClientDuplicateFusionability::tryFrom((string) $value)) {
            ClientDuplicateFusionability::EligibleForReview => 'success',
            ClientDuplicateFusionability::Blocked => 'danger',
            ClientDuplicateFusionability::NotEvaluated => 'gray',
            default => 'gray',
        };
    }

    private static function categoryLabel(ClientDuplicateSignalCategory $category): string
    {
        return match ($category) {
            ClientDuplicateSignalCategory::LegalIdentifier => 'Identifiants légaux',
            ClientDuplicateSignalCategory::CompanyName => 'Nom de société',
            ClientDuplicateSignalCategory::TradeName => 'Nom commercial',
            ClientDuplicateSignalCategory::PersonIdentity => 'Identité du particulier',
            ClientDuplicateSignalCategory::Establishment => 'Établissement',
            ClientDuplicateSignalCategory::Address => 'Adresse',
            ClientDuplicateSignalCategory::Email => 'E-mail',
            ClientDuplicateSignalCategory::Phone => 'Téléphone',
            ClientDuplicateSignalCategory::Website => 'Site internet',
        };
    }

    private static function strengthLabel(ClientDuplicateSignalStrength $strength): string
    {
        return match ($strength) {
            ClientDuplicateSignalStrength::Strong => 'Forte',
            ClientDuplicateSignalStrength::Moderate => 'Modérée',
            ClientDuplicateSignalStrength::Weak => 'Faible',
        };
    }

    private static function channelLabel(string $channel): string
    {
        return match (mb_strtolower($channel)) {
            'email' => 'E-mail',
            'phone' => 'Téléphone',
            default => ucfirst($channel),
        };
    }

    private static function fieldLabel(string $field): string
    {
        return match ($field) {
            'client_type' => 'Type de client',
            'legal_name' => 'Raison sociale',
            'legal_name_without_legal_form' => 'Dénomination sans forme juridique',
            'trade_name' => 'Nom commercial',
            'legal_form' => 'Forme juridique',
            'siren' => 'SIREN',
            'vat_number' => 'N° de TVA',
            'website' => 'Site internet',
            'first_name' => 'Prénom',
            'last_name' => 'Nom',
            'full_name' => 'Identité complète',
            'siret' => 'SIRET',
            'line_1' => 'Adresse',
            'postal_code' => 'Code postal',
            'city' => 'Ville',
            'country' => 'Pays',
            'value' => 'Valeur',
            default => ucfirst(str_replace('_', ' ', $field)),
        };
    }

    private function dash(mixed $value): string
    {
        return is_string($value) && trim($value) !== '' ? $value : '—';
    }

    protected function dismissCandidateAction(): Action
    {
        return Action::make('dismissCandidate')
            ->label('Rejeter cette proposition')
            ->icon('heroicon-o-x-mark')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Rejeter cette proposition de doublon ?')
            ->modalDescription('Le rejet ne fusionne pas les clients. Les deux fiches restent inchangées ; seule la proposition est conservée avec le statut « rejeté ».')
            ->modalSubmitActionLabel('Rejeter')
            ->visible(fn (): bool => $this->canDismissCandidate())
            ->action(function (): void {
                $this->authorizeAccess();

                $candidate = ClientDuplicateCandidate::query()->find($this->candidateId);

                if (! $candidate instanceof ClientDuplicateCandidate) {
                    Notification::make()
                        ->danger()
                        ->title('Proposition introuvable')
                        ->send();

                    return;
                }

                try {
                    $dismissed = app(DismissClientDuplicateCandidate::class)->handle($this->actor(), $candidate);
                } catch (AuthorizationException|ValidationException|UnexpectedValueException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Rejet impossible')
                        ->body($exception->getMessage())
                        ->send();

                    return;
                }

                if (! $dismissed) {
                    Notification::make()
                        ->warning()
                        ->title('Proposition déjà rejetée')
                        ->body('Cette proposition a déjà été rejetée.')
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Proposition rejetée')
                    ->send();
            });
    }

    private function canDismissCandidate(): bool
    {
        $actor = Auth::user();

        if (! $actor instanceof User || ! $actor->can('clients.doublons.dismiss')) {
            return false;
        }

        $candidate = ClientDuplicateCandidate::query()->find($this->candidateId);

        return $candidate instanceof ClientDuplicateCandidate
            && $candidate->getRawOriginal('status') === ClientDuplicateCandidateStatus::Open->value;
    }

    /**
     * A merge is only offered for an open, comparable pair of active clients.
     *
     * @param  Collection<int, Client>  $clients
     */
    private function canMerge(
        ClientDuplicateCandidateComparison $comparison,
        Collection $clients,
        int $firstId,
        int $secondId,
    ): bool {
        $actor = Auth::user();

        if (! $actor instanceof User
            || ! $actor->can('clients.clients.merge')
            || ! $actor->can('clients.clients.view')) {
            return false;
        }

        if ($comparison->status !== ClientDuplicateCandidateStatus::Open
            || ! $comparison->isComparable()
            || $firstId === $secondId
            || $clients->count() !== 2) {
            return false;
        }

        foreach ($clients as $client) {
            if ($client->archived_at !== null
                || $client->merged_into_client_id !== null
                || $client->merged_at !== null) {
                return false;
            }
        }

        return true;
    }

    private function actor(): User
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function authorizeAccess(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    private function canViewArchives(): bool
    {
        return Auth::user()?->can('clients.archives.view') ?? false;
    }

    private function canViewContacts(): bool
    {
        return Auth::user()?->can('clients.contacts.view') ?? false;
    }

    private static function normalizeTab(string $tab): string
    {
        return in_array($tab, ['synthese', 'comparaison', 'raisons', 'fusion'], true)
            ? $tab
            : 'synthese';
    }

    private static function normalizePreservedSide(string $side): string
    {
        return in_array($side, ['left', 'right'], true) ? $side : 'left';
    }
}
