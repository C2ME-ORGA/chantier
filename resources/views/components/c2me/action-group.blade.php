@props(['align' => 'start'])

@php
    $alignmentClasses = match ($align) {
        'center' => 'justify-center',
        'end' => 'justify-end',
        'between' => 'justify-between',
        default => 'justify-start',
    };
@endphp

<div
    {{ $attributes->class([
        'c2me-action-group flex flex-wrap items-center gap-2',
        $alignmentClasses,
    ]) }}
>
    @isset($primary)
        @if ($primary->isNotEmpty())
            <div class="flex flex-wrap items-center gap-2" data-action-group="primary">
                {{ $primary }}
            </div>
        @endif
    @endisset

    @isset($secondary)
        @if ($secondary->isNotEmpty())
            <div class="flex flex-wrap items-center gap-2" data-action-group="secondary">
                {{ $secondary }}
            </div>
        @endif
    @endisset

    @isset($danger)
        @if ($danger->isNotEmpty())
            <div class="flex flex-wrap items-center gap-2 sm:ms-auto" data-action-group="danger">
                {{ $danger }}
            </div>
        @endif
    @endisset

    @if ($slot->hasActualContent())
        <div class="flex flex-wrap items-center gap-2" data-action-group="default">
            {{ $slot }}
        </div>
    @endif
</div>
