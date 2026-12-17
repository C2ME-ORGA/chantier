<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\CreateClient;
use App\Domains\Clients\Actions\SuggestClientAttachmentCandidates;
use App\Domains\Clients\Data\ClientAttachmentSuggestion;
use App\Domains\Clients\Models\Client;
use App\Filament\Pages\Clients\ClientFormErrors;
use App\Filament\Pages\Clients\ClientFormSchema;
use App\Filament\Pages\Clients\Concerns\ManagesInseeCompanyLookup;
use App\Models\User;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class CreateClientPage extends Page
{
    use ManagesInseeCompanyLookup;

    protected string $view = 'filament.pages.clients.create';

    protected static ?string $slug = 'clients/creer';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<int, array<string, mixed>> */
    public array $attachmentSuggestions = [];

    public bool $showAttachmentSuggestions = false;

    public ?string $confirmedAttachmentFingerprint = null;

    public static function canAccess(): bool
    {
        return Auth::user()?->can('clients.clients.create') ?? false;
    }

    public function mount(): void
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.create'), 403);

        $this->clientForm()->fill([
            'type' => 'company',
        ]);
    }

    public function hydrate(): void
    {
        if ($this->canViewDuplicateScoring()) {
            return;
        }

        $this->attachmentSuggestions = array_map(
            static function (array $suggestion): array {
                unset($suggestion['score'], $suggestion['level']);

                return $suggestion;
            },
            $this->attachmentSuggestions,
        );
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components(ClientFormSchema::components(liveCompanySearch: true));
    }

    public function getTitle(): string
    {
        return 'Nouveau client';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.clients.partials.form-header', [
            'reference' => 'Référentiel clients',
            'title' => $this->getTitle(),
            'subtitle' => 'Créez une nouvelle fiche client en renseignant son identification et ses informations. Les champs obligatoires sont signalés dans le formulaire.',
        ]);
    }

    public function create(): ?RedirectResponse
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.create'), 403);

        $data = $this->clientForm()->getState();

        if (! $this->canLookupExistingClients() || ($data['type'] ?? null) !== 'company') {
            return $this->createClient($actor, $data);
        }

        $fingerprint = $this->attachmentFingerprint($data);

        if ($this->confirmedAttachmentFingerprint !== null
            && hash_equals($this->confirmedAttachmentFingerprint, $fingerprint)) {
            return $this->createClient($actor, $data);
        }

        $suggestions = $this->suggestionsFor($actor, $data);

        if ($suggestions === []) {
            $this->resetAttachmentSuggestionState();

            return $this->createClient($actor, $data);
        }

        $this->attachmentSuggestions = array_map(
            fn (ClientAttachmentSuggestion $suggestion): array => $this->mapSuggestion($suggestion),
            $suggestions,
        );
        $this->showAttachmentSuggestions = true;

        return null;
    }

    public function searchAttachmentSuggestions(): void
    {
        $actor = Auth::user();

        if (! $actor instanceof User
            || ! $actor->can('clients.clients.create')
            || ! $this->canLookupExistingClients()) {
            $this->resetAttachmentSuggestionState();

            return;
        }

        $data = is_array($this->data) ? $this->data : [];

        if (($data['type'] ?? null) !== 'company' || ! $this->hasCompanyDraftData($data)) {
            $this->resetAttachmentSuggestionState();

            return;
        }

        $suggestions = $this->suggestionsFor($actor, $data);

        $this->confirmedAttachmentFingerprint = null;
        $this->attachmentSuggestions = array_map(
            fn (ClientAttachmentSuggestion $suggestion): array => $this->mapSuggestion($suggestion),
            $suggestions,
        );
        $this->showAttachmentSuggestions = $this->attachmentSuggestions !== [];
    }

    public function createDespiteSuggestions(): ?RedirectResponse
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.create'), 403);

        $this->confirmedAttachmentFingerprint = $this->attachmentFingerprint(is_array($this->data) ? $this->data : []);
        $this->resetAttachmentSuggestionState(keepConfirmed: true);

        return $this->create();
    }

    public function useExistingClient(int $clientId): RedirectResponse
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.view'), 403);

        $suggestedClientIds = array_map(
            static fn (array $suggestion): int => (int) ($suggestion['client_id'] ?? 0),
            $this->attachmentSuggestions,
        );

        abort_unless(in_array($clientId, $suggestedClientIds, true), 403);

        $client = Client::query()
            ->whereKey($clientId)
            ->whereNull('merged_into_client_id')
            ->whereNull('merged_at')
            ->first();

        abort_unless($client instanceof Client, 404);

        return redirect()->to(ViewClientPage::getUrl(['client' => $client->getKey()]));
    }

    public function dismissAttachmentSuggestions(): void
    {
        $this->resetAttachmentSuggestionState();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createClient(User $actor, array $data): RedirectResponse
    {
        try {
            $client = app(CreateClient::class)->handle($actor, $data);
        } catch (ValidationException $exception) {
            ClientFormErrors::rethrow($exception, 'data', [
                'client_id' => 'type',
            ]);
        }

        return redirect()->to(ViewClientPage::getUrl(['client' => $client->getKey()]));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<ClientAttachmentSuggestion>
     */
    private function suggestionsFor(User $actor, array $data): array
    {
        try {
            return app(SuggestClientAttachmentCandidates::class)->handle($actor, $data);
        } catch (AuthorizationException) {
            return [];
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hasCompanyDraftData(array $data): bool
    {
        foreach (['legal_name', 'trade_name', 'siren', 'vat_number', 'website'] as $field) {
            $value = $data[$field] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapSuggestion(ClientAttachmentSuggestion $suggestion): array
    {
        $mapped = [
            'client_id' => $suggestion->clientId,
            'reference' => $suggestion->reference,
            'display_name' => $suggestion->displayName(),
            'legal_name' => $suggestion->legalName,
            'trade_name' => $suggestion->tradeName,
            'siren' => $suggestion->siren,
            'siret' => $suggestion->siret,
            'address' => $suggestion->address,
            'reasons' => $suggestion->reasons,
            'siren_match' => $suggestion->sirenMatch,
            'incompatible_siren' => $suggestion->hasIncompatibleSiren,
            'url' => ViewClientPage::getUrl(['client' => $suggestion->clientId]),
        ];

        if ($this->canViewDuplicateScoring()) {
            $mapped['score'] = $suggestion->score;
            $mapped['level'] = $suggestion->level->label();
        }

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function attachmentFingerprint(array $data): string
    {
        $values = [];

        foreach (['legal_name', 'trade_name', 'siren', 'vat_number', 'website'] as $field) {
            $value = $data[$field] ?? null;
            $values[$field] = is_scalar($value) ? trim((string) $value) : '';
        }

        return hash('sha256', serialize($values));
    }

    private function canLookupExistingClients(): bool
    {
        return Auth::user()?->can('clients.clients.view') ?? false;
    }

    private function canViewDuplicateScoring(): bool
    {
        return Auth::user()?->can('clients.doublons.view') ?? false;
    }

    private function resetAttachmentSuggestionState(bool $keepConfirmed = false): void
    {
        $this->attachmentSuggestions = [];
        $this->showAttachmentSuggestions = false;

        if (! $keepConfirmed) {
            $this->confirmedAttachmentFingerprint = null;
        }
    }

    protected function authorizeInseeLookup(): void
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.create'), 403);
    }

    protected function inseeLookupPermission(): string
    {
        return 'clients.clients.create';
    }

    private function clientForm(): Schema
    {
        $form = $this->getSchema('form');

        if (! $form instanceof Schema) {
            throw new LogicException('Le formulaire de création du client est introuvable.');
        }

        return $form;
    }
}
