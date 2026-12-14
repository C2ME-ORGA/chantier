@props(['variant' => 'light'])

@php
    $isDark = $variant === 'dark';
    $markClass = $isDark ? 'fill-c2me-400' : 'fill-c2me-700';
    $markStrokeClass = $isDark ? 'stroke-c2me-950' : 'stroke-white';
    $titleClass = $isDark ? 'text-white' : 'text-c2me-900';
    $subtitleClass = $isDark ? 'text-c2me-200' : 'text-c2me-600';
@endphp

<span {{ $attributes->class(['inline-flex h-full items-center gap-2.5']) }}>
    <span class="sr-only">Chantier C2ME</span>

    <span aria-hidden="true" class="inline-flex h-full items-center gap-2.5">
        <svg viewBox="0 0 40 40" class="h-full w-auto shrink-0" focusable="false">
            <rect x="1" y="1" width="38" height="38" rx="9" class="{{ $markClass }}" />
            <path
                d="M27.5 13.5H17.5a4.5 4.5 0 0 0-4.5 4.5v4a4.5 4.5 0 0 0 4.5 4.5h10"
                fill="none"
                class="{{ $markStrokeClass }}"
                stroke-width="4"
                stroke-linecap="square"
            />
        </svg>

        <span class="flex min-w-0 flex-col justify-center leading-none">
            <span class="text-[1.0625rem] font-bold tracking-[0.04em] {{ $titleClass }}">
                C2ME
            </span>
            <span class="mt-0.5 text-[0.625rem] font-semibold tracking-[0.2em] uppercase {{ $subtitleClass }}">
                Chantier
            </span>
        </span>
    </span>
</span>
