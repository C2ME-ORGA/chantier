<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Models\Client;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

class ViewClientPage extends Page
{
    protected string $view = 'filament.pages.clients.view';

    protected static ?string $slug = 'clients/{client}/consultation';

    protected static bool $shouldRegisterNavigation = false;

    public Client $record;

    public function mount(int|string $client): void
    {
        abort_unless(Auth::user()->can('clients.clients.view'), 403);

        $canViewContacts = Auth::user()->can('clients.contacts.view');

        $relations = [
            'companyDetails',
            'individualDetails',
            'establishments.addresses.types',
            'addresses.types',
            'notes.user',
        ];

        if ($canViewContacts) {
            $relations = array_merge($relations, [
                'allContacts.methods',
                'allContacts.functions',
                'allContacts.establishment',
            ]);
        }

        $this->record = Client::query()->with($relations)->findOrFail($client);
    }

    public function getTitle(): string
    {
        return $this->record->type === 'company'
            ? ($this->record->companyDetails?->legal_name ?: $this->record->companyDetails?->trade_name ?: $this->record->reference)
            : trim(($this->record->individualDetails->first_name ?? '').' '.($this->record->individualDetails->last_name ?? ''));
    }

    public function getViewData(): array
    {
        return [
            'client' => $this->record,
            'canViewContacts' => Auth::user()->can('clients.contacts.view'),
            'activeTab' => request()->query('tab', 'general'),
        ];
    }
}
