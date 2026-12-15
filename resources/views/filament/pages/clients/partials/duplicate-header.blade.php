<x-c2me.page-header
    class="c2me-client-detail-header"
    :reference="$clients['left']['reference'].' · '.$clients['right']['reference']"
    title="Comparaison de doublons"
    subtitle="Comparez les deux fiches en lecture seule. La préparation d’une fusion transmet uniquement les fiches choisies à l’assistant de fusion, qui reste l’autorité finale."
>
    <x-slot:badges>
        @if ($candidate['show_score'])
            <x-c2me.status-badge :label="'Score : '.$candidate['score']" color="info" />
            <x-c2me.status-badge
                :label="'Niveau : '.$candidate['level']"
                :color="$candidate['level_color'] === 'gray' ? 'neutral' : ($candidate['level_color'] ?? 'neutral')"
            />
        @endif
        <x-c2me.status-badge
            :label="'Statut : '.$candidate['status']"
            :color="$candidate['status_color'] === 'gray' ? 'neutral' : ($candidate['status_color'] ?? 'neutral')"
        />
        <x-c2me.status-badge :label="'Détection : '.$candidate['detected_at']" color="neutral" />
        <x-c2me.status-badge
            :label="'Fusionabilité historique : '.$candidate['historical_fusionability']"
            :color="$candidate['historical_fusionability_color'] === 'gray' ? 'neutral' : ($candidate['historical_fusionability_color'] ?? 'neutral')"
        />
    </x-slot:badges>

    <x-slot:actions>
        <x-c2me.action-group>
            @if ($can_dismiss)
                <x-filament::button
                    type="button"
                    color="danger"
                    icon="heroicon-o-x-mark"
                    wire:click="mountAction('dismissCandidate')"
                >
                    Rejeter cette proposition
                </x-filament::button>
            @endif

            <x-filament::button
                tag="a"
                :href="$list_url"
                color="gray"
                outlined
                icon="heroicon-o-arrow-left"
            >
                Retour à la liste
            </x-filament::button>
        </x-c2me.action-group>
    </x-slot:actions>
</x-c2me.page-header>
