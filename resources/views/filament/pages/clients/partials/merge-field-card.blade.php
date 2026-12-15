@props([
    'field',
])

<article
    wire:key="merge-field-{{ $field['key'] }}"
    class="rounded-c2me-lg border border-c2me-border bg-c2me-surface-muted p-4"
>
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0">
            <h3 class="flex flex-wrap items-center gap-2 text-sm font-semibold break-words text-c2me-text">
                <span>{{ $field['label'] }}</span>
                @if ($field['type_label'])
                    <x-c2me.status-badge :label="$field['type_label']" color="neutral" />
                @endif
            </h3>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <x-c2me.status-badge
                :label="$field['state_label']"
                :color="$field['state_color'] === 'gray' ? 'neutral' : $field['state_color']"
            />
            @if (! $field['decision_allowed'])
                <x-c2me.status-badge label="Non transférable" color="neutral" />
            @endif
        </div>
    </div>

    <div class="mt-3 grid gap-3 md:grid-cols-2">
        <div class="min-w-0 rounded-c2me-md border border-c2me-border bg-c2me-surface px-3 py-2">
            <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">Cible</p>
            <p class="mt-1 text-sm break-words whitespace-pre-line text-c2me-text">{{ $field['target_value'] ?? '—' }}</p>
        </div>
        <div class="min-w-0 rounded-c2me-md border border-c2me-border bg-c2me-surface px-3 py-2">
            <p class="text-xs font-medium tracking-wide text-c2me-text-subtle uppercase">Source</p>
            <p class="mt-1 text-sm break-words whitespace-pre-line text-c2me-text">{{ $field['source_value'] ?? '—' }}</p>
        </div>
    </div>

    <div class="mt-3 flex flex-wrap items-center gap-2">
        @if ($field['requires_decision'])
            <x-filament::button
                size="xs"
                wire:click="chooseField('{{ $field['key'] }}', 'target')"
                :color="$field['choice'] === 'target' ? 'primary' : 'gray'"
                :outlined="$field['choice'] !== 'target'"
                :disabled="! $field['can_choose_target']"
            >
                Conserver la cible
            </x-filament::button>
            <x-filament::button
                size="xs"
                wire:click="chooseField('{{ $field['key'] }}', 'source')"
                :color="$field['choice'] === 'source' ? 'primary' : 'gray'"
                :outlined="$field['choice'] !== 'source'"
                :disabled="! $field['can_choose_source']"
            >
                Reprendre la source
            </x-filament::button>
        @elseif ($field['automatic_transfer'])
            <x-c2me.status-badge label="Transfert automatique" color="info" />
        @elseif ($field['choice'])
            <x-c2me.status-badge label="Décision enregistrée" color="success" />
        @else
            <span class="text-xs text-c2me-text-muted">Aucun arbitrage requis</span>
        @endif
    </div>

    @if ($field['is_custom_field'])
        <div class="mt-3 space-y-2 border-t border-c2me-border pt-3 text-xs leading-5">
            @if ($field['source_value_present'])
                <p class="text-c2me-text-muted">Une valeur est présente sur la fiche source.</p>
            @endif

            @if ($field['source_value_deleted_on_merge'])
                <p class="text-amber-800 dark:text-amber-200">
                    @if ($field['choice'] === 'target')
                        La valeur cible est conservée ; la valeur source sera supprimée après la fusion.
                    @elseif ($field['choice'] === 'source')
                        La valeur source remplace la valeur cible ; la ligne de valeur source sera supprimée après la fusion.
                    @else
                        Un arbitrage est requis ; la ligne de valeur source sera supprimée après la fusion, que la valeur cible ou la valeur source soit retenue.
                    @endif
                </p>
            @elseif ($field['automatic_transfer'] && $field['source_value_present'])
                <p class="text-c2me-text-muted">La valeur source sera transférée automatiquement à la fiche cible.</p>
            @endif
        </div>
    @endif
</article>
