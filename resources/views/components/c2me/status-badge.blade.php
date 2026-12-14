@props([
    'label' => null,
    'color' => 'neutral',
    'icon' => null,
])

@php
    $styles = [
        'neutral' => 'border-slate-200 bg-slate-50 text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200',
        'primary' => 'border-c2me-200 bg-c2me-50 text-c2me-800 dark:border-c2me-700 dark:bg-c2me-900 dark:text-c2me-100',
        'info' => 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-200',
        'success' => 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200',
        'warning' => 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200',
        'danger' => 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950 dark:text-rose-200',
    ];

    $dotStyles = [
        'neutral' => 'bg-slate-500 dark:bg-slate-300',
        'primary' => 'bg-c2me-600 dark:bg-c2me-300',
        'info' => 'bg-sky-600 dark:bg-sky-300',
        'success' => 'bg-emerald-600 dark:bg-emerald-300',
        'warning' => 'bg-amber-600 dark:bg-amber-300',
        'danger' => 'bg-rose-600 dark:bg-rose-300',
    ];

    $resolvedColor = array_key_exists($color, $styles) ? $color : 'neutral';
@endphp

<span
    {{ $attributes->class([
        'c2me-status-badge inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap',
        $styles[$resolvedColor],
    ]) }}
>
    @if (filled($icon))
        <x-filament::icon :icon="$icon" class="h-3.5 w-3.5 shrink-0" />
    @else
        <span aria-hidden="true" class="h-1.5 w-1.5 shrink-0 rounded-full {{ $dotStyles[$resolvedColor] }}"></span>
    @endif

    <span>{{ $label ?? $slot }}</span>
</span>
