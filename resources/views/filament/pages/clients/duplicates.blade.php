<x-filament-panels::page>
    <div class="space-y-4">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Consultez les rapprochements de doublons détectés. Les candidats ouverts sont affichés par défaut.
            Une comparaison détaillée sera disponible dans une étape ultérieure.
        </p>

        {{ $this->table }}
    </div>
</x-filament-panels::page>
