@props([
    'state',
    'property',
    'canViewArchives' => false,
])

<div class="mb-4 flex flex-wrap items-center gap-2">
    <label for="{{ $property }}" class="text-sm font-medium text-gray-700 dark:text-gray-200">
        Afficher
    </label>

    <select
        id="{{ $property }}"
        wire:model.live="{{ $property }}"
        class="rounded-lg border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm dark:border-white/10 dark:bg-gray-900 dark:text-white"
    >
        <option value="active" @selected($state === 'active')>Actifs</option>
        @if ($canViewArchives)
            <option value="archived" @selected($state === 'archived')>Archivés</option>
            <option value="all" @selected($state === 'all')>Tous</option>
        @endif
    </select>
</div>
