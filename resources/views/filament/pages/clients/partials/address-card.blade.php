@props([
    'address',
    'showEstablishment' => false,
])

@php
    $addressLines = \App\Filament\Pages\Clients\ClientDossierPresenter::addressLines($address);
    $establishment = $showEstablishment ? $address->establishment : null;
    $heading = $showEstablishment
        ? ($establishment?->name ?: 'Établissement')
        : ($address->label ?: 'Adresse');
@endphp

<article
    wire:key="client-address-{{ $address->getKey() }}"
    class="rounded-c2me-lg border border-c2me-border bg-c2me-surface p-4 shadow-c2me-xs sm:p-5"
>
    <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
        <div class="min-w-0 space-y-3">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-base font-semibold break-words text-c2me-text">
                    {{ $heading }}
                </h3>

                @if ($showEstablishment && $establishment?->archived_at !== null)
                    <x-c2me.status-badge label="Établissement archivé" color="warning" />
                @endif

                @if ($address->archived_at !== null)
                    <x-c2me.status-badge label="Archivé" color="warning" />
                @endif
            </div>

            <div class="space-y-0.5 text-sm leading-6 text-c2me-text">
                @forelse ($addressLines as $line)
                    <div class="break-words">{{ $line }}</div>
                @empty
                    <p class="text-c2me-text-muted">Adresse non renseignée.</p>
                @endforelse
            </div>

            @if ($address->types->isNotEmpty())
                <div class="flex flex-wrap items-center gap-2">
                    @foreach ($address->types as $type)
                        <x-c2me.status-badge
                            :label="$type->name.($type->pivot->is_primary ? ' · Principale' : '')"
                            :color="$type->pivot->is_primary ? 'success' : 'neutral'"
                        />
                    @endforeach
                </div>
            @endif

            @if ($address->archived_at !== null)
                <p class="text-xs text-c2me-text-subtle">
                    Archivé le {{ $address->archived_at->format('d/m/Y H:i') }}
                </p>
            @endif
        </div>

        <x-c2me.action-group align="end" class="shrink-0">
            @if ($this->canEditAddress($address))
                <x-filament::button
                    size="sm"
                    color="gray"
                    outlined
                    icon="heroicon-o-pencil-square"
                    wire:click="mountAction('editAddress', { address: {{ $address->getKey() }} })"
                >
                    Modifier
                </x-filament::button>
            @endif

            @if ($this->canArchiveAddress($address))
                <x-filament::button
                    size="sm"
                    color="danger"
                    outlined
                    icon="heroicon-o-archive-box"
                    wire:click="mountAction('archiveAddress', { address: {{ $address->getKey() }} })"
                >
                    Archiver
                </x-filament::button>
            @endif

            @if ($this->canRestoreAddress($address))
                <x-filament::button
                    size="sm"
                    color="success"
                    outlined
                    icon="heroicon-o-arrow-uturn-left"
                    wire:click="mountAction('restoreAddress', { address: {{ $address->getKey() }} })"
                >
                    Restaurer
                </x-filament::button>
            @endif
        </x-c2me.action-group>
    </div>
</article>
