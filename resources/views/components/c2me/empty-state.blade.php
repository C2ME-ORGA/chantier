@props([
    'icon' => 'heroicon-o-inbox',
    'title',
    'description' => null,
])

<div
    {{ $attributes->class([
        'c2me-empty-state flex flex-col items-center justify-center rounded-c2me-lg border border-dashed border-c2me-border-strong bg-c2me-surface-muted px-6 py-10 text-center',
    ]) }}
>
    <span class="inline-flex items-center justify-center rounded-full bg-c2me-50 p-3 text-c2me-700 dark:bg-c2me-900 dark:text-c2me-200">
        <x-filament::icon :icon="$icon" class="h-6 w-6" />
    </span>

    <h3 class="mt-4 text-base font-semibold break-words text-c2me-text">
        {{ $title }}
    </h3>

    @if (filled($description))
        <p class="mt-1 max-w-md text-sm leading-6 text-c2me-text-muted">
            {{ $description }}
        </p>
    @endif

    @isset($action)
        @if ($action->isNotEmpty())
            <div class="mt-5 flex flex-wrap items-center justify-center gap-2">
                {{ $action }}
            </div>
        @endif
    @endisset
</div>
