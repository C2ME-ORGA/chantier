<x-filament-panels::page>
    <div class="c2me-dashboard space-y-8">
        <div class="grid gap-6 xl:grid-cols-3">
            <x-c2me.info-card
                class="xl:col-span-2"
                title="Bienvenue sur Chantier C2ME"
                icon="heroicon-o-building-office-2"
                description="Votre espace de travail réunit le suivi commercial, la gestion documentaire et la sécurité de votre compte."
            >
                <x-c2me.info-grid
                    :columns="2"
                    :items="[
                        ['label' => 'Application', 'value' => 'Chantier C2ME'],
                        ['label' => 'Usage', 'value' => 'Pilotage opérationnel des chantiers'],
                    ]"
                />
            </x-c2me.info-card>

            <x-c2me.info-card
                title="Accès et sécurité"
                icon="heroicon-o-shield-check"
                description="Votre profil, l'authentification à deux facteurs et vos appareils de confiance restent accessibles à tout moment."
            >
                <p>
                    Utilisez le menu de votre compte pour accéder au profil, aux appareils suivis et à l'historique de sécurité.
                </p>
            </x-c2me.info-card>
        </div>

        <section class="space-y-4" aria-labelledby="dashboard-indicators-heading">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 id="dashboard-indicators-heading" class="text-base font-semibold text-c2me-text">
                        Indicateurs de pilotage
                    </h2>
                    <p class="mt-1 text-sm text-c2me-text-muted">
                        Emplacements réservés aux futurs indicateurs métier.
                    </p>
                </div>

                <x-c2me.status-badge label="À venir" color="info" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <x-c2me.metric-card
                    label="Activité commerciale"
                    value="—"
                    icon="heroicon-o-building-storefront"
                    description="Indicateur à connecter dans un prochain lot."
                />

                <x-c2me.metric-card
                    label="Activité documentaire"
                    value="—"
                    icon="heroicon-o-document-text"
                    description="Indicateur à connecter dans un prochain lot."
                />

                <x-c2me.metric-card
                    label="Sécurité du compte"
                    value="—"
                    icon="heroicon-o-shield-check"
                    description="Indicateur à connecter dans un prochain lot."
                />
            </div>
        </section>

        <div class="c2me-dashboard-widgets">
            {{ $this->content }}
        </div>
    </div>
</x-filament-panels::page>
