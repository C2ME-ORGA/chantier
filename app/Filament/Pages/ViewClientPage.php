<?php

namespace App\Filament\Pages;

use App\Domains\Clients\Models\Client;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

class ViewClientPage extends Page
{
    protected string $view = 'filament.pages.clients.view';

    protected static ?string $slug = 'clients/{record}';

    protected static bool $shouldRegisterNavigation = false;

    public Client $record;

    public function mount(int|string $record): void
    {
        abort_unless(Auth::user()?->can('clients.clients.view'), 403);

        $canViewContacts = Auth::user()?->can('clients.contacts.view') ?? false;

        $relations = [
                'companyDetails',
                'individualDetails',
                'establishments.addresses.types',
                'establishments.contacts.methods',
                'establishments.contacts.functions',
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

        $this->record = Client::query()->with($relations)->findOrFail($record);
    }

    public function getTitle(): string
    {
        return $this->record->type === 'company'
            ? ($this->record->companyDetails?->trade_name ?: $this->record->companyDetails?->legal_name ?: $this->record->reference)
            : trim(($this->record->individualDetails?->first_name ?? '').' '.($this->record->individualDetails?->last_name ?? ''));
    }

    public function getViewData(): array
    {
        return [
            'client' => $this->record,
            'canViewContacts' => Auth::user()?->can('clients.contacts.view') ?? false,
            'activeTab' => request()->query('tab', 'general'),
        ];
    }
}
