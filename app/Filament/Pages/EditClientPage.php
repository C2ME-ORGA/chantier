<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\UpdateClient;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Services\ClientCustomFieldFormData;
use App\Filament\Pages\Clients\ClientFormErrors;
use App\Filament\Pages\Clients\ClientFormSchema;
use App\Filament\Pages\Clients\Concerns\ManagesInseeCompanyLookup;
use App\Models\User;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use LogicException;

class EditClientPage extends Page
{
    use ManagesInseeCompanyLookup;

    protected string $view = 'filament.pages.clients.edit';

    protected static ?string $slug = 'clients/{client}/modifier';

    protected static bool $shouldRegisterNavigation = false;

    public Client $record;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->can('clients.clients.update') ?? false;
    }

    public function mount(int|string $client): void
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.update'), 403);

        $this->record = Client::query()
            ->with(['companyDetails', 'individualDetails'])
            ->findOrFail($client);

        $company = $this->record->companyDetails;
        $individual = $this->record->individualDetails;

        $this->clientForm()->fill([
            'type' => $this->record->type,
            'legal_name' => $company?->legal_name,
            'trade_name' => $company?->trade_name,
            'siren' => $company?->siren,
            'vat_number' => $company?->vat_number,
            'legal_form' => $company?->legal_form,
            'share_capital' => $company?->share_capital,
            'ape_code' => $company?->ape_code,
            'incorporation_date' => $company?->incorporation_date?->format('Y-m-d'),
            'website' => $company?->website,
            'title' => $individual?->title,
            'first_name' => $individual?->first_name,
            'last_name' => $individual?->last_name,
            'custom_fields' => $actor->can('clients.champs_personnalises.update')
                ? app(ClientCustomFieldFormData::class)->forClient($this->record)
                : [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components(ClientFormSchema::components(isset($this->record) ? $this->record->reference : null));
    }

    public function getTitle(): string
    {
        return 'Modifier le client';
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.clients.partials.form-header', [
            'reference' => 'Référentiel clients · '.$this->record->reference,
            'title' => $this->getTitle(),
            'subtitle' => 'Mettez à jour les informations de la fiche client. Les modifications enregistrées restent tracées dans l’historique.',
        ]);
    }

    public function save(): RedirectResponse
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.update'), 403);

        $data = $this->clientForm()->getState();

        try {
            $client = app(UpdateClient::class)->handle($actor, $this->record, $data);
        } catch (ValidationException $exception) {
            ClientFormErrors::rethrow($exception, 'data', [
                'client_id' => 'type',
            ]);
        }

        return redirect()->to(ViewClientPage::getUrl(['client' => $client->getKey()]));
    }

    protected function authorizeInseeLookup(): void
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.update'), 403);

        $activeClient = Client::query()
            ->whereKey($this->record->getKey())
            ->whereNull('merged_into_client_id')
            ->whereNull('merged_at')
            ->first();

        abort_unless($activeClient instanceof Client, 404);
    }

    protected function inseeLookupPermission(): string
    {
        return 'clients.clients.update';
    }

    private function clientForm(): Schema
    {
        $form = $this->getSchema('form');

        if (! $form instanceof Schema) {
            throw new LogicException('Le formulaire de modification du client est introuvable.');
        }

        return $form;
    }
}
