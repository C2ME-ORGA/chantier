@props([
    'items' => [],
    'label' => 'Navigation par onglets',
])

<nav {{ $attributes->class(['c2me-page-tabs']) }} aria-label="{{ $label }}">
    <div class="border-b border-c2me-border">
        <ul class="-mb-px flex gap-6 overflow-x-auto">
            @foreach ($items as $item)
                @php
                    $itemIsActive = (bool) ($item['active'] ?? false);
                    $itemLabel = $item['label'] ?? '';
                    $itemIcon = $item['icon'] ?? null;
                    $itemBadge = $item['badge'] ?? null;
                    $itemBadgeColor = $item['badgeColor'] ?? 'neutral';
                    $itemKey = $item['key'] ?? $loop->index;
                    $itemHref = $item['href'] ?? null;
                    $itemWireClick = $item['wireClick'] ?? null;

                    $tabClasses = 'inline-flex items-center gap-2 border-b-2 px-1 pb-3 text-sm font-medium whitespace-nowrap transition-colors focus-visible:rounded-t-c2me-sm focus-visible:ring-2 focus-visible:ring-c2me-focus focus-visible:ring-offset-4 focus-visible:outline-none';
                    $stateClasses = $itemIsActive
                        ? 'border-c2me-600 text-c2me-700 dark:border-c2me-400 dark:text-c2me-300'
                        : 'border-transparent text-c2me-text-muted hover:border-c2me-border-strong hover:text-c2me-text';
                @endphp

                <li wire:key="c2me-page-tab-{{ $itemKey }}" class="shrink-0">
                    @if (filled($itemHref))
                        <a
                            href="{{ $itemHref }}"
                            @if ($itemIsActive) aria-current="page" @endif
                            class="{{ $tabClasses }} {{ $stateClasses }}"
                        >
                    @else
                        <button
                            type="button"
                            @if (filled($itemWireClick)) wire:click="{{ $itemWireClick }}" @endif
                            aria-pressed="{{ $itemIsActive ? 'true' : 'false' }}"
                            class="{{ $tabClasses }} {{ $stateClasses }}"
                        >
                    @endif
                            @if (filled($itemIcon))
                                <x-filament::icon :icon="$itemIcon" class="h-4 w-4 shrink-0" />
                            @endif

                            <span>{{ $itemLabel }}</span>

                            @if (filled($itemBadge))
                                <x-c2me.status-badge
                                    :label="(string) $itemBadge"
                                    :color="$itemBadgeColor"
                                />
                            @endif
                    @if (filled($itemHref))
                        </a>
                    @else
                        </button>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
</nav>
