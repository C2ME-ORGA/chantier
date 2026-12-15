<x-filament-panels::page>
    <div id="duplicates-list" class="c2me-duplicates-list scroll-mt-24 space-y-6">
        <x-c2me.info-card
            title="Comment lire un rapprochement"
            description="Les indicateurs présentés sont des indices de rapprochement, jamais une autorisation automatique de fusion."
            icon="heroicon-o-information-circle"
        >
            <div class="grid gap-4 md:grid-cols-2">
                <ul class="list-disc space-y-1 pl-5 text-sm leading-6 text-c2me-text-muted">
                    <li>Une proposition n’est ni une preuve de doublon ni une validation métier.</li>
                    <li>Le rejet conserve les deux fiches inchangées et clôt la proposition.</li>
                    <li>La fusion se prépare uniquement depuis la comparaison détaillée.</li>
                </ul>

                <div class="flex flex-wrap items-center gap-2">
                    <x-c2me.status-badge label="Ouvert" color="success" />
                    <x-c2me.status-badge label="Rejeté" color="neutral" />
                    <x-c2me.status-badge label="Éligible à l’examen" color="success" />
                    <x-c2me.status-badge label="Bloqué" color="danger" />
                    <x-c2me.status-badge label="Non évaluée" color="neutral" />
                    <x-c2me.status-badge label="Indisponible" color="neutral" />
                </div>
            </div>
        </x-c2me.info-card>

        {{ $this->table }}
    </div>
</x-filament-panels::page>
