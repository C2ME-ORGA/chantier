@props([
    'title' => 'Ce qui restera sur la fiche source',
])

<x-c2me.info-card
    :title="$title"
    icon="heroicon-o-archive-box"
>
    <ul class="list-disc space-y-2 pl-5 text-sm leading-6 text-c2me-text-muted">
        <li>Les documents restent rattachés à la fiche source archivée.</li>
        <li>Les conditions commerciales restent rattachées à la fiche source archivée.</li>
        <li>Les journaux d’activité historiques restent rattachés à la fiche source.</li>
        <li>Les détails d’entreprise ou de particulier de la fiche source ne sont pas supprimés.</li>
        <li>Le SIREN et le numéro de TVA restent sur la fiche source.</li>
    </ul>

    <p class="mt-4 text-sm leading-6 text-c2me-text-muted">
        Ces informations ne sont pas automatiquement transférées à la fiche cible.
    </p>
</x-c2me.info-card>
