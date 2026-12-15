<x-c2me.page-header
    :reference="$reference ?? 'Référentiel clients'"
    :title="$title"
    :subtitle="$subtitle"
>
    <x-slot:actions>
        <x-filament::button
            tag="a"
            :href="\App\Filament\Pages\ClientsPage::getUrl()"
            color="gray"
            outlined
            icon="heroicon-o-arrow-left"
        >
            Retour à la liste
        </x-filament::button>
    </x-slot:actions>
</x-c2me.page-header>
