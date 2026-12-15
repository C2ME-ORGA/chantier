@props([
    'label',
    'value',
    'icon' => null,
    'description' => null,
    'trend' => null,
    'trendDirection' => 'flat',
    'trendTone' => 'neutral',
    'trendLabel' => null,
    'href' => null,
])

@php
    $baseClasses = 'c2me-metric-card group flex h-full flex-col justify-between gap-4 rounded-c2me-lg border border-c2me-border bg-c2me-surface p-5 shadow-c2me-xs transition duration-150 sm:p-6';
    $interactiveClasses = filled($href)
        ? 'hover:border-c2me-400 hover:shadow-c2me-sm focus-visible:ring-2 focus-visible:ring-c2me-focus focus-visible:ring-offset-2 focus-visible:ring-offset-c2me-surface focus-visible:outline-none'
        : '';
    $classes = $attributes->class([$baseClasses, $interactiveClasses]);

    $resolvedTrendDirection = in_array($trendDirection, ['up', 'down', 'flat'], true)
        ? $trendDirection
        : 'flat';
    $trendIcon = match ($resolvedTrendDirection) {
        'up' => 'heroicon-o-arrow-trending-up',
        'down' => 'heroicon-o-arrow-trending-down',
        default => 'heroicon-o-minus',
    };
    $trendDirectionLabel = match ($resolvedTrendDirection) {
        'up' => 'En hausse',
        'down' => 'En baisse',
        default => 'Stable',
    };
    $trendToneClasses = match ($trendTone) {
        'positive' => 'text-emerald-700 dark:text-emerald-300',
        'negative' => 'text-rose-700 dark:text-rose-300',
        default => 'text-c2me-text-muted',
    };
@endphp

@if (filled($href))
    <a href="{{ $href }}" {{ $classes }}>
@else
    <div {{ $classes }}>
@endif
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-sm font-medium break-words text-c2me-text-muted">
                    {{ $label }}
                </p>
                <p class="mt-2 text-2xl font-semibold tracking-tight break-words text-c2me-text sm:text-3xl">
                    {{ $value }}
                </p>
            </div>

            <div class="flex shrink-0 items-center gap-2">
                @if (filled($icon))
                    <span class="inline-flex items-center justify-center rounded-c2me-md bg-c2me-50 p-2 text-c2me-700 dark:bg-c2me-900 dark:text-c2me-200">
                        <x-filament::icon :icon="$icon" class="h-5 w-5" />
                    </span>
                @endif

                @if (filled($href))
                    <span aria-hidden="true" class="text-c2me-text-subtle transition-colors group-hover:text-c2me-600 dark:group-hover:text-c2me-300">
                        <x-filament::icon icon="heroicon-o-arrow-up-right" class="h-4 w-4" />
                    </span>
                @endif
            </div>
        </div>

        @if (filled($description) || filled($trend))
            <div class="space-y-2">
                @if (filled($description))
                    <p class="text-sm leading-6 break-words text-c2me-text-muted">
                        {{ $description }}
                    </p>
                @endif

                @if (filled($trend))
                    <p class="flex flex-wrap items-center gap-1.5 text-xs font-medium">
                        <span class="sr-only">{{ $trendDirectionLabel }} :</span>
                        <span aria-hidden="true" class="inline-flex {{ $trendToneClasses }}">
                            <x-filament::icon :icon="$trendIcon" class="h-4 w-4" />
                        </span>
                        <span class="{{ $trendToneClasses }}">{{ $trend }}</span>
                        @if (filled($trendLabel))
                            <span class="font-normal text-c2me-text-subtle">{{ $trendLabel }}</span>
                        @endif
                    </p>
                @endif
            </div>
        @endif
@if (filled($href))
    </a>
@else
    </div>
@endif
