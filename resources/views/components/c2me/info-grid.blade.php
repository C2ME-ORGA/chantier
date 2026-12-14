@props([
    'items' => [],
    'columns' => 2,
    'emptyValue' => '—',
])

@php
    $gridClasses = match ((int) $columns) {
        1 => 'grid-cols-1',
        3 => 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-3',
        4 => 'grid-cols-1 sm:grid-cols-2 xl:grid-cols-4',
        default => 'grid-cols-1 sm:grid-cols-2',
    };
@endphp

<dl {{ $attributes->class(['c2me-info-grid grid gap-x-6 gap-y-4', $gridClasses]) }}>
    @foreach ($items as $key => $item)
        @php
            $isStructuredItem = is_array($item);
            $label = $isStructuredItem ? ($item['label'] ?? '') : (string) $key;
            $value = $isStructuredItem ? ($item['value'] ?? null) : $item;
            $isEmpty = $value === null
                || $value === ''
                || (is_string($value) && trim($value) === '');
        @endphp

        <div wire:key="c2me-info-grid-{{ $loop->index }}" class="min-w-0">
            <dt class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">
                {{ $label }}
            </dt>
            <dd class="mt-1 text-sm font-medium break-words text-c2me-text">
                @if ($isEmpty)
                    <span class="font-normal text-c2me-text-subtle">{{ $emptyValue }}</span>
                @else
                    {{ $value }}
                @endif
            </dd>
        </div>
    @endforeach
</dl>
