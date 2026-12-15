@props([
    'title',
    'subtitle' => null,
    'reference' => null,
])

<header
    {{ $attributes->class([
        'c2me-page-header flex flex-col gap-4 border-b border-c2me-border pb-6 sm:flex-row sm:items-start sm:justify-between',
    ]) }}
>
    <div class="min-w-0 space-y-2">
        @if (filled($reference))
            <p class="text-xs font-semibold tracking-[0.12em] text-c2me-text-subtle uppercase">
                {{ $reference }}
            </p>
        @endif

        <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-2xl font-semibold tracking-tight break-words text-c2me-text sm:text-3xl">
                {{ $title }}
            </h1>

            @isset($badges)
                @if ($badges->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-2">
                        {{ $badges }}
                    </div>
                @endif
            @endisset
        </div>

        @if (filled($subtitle))
            <p class="max-w-3xl text-sm leading-6 text-c2me-text-muted">
                {{ $subtitle }}
            </p>
        @endif

        @if ($slot->isNotEmpty())
            <div class="text-sm leading-6 text-c2me-text-muted">
                {{ $slot }}
            </div>
        @endif
    </div>

    @isset($actions)
        @if ($actions->isNotEmpty())
            <div class="flex shrink-0 flex-wrap items-center gap-2 sm:justify-end">
                {{ $actions }}
            </div>
        @endif
    @endisset
</header>
