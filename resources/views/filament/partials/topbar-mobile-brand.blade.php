@if ($homeUrl = filament()->getHomeUrl())
    <a href="{{ $homeUrl }}" class="fi-topbar-mobile-brand inline-flex items-center lg:hidden">
        <span class="flex h-8 items-center">
            <x-c2me.brand-logo />
        </span>
    </a>
@endif
