<div>
    <x-ui.card padding="p-0">
        <div class="flex flex-wrap items-center justify-between gap-3 px-6 pt-6 pb-4">
            <div>
                <h2 class="text-title-3">Points d'embarquement</h2>
                <p class="text-[13px] text-ink-secondary">Zone calculée selon la distance au lieu. Les bus sont répartis selon les ventes : pas de quota par point. Points d'arrêt (facultatifs) : arrêts du bus jusqu'au lieu, au même prix que le point.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                    @if ($servingLines !== [])
                        <x-ui.button variant="secondary" type="button" wire:click="importDefaultLines" icon="route">Reprendre les lignes de {{ $event->company->name }} ({{ count($servingLines) }})</x-ui.button>
                    @endif
                    <x-ui.button type="button" wire:click="create" icon="map-pin">Ajouter un point</x-ui.button>
                </div>
        </div>

        @if ($hasOrders)
            <div class="px-6 pb-4"><x-ui.alert tone="warning">Des Pass sont déjà vendus. Vos modifications s'appliquent aux prochaines ventes ; les Pass vendus gardent leur prix. Les spectateurs ne sont pas prévenus : pour un report ou une annulation qui les informe, utilisez « Annuler ou reporter ».</x-ui.alert></div>
        @endif

        <div class="overflow-x-auto">
            <table class="ui-table border-t border-separator">
                <thead>
                    <tr>
                        <th>Commune</th><th>Lieu de montée</th><th>Départ aller</th><th>Départ retour</th><th class="text-right">Distance</th><th>Zone</th><th>Arrêts</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($points as $point)
                        <tr wire:key="point-{{ $point->id }}">
                            <td class="font-medium">{{ $point->commune }}</td>
                            <td>{{ $point->place }}</td>
                            <td class="whitespace-nowrap tabular-nums">
                                {{ $point->departure_at->format('H:i') }}
                                <p class="text-[12px] text-ink-tertiary">convocation {{ $point->boardingCallAt()->format('H:i') }}</p>
                            </td>
                            <td class="whitespace-nowrap tabular-nums">
                                {{ $point->return_departure_at->format('H:i') }}
                                @if (! $point->return_departure_at->isSameDay($point->departure_at)) <span class="text-[12px] text-ink-tertiary">J+1</span> @endif
                            </td>
                            <td class="text-right tabular-nums whitespace-nowrap">{{ number_format((float) $point->distance_km, 1, ',', ' ') }} km
                                <p class="text-[12px] text-ink-tertiary">≈ {{ $point->travel_minutes }} min</p></td>
                            <td>
                                <x-ui.badge :tone="$point->zone_forced ? 'warning' : 'brand'" :title="$point->zone_justification">Zone {{ $point->zone }}{{ $point->zone_forced ? ' · forcée' : '' }}</x-ui.badge>
                            </td>
                            <td class="whitespace-nowrap">
                                <x-ui.button variant="ghost" size="sm" type="button" wire:click="manageStops({{ $point->id }})" icon="map-pin">{{ $point->stops_count > 0 ? $point->stops_count.' '.\Illuminate\Support\Str::plural('arrêt', $point->stops_count) : 'Ajouter' }}</x-ui.button>
                            </td>
                            <td class="text-right whitespace-nowrap">
                                    <x-ui.button variant="ghost" size="sm" type="button" wire:click="delete({{ $point->id }})" wire:confirm="Supprimer ce point d'embarquement ?">Supprimer</x-ui.button>
                                    <x-ui.button variant="secondary" size="sm" type="button" wire:click="edit({{ $point->id }})">Modifier</x-ui.button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8"><x-ui.empty-state icon="map-pin" title="Aucun point d'embarquement" description="Ajoutez les gares et carrefours où les spectateurs monteront dans les bus." /></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>

    <x-ui.sheet model="showForm" width="max-w-2xl" :title="$editingId ? 'Modifier le point' : 'Nouveau point d\'embarquement'" subtitle="La distance au lieu est calculée à l'enregistrement.">
        <form id="point-form" wire:submit="save" class="space-y-4">
            @if ($servingLines !== [])
                <x-ui.select label="Lieu habituel de {{ $event->company->name }}" name="company_line_id" wire:model.live="company_line_id" :options="$servingLines" placeholder="Aucun : saisir un autre lieu" />
            @endif
            <x-ui.select label="Commune" name="commune_code" wire:model.live="commune_code" :options="$communes" placeholder="Choisir" />
            @if ($pickupOptions !== [] && $company_line_id === '')
                <x-ui.select label="Point de ramassage" name="pickup_point_id" wire:model.live="pickup_point_id" :options="$pickupOptions" placeholder="Aucun : saisir un autre lieu"
                             hint="Repris du catalogue : position, trajet, horaires et arrêts (modifiables)." />
            @endif
            <x-ui.input label="Lieu de montée" name="place" wire:model="place" placeholder="Gare Siporex" />
            <x-ui.location-picker lat="latitude" lng="longitude" place="place" />
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.input label="Latitude" name="latitude" wire:model="latitude" inputmode="decimal" />
                <x-ui.input label="Longitude" name="longitude" wire:model="longitude" inputmode="decimal" />
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.input label="Départ aller" name="departure_time" type="time" wire:model="departure_time" :hint="'Convocation des spectateurs '.$leadMinutes.' min avant.'" />
                <x-ui.input label="Départ retour" name="return_time" type="time" wire:model="return_time" hint="Le lendemain si plus tôt que l'aller." />
            </div>
            <x-ui.input label="Durée de trajet (min)" name="travel_minutes" type="number" wire:model="travel_minutes" hint="Laissez vide pour une estimation automatique." />

            <x-ui.switch label="Forcer la zone tarifaire" description="Par défaut la zone suit la distance (RG-06)." wire:model.live="zone_forced" />
            @if ($zone_forced)
                <x-ui.select label="Zone" name="forced_zone" wire:model="forced_zone" :options="$zoneOptions" />
                <x-ui.input label="Justification" name="zone_justification" wire:model="zone_justification" placeholder="Accès par l'autoroute du Nord" />
            @endif
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="point-form">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    <x-ui.sheet model="showStops" width="max-w-2xl" :title="'Points d\'arrêt'.($stopsPoint ? ' · '.$stopsPoint->commune.' · '.$stopsPoint->place : '')" subtitle="Facultatif. Le bus s'arrête en route vers le lieu : les spectateurs peuvent y monter au même prix que le point, et le bus y repasse au retour.">
        @if ($stopsPoint)
            <div class="space-y-5">
                <div class="overflow-hidden rounded-[var(--radius-card)] bg-surface ring-1 ring-hairline">
                    <ol class="divide-y divide-separator text-[14px]">
                        <li class="flex items-center gap-3 px-4 py-3">
                            <span class="grid size-7 shrink-0 place-items-center rounded-full bg-brand text-[12px] font-semibold text-white">P</span>
                            <div class="min-w-0 flex-1"><p class="font-medium">{{ $stopsPoint->place }}</p><p class="text-[12px] text-ink-tertiary">Point d'embarquement · départ {{ $stopsPoint->departure_at->format('H\hi') }}</p></div>
                        </li>
                        @foreach ($stopsPoint->stops as $stop)
                            <li wire:key="stop-{{ $stop->id }}" @class(['flex items-center gap-3 px-4 py-3', 'bg-brand-soft' => $editingStopId === $stop->id])>
                                <span class="grid size-7 shrink-0 place-items-center rounded-full bg-fill text-[12px] font-semibold text-ink-secondary">{{ $loop->iteration }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-medium">{{ $stop->name }}</p>
                                    <p class="text-[12px] text-ink-tertiary tabular-nums">Passage vers {{ $stop->passageAt()->format('H\hi') }} (+{{ $stop->minutes_after_departure }} min) · retour vers {{ $stop->returnPassageAt()->format('H\hi') }}</p>
                                </div>
                                <x-ui.button variant="ghost" size="sm" type="button" wire:click="deleteStop({{ $stop->id }})" wire:confirm="Supprimer cet arrêt ? Les spectateurs qui l'avaient choisi monteront au point d'embarquement.">Supprimer</x-ui.button>
                                <x-ui.button variant="secondary" size="sm" type="button" wire:click="editStop({{ $stop->id }})">Modifier</x-ui.button>
                            </li>
                        @endforeach
                        <li class="flex items-center gap-3 px-4 py-3">
                            <span class="grid size-7 shrink-0 place-items-center rounded-full bg-fill text-ink-secondary"><x-ui.icon name="map-pin" class="size-4" /></span>
                            <div class="min-w-0 flex-1"><p class="font-medium">{{ $event->venue->name }}</p><p class="text-[12px] text-ink-tertiary">Arrivée vers {{ $stopsPoint->departure_at->copy()->addMinutes((int) $stopsPoint->travel_minutes)->format('H\hi') }}</p></div>
                        </li>
                    </ol>
                </div>

                <form id="stop-form" wire:submit="saveStop" class="space-y-4">
                    <h3 class="text-headline">{{ $editingStopId ? 'Modifier l\'arrêt' : 'Ajouter un arrêt' }}</h3>
                    <x-ui.input label="Nom de l'arrêt" name="stop_name" wire:model="stop_name" placeholder="Carrefour Siporex" />
                    <x-ui.location-picker lat="stop_latitude" lng="stop_longitude" place="stop_name" label="Position de l'arrêt" :height="220" />
                    <div class="grid gap-4 sm:grid-cols-3">
                        <x-ui.input label="Latitude" name="stop_latitude" wire:model="stop_latitude" inputmode="decimal" />
                        <x-ui.input label="Longitude" name="stop_longitude" wire:model="stop_longitude" inputmode="decimal" />
                        <x-ui.input label="Passage (min après le départ)" name="stop_minutes" type="number" wire:model="stop_minutes" :hint="'Trajet complet : '.$stopsPoint->travel_minutes.' min.'" />
                    </div>
                </form>
            </div>
        @endif
        <x-slot:footer>
            @if ($editingStopId)
                <x-ui.button variant="secondary" type="button" wire:click="newStop">Nouvel arrêt</x-ui.button>
            @else
                <x-ui.button variant="secondary" type="button" x-on:click="open = false">Fermer</x-ui.button>
            @endif
            <x-ui.button form="stop-form">{{ $editingStopId ? 'Enregistrer' : 'Ajouter l\'arrêt' }}</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
</div>
