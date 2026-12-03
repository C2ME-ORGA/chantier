<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Models\Client;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class ViewClientPage extends Page
{
    protected string $view = 'filament.pages.clients.view';

    protected static ?string $slug = 'clients/{client}/consultation';

    protected static bool $shouldRegisterNavigation = false;

    #[Url(as: 'tab', history: true)]
    public string $activeTab = 'general';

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

        if (! $canViewContacts && $this->activeTab === 'contacts') {
            $this->activeTab = 'general';
        }
    }

    public function getTitle(): string
    {
        if ($this->record->type === 'company') {
            return $this->record->companyDetails?->legal_name
                ?: $this->record->companyDetails?->trade_name
                ?: $this->record->reference;
        }

        $details = $this->record->individualDetails;

        $name = trim(($details?->first_name ?? '').' '.($details?->last_name ?? ''));

        return $name !== '' ? $name : $this->record->reference;
    }

    public function updatedActiveTab(string $tab): void
    {
        $allowedTabs = ['general', 'establishments', 'contacts', 'addresses', 'notes'];

        if (! in_array($tab, $allowedTabs, true)) {
            $this->activeTab = 'general';

            return;
        }

        if ($tab === 'contacts' && ! Auth::user()->can('clients.contacts.view')) {
            $this->activeTab = 'general';
        }
    }

    public function getViewData(): array
    {
        return [
            'client' => $this->record,
            'canViewContacts' => Auth::user()->can('clients.contacts.view'),
            'activeTab' => $this->activeTab,
        ];
    }
}
