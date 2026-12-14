<?php

use Illuminate\Support\Facades\Blade;

test('PageHeader rend le titre, le sous-titre, la référence, les badges, les actions et le contenu', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-c2me.page-header
            title="Fiche client"
            subtitle="Synthèse de la relation commerciale"
            reference="CLI-000001"
        >
            <x-slot:badges>
                <span>Entreprise</span>
            </x-slot:badges>
            <x-slot:actions>
                <button type="button">Modifier</button>
            </x-slot:actions>
            Contenu complémentaire
        </x-c2me.page-header>
    BLADE);

    expect($html)
        ->toContain('Fiche client')
        ->toContain('Synthèse de la relation commerciale')
        ->toContain('CLI-000001')
        ->toContain('Entreprise')
        ->toContain('Modifier')
        ->toContain('Contenu complémentaire');
});

test('PageHeader échappe les valeurs transmises', function (): void {
    $html = Blade::render('<x-c2me.page-header title="<script>alert(1)</script>" />');

    expect($html)
        ->not->toContain('<script>alert(1)</script>')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
});

test('InfoCard rend l en-tête, l icône, les actions et le contenu', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-c2me.info-card title="Informations" description="Détail du dossier" icon="heroicon-o-information-circle">
            <x-slot:actions>
                <a href="/exemple">Ouvrir</a>
            </x-slot:actions>
            Corps de la carte
        </x-c2me.info-card>
    BLADE);

    expect($html)
        ->toContain('Informations')
        ->toContain('Détail du dossier')
        ->toContain('Ouvrir')
        ->toContain('Corps de la carte')
        ->toContain('<svg');
});

test('InfoGrid rend les libellés, les valeurs, les valeurs absentes et les colonnes responsives', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-c2me.info-grid
            :columns="3"
            empty-value="Non renseigné"
            :items="[
                ['label' => 'Référence', 'value' => 'CLI-000001'],
                ['label' => 'Ville', 'value' => null],
                ['label' => 'Solde', 'value' => 0],
            ]"
        />
    BLADE);

    expect($html)
        ->toContain('Référence')
        ->toContain('CLI-000001')
        ->toContain('Ville')
        ->toContain('Non renseigné')
        ->toContain('Solde')
        ->toMatch('/<dd[^>]*>\s*0\s*<\/dd>/')
        ->toContain('lg:grid-cols-3')
        ->toContain('wire:key="c2me-info-grid-0"');
});

test('StatusBadge affiche toujours un libellé et applique les variantes de couleur', function (): void {
    $success = Blade::render('<x-c2me.status-badge label="Validé" color="success" />');
    $fallback = Blade::render('<x-c2me.status-badge label="Inconnu" color="inconnue" />');
    $icon = Blade::render('<x-c2me.status-badge label="Alerte" color="warning" icon="heroicon-o-exclamation-triangle" />');

    expect($success)
        ->toContain('Validé')
        ->toContain('border-emerald-200')
        ->toContain('bg-emerald-50');

    expect($fallback)
        ->toContain('Inconnu')
        ->toContain('border-slate-200');

    expect($icon)
        ->toContain('Alerte')
        ->toContain('border-amber-300')
        ->toContain('<svg');
});

test('EmptyState rend l icône, le titre, la description et l action facultative', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-c2me.empty-state
            icon="heroicon-o-inbox"
            title="Aucun élément"
            description="Les données apparaîtront ici."
        >
            <x-slot:action>
                <button type="button">Créer</button>
            </x-slot:action>
        </x-c2me.empty-state>
    BLADE);

    expect($html)
        ->toContain('<svg')
        ->toContain('Aucun élément')
        ->toContain('Les données apparaîtront ici.')
        ->toContain('Créer');
});

test('ActionGroup distingue les actions principale, secondaire et dangereuse', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-c2me.action-group align="end">
            <x-slot:primary>
                <button type="button">Enregistrer</button>
            </x-slot:primary>
            <x-slot:secondary>
                <button type="button">Annuler</button>
            </x-slot:secondary>
            <x-slot:danger>
                <button type="button">Supprimer</button>
            </x-slot:danger>
        </x-c2me.action-group>
    BLADE);

    expect($html)
        ->toContain('justify-end')
        ->toContain('data-action-group="primary"')
        ->toContain('Enregistrer')
        ->toContain('data-action-group="secondary"')
        ->toContain('Annuler')
        ->toContain('data-action-group="danger"')
        ->toContain('Supprimer');
});

test('MetricCard rend le KPI, la description, la tendance et le lien facultatif', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-c2me.metric-card
            label="Chiffre d'affaires"
            value="12 500 €"
            icon="heroicon-o-banknotes"
            description="Sur les 30 derniers jours"
            trend="+12 %"
            trend-direction="up"
            trend-tone="positive"
            trend-label="vs période précédente"
            href="/exemple"
        />
    BLADE);

    $withoutLink = Blade::render('<x-c2me.metric-card label="Indicateur" value="—" />');

    expect($html)
        ->toContain('<a href="/exemple"')
        ->toContain('Chiffre d&#039;affaires')
        ->toContain('12 500 €')
        ->toContain('Sur les 30 derniers jours')
        ->toContain('+12 %')
        ->toContain('En hausse :')
        ->toContain('vs période précédente')
        ->toContain('text-emerald-700');

    expect($withoutLink)
        ->not->toContain('<a ')
        ->toContain('Indicateur')
        ->toContain('—');
});

test('PageTabs rend les liens, les boutons, l état actif, les icônes et les badges', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-c2me.page-tabs
            label="Onglets du dossier"
            :items="[
                [
                    'key' => 'general',
                    'label' => 'Général',
                    'href' => '/clients/1?tab=general',
                    'active' => true,
                    'icon' => 'heroicon-o-identification',
                    'badge' => '3',
                    'badgeColor' => 'info',
                ],
                [
                    'key' => 'documents',
                    'label' => 'Documents',
                    'wireClick' => '$set(\'activeTab\', \'documents\')',
                    'active' => false,
                ],
            ]"
        />
    BLADE);

    expect($html)
        ->toContain('aria-label="Onglets du dossier"')
        ->toContain('wire:key="c2me-page-tab-general"')
        ->toContain('wire:key="c2me-page-tab-documents"')
        ->toContain('href="/clients/1?tab=general"')
        ->toContain('aria-current="page"')
        ->toContain('wire:click="$set(&#039;activeTab&#039;, &#039;documents&#039;)"')
        ->toContain('aria-pressed="false"')
        ->toContain('Général')
        ->toContain('Documents')
        ->toContain('>3<')
        ->toContain('border-sky-200')
        ->toContain('<svg');
});

test('BrandLogo rend une variante claire et une variante sombre avec le nom accessible', function (): void {
    $light = Blade::render('<x-c2me.brand-logo variant="light" />');
    $dark = Blade::render('<x-c2me.brand-logo variant="dark" />');

    expect($light)
        ->toContain('Chantier C2ME')
        ->toContain('fill-c2me-700')
        ->toContain('text-c2me-900');

    expect($dark)
        ->toContain('Chantier C2ME')
        ->toContain('fill-c2me-400')
        ->toContain('text-white');
});
