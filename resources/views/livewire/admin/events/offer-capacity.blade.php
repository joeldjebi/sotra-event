<x-ui.card>
    <form wire:submit="save">
        <div>
            <h2 class="text-title-3">Bus et places par offre <span class="text-[15px] font-normal text-ink-secondary">· facultatif</span></h2>
            <p class="text-[13px] text-ink-secondary">Facultatif : en général fixé vers J-2, quand les ventes donnent une idée du besoin. Capacité = bus × places par bus ; une fois fixée, la vente de l'offre s'arrête quand elle est atteinte. Vide : vente sans limite de places, capacité reprise des lignes de {{ $event->company->name }} à l'ouverture de la vente quand elles desservent le lieu, ou fixée plus tard par la compagnie.</p>
        </div>

        @if ($offers->isEmpty())
            <p class="mt-4 text-[14px] text-ink-secondary">Activez au moins une offre dans l'onglet « Grille tarifaire ».</p>
        @else
            <div class="mt-5 overflow-x-auto rounded-[var(--radius-card)] bg-surface shadow-[var(--shadow-card)] ring-1 ring-hairline">
                <table class="ui-table ui-table--compact">
                    <thead>
                        <tr><th>Offre</th><th>Bus</th><th>Places par bus</th><th class="text-right">Capacité</th><th class="text-right">Déjà vendues</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($offers as $offer)
                            @php
                                $row = $capacity[$offer->id] ?? ['bus_count' => '', 'seats_per_bus' => ''];
                                $total = ctype_digit($row['bus_count']) && ctype_digit($row['seats_per_bus']) ? (int) $row['bus_count'] * (int) $row['seats_per_bus'] : null;
                                $suggestion = $suggestions[$offer->id];
                            @endphp
                            <tr wire:key="capacity-row-{{ $offer->id }}" class="[&>td]:!align-top">
                                <td class="font-medium">
                                    {{ $offer->offer->label() }}
                                    @if ($suggestion && ($suggestion['bus_count'] !== (int) $row['bus_count'] || $suggestion['seats_per_bus'] !== (int) $row['seats_per_bus']))
                                        <button type="button" wire:click="applySuggestion({{ $offer->id }})" class="mt-1 block text-left text-[12px] font-normal text-brand-text hover:underline">
                                            Lignes par défaut de la compagnie : {{ $suggestion['bus_count'] }} bus × {{ $suggestion['seats_per_bus'] }} places = {{ number_format($suggestion['bus_count'] * $suggestion['seats_per_bus'], 0, ',', ' ') }} · Reprendre
                                        </button>
                                    @endif
                                </td>
                                <td class="w-36">
                                    <input type="number" min="1" wire:model.live.debounce.400ms="capacity.{{ $offer->id }}.bus_count" class="ui-field h-10 px-3" @error("capacity.{$offer->id}.bus_count") aria-invalid="true" @enderror>
                                    @error("capacity.{$offer->id}.bus_count") <p class="mt-1 text-[12px] text-danger">{{ $message }}</p> @enderror
                                </td>
                                <td class="w-36">
                                    <input type="number" min="10" wire:model.live.debounce.400ms="capacity.{{ $offer->id }}.seats_per_bus" class="ui-field h-10 px-3" @error("capacity.{$offer->id}.seats_per_bus") aria-invalid="true" @enderror>
                                    @error("capacity.{$offer->id}.seats_per_bus") <p class="mt-1 text-[12px] text-danger">{{ $message }}</p> @enderror
                                </td>
                                <td class="text-right">
                                    <p class="font-rounded text-[19px] font-semibold tabular-nums">{{ $total ? number_format($total, 0, ',', ' ') : '—' }}</p>
                                    @if ($total !== $offer->capacity())
                                        <p class="text-[12px] whitespace-nowrap text-warning">Non enregistré · actuel : {{ $offer->capacity() ? $offer->bus_count.' × '.$offer->seats_per_bus.' = '.number_format($offer->capacity(), 0, ',', ' ') : 'aucune' }}</p>
                                    @endif
                                </td>
                                <td class="text-right tabular-nums text-ink-secondary">{{ number_format($occupied[$offer->id], 0, ',', ' ') }}</td>
                            </tr>
                            @if ($fleetWarnings[$offer->id] !== [])
                                <tr wire:key="capacity-warning-{{ $offer->id }}">
                                    <td colspan="5" class="!pt-0">
                                        <p class="flex flex-wrap items-start gap-x-1.5 text-[12px] text-warning">
                                            <x-ui.icon name="exclamation" class="mt-px size-3.5 shrink-0" />
                                            <span>{{ implode(' ', $fleetWarnings[$offer->id]) }}</span>
                                            @can('companies.manage')
                                                <a href="{{ route('admin.companies.fleet', ['companyId' => $event->company_id]) }}" class="font-medium text-brand-text hover:underline">Renseigner la flotte</a>
                                            @endcan
                                        </p>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4 flex justify-end"><x-ui.button size="sm">Enregistrer les bus et places</x-ui.button></div>
        @endif
    </form>
</x-ui.card>
