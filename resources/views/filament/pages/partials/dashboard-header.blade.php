@php
    $userName = filament()->getUserName(filament()->auth()->user());
@endphp

<x-c2me.page-header
    reference="Chantier C2ME"
    title="Tableau de bord"
    :subtitle="filled($userName)
        ? 'Bonjour '.$userName.', retrouvez votre espace de pilotage et vos accès C2ME.'
        : 'Retrouvez votre espace de pilotage et vos accès C2ME.'"
/>
