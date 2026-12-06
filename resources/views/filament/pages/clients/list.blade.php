<x-filament-panels::page>
    <div class="space-y-4">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Consultez le référentiel des clients. Les clients actifs sont affichés par défaut.
        </p>

        {{ $this->table }}
    </div>
</x-filament-panels::page>
