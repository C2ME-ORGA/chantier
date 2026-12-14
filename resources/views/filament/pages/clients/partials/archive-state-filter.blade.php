@props([
    'state',
    'property',
    'canViewArchives' => false,
])

<div class="flex flex-wrap items-center gap-2">
    <label for="{{ $property }}" class="text-sm font-medium text-c2me-text-muted">
        Afficher
    </label>

    <select
        id="{{ $property }}"
        wire:model.live="{{ $property }}"
        class="rounded-c2me-md border border-c2me-border-strong bg-c2me-surface px-3 py-2 text-sm text-c2me-text shadow-c2me-xs focus:border-c2me-focus focus:ring-2 focus:ring-c2me-focus focus:outline-none dark:bg-c2me-surface-subtle dark:text-c2me-text"
    >
        <option value="active" @selected($state === 'active')>Actifs</option>
        @if ($canViewArchives)
            <option value="archived" @selected($state === 'archived')>Archivés</option>
            <option value="all" @selected($state === 'all')>Tous</option>
        @endif
    </select>
</div>
