@props([
    'title' => null,
    'description' => null,
    'icon' => null,
])

@php
    $hasHeader = filled($title) || filled($description) || filled($icon) || (isset($actions) && $actions->isNotEmpty());
@endphp

<section
    {{ $attributes->class([
        'c2me-info-card overflow-hidden rounded-c2me-lg border border-c2me-border bg-c2me-surface shadow-c2me-xs',
    ]) }}
>
    @if ($hasHeader)
        <header class="flex flex-wrap items-start justify-between gap-3 border-b border-c2me-border px-5 py-4 sm:px-6">
            <div class="flex min-w-0 items-start gap-3">
                @if (filled($icon))
                    <span class="mt-0.5 inline-flex shrink-0 items-center justify-center rounded-c2me-md bg-c2me-50 p-2 text-c2me-700 dark:bg-c2me-900 dark:text-c2me-200">
                        <x-filament::icon :icon="$icon" class="h-5 w-5" />
                    </span>
                @endif

                <div class="min-w-0">
                    @if (filled($title))
                        <h2 class="text-base leading-6 font-semibold break-words text-c2me-text">
                            {{ $title }}
                        </h2>
                    @endif

                    @if (filled($description))
                        <p class="mt-1 max-w-2xl text-sm leading-6 text-c2me-text-muted">
                            {{ $description }}
                        </p>
                    @endif
                </div>
            </div>

            @isset($actions)
                @if ($actions->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-2">
                        {{ $actions }}
                    </div>
                @endif
            @endisset
        </header>
    @endif

    <div class="px-5 py-5 text-sm leading-6 text-c2me-text-muted sm:px-6">
        {{ $slot }}
    </div>
</section>
