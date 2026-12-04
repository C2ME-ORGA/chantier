<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Actions\CreateClient;
use App\Filament\Pages\Clients\ClientFormErrors;
use App\Filament\Pages\Clients\ClientFormSchema;
use App\Models\User;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use LogicException;

class CreateClientPage extends Page
{
    protected string $view = 'filament.pages.clients.create';

    protected static ?string $slug = 'clients/creer';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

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

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components(ClientFormSchema::components());
    }

    public function getTitle(): string
    {
        return 'Nouveau client';
    }

    public function create(): RedirectResponse
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $actor->can('clients.clients.create'), 403);

        $data = $this->clientForm()->getState();

        try {
            $client = app(CreateClient::class)->handle($actor, $data);
        } catch (ValidationException $exception) {
            ClientFormErrors::rethrow($exception, 'data', [
                'client_id' => 'type',
            ]);
        }

        return redirect()->to(ViewClientPage::getUrl(['client' => $client->getKey()]));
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
