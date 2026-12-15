<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-64"><x-ui.select label="Commune" name="communeFilter" wire:model.live="communeFilter" :options="$communes" placeholder="Toutes les communes" /></div>
            <x-ui.search wire:model.live.debounce.300ms="search" placeholder="Rechercher un point" />
        </div>
        <x-ui.button wire:click="create" type="button" icon="map-pin">Nouveau point</x-ui.button>
    </div>

    @if ($toReview > 0)
        <x-ui.alert tone="warning" class="mb-5">
            {{ $toReview }} {{ $toReview > 1 ? 'positions importées n\'ont pas été trouvées' : 'position importée n\'a pas été trouvée' }} sur OpenStreetMap.
            Ouvrez les points et arrêts marqués « Position à vérifier » et placez-les sur la carte.
        </x-ui.alert>
    @endif

    <x-ui.alert tone="info" class="mb-5">
        Ces points sont proposés à l'étape 2 de chaque événement : choisir une commune reprend son point principal (ou la liste de ses points),
        avec sa position, sa durée de trajet et ses arrêts. Modifier un point ici ne change pas les événements qui l'ont déjà repris.
        Les positions importées viennent d'OpenStreetMap : relisez-les avant un premier événement.
    </x-ui.alert>

    <x-ui.table>
        <x-slot:head>
            <th>Commune</th>
            <th>Point de ramassage</th>
            <th>Lieu desservi</th>
            <th>Trajet</th>
            <th>Arrêts</th>
            <th></th>
        </x-slot:head>

        @forelse ($points as $point)
            <tr wire:key="pickup-{{ $point->id }}" class="hover:bg-fill-subtle">
                <td class="whitespace-nowrap">{{ $point->communeName() }}</td>
                <td>
                    <p class="font-medium">{{ $point->name }} @if ($point->is_main)<x-ui.badge tone="brand" class="ml-1">Principal</x-ui.badge>@endif @if ($point->needs_review)<x-ui.badge tone="warning" class="ml-1">Position à vérifier</x-ui.badge>@endif</p>
                    <p class="font-mono text-[12px] text-ink-tertiary">{{ number_format($point->location->getLatitude(), 5) }}, {{ number_format($point->location->getLongitude(), 5) }}</p>
                </td>
                <td class="text-ink-secondary">{{ $point->venue?->name ?? 'Tous les lieux' }}</td>
                <td class="whitespace-nowrap text-ink-secondary">{{ $point->travel_minutes ? $point->travel_minutes.' min' : 'Estimé' }}</td>
                <td><x-ui.button variant="ghost" size="sm" type="button" wire:click="manageStops({{ $point->id }})" icon="map-pin">{{ $point->stops_count > 0 ? $point->stops_count.' '.\Illuminate\Support\Str::plural('arrêt', $point->stops_count) : 'Ajouter' }}</x-ui.button>
                    @if ($point->stops_to_review_count > 0)<p class="text-[12px] text-warning">{{ $point->stops_to_review_count }} à placer</p>@endif
                </td>
                <td class="whitespace-nowrap text-right">
                    <x-ui.button variant="ghost" size="sm" type="button" wire:click="delete({{ $point->id }})" wire:confirm="Retirer {{ $point->name }} du catalogue ? Les événements qui l'ont déjà repris le gardent.">Supprimer</x-ui.button>
                    <x-ui.button variant="secondary" size="sm" type="button" wire:click="edit({{ $point->id }})">Modifier</x-ui.button>
                </td>
            </tr>
        @empty
            <tr><td colspan="6"><x-ui.empty-state icon="map-pin" title="Aucun point de ramassage" description="Ajoutez les points habituels de chaque commune (gare, carrefour, pharmacie…) et leurs arrêts." /></td></tr>
        @endforelse

        @if ($points->hasPages())
            <x-slot:footer>{{ $points->links() }}</x-slot:footer>
        @endif
    </x-ui.table>

    <x-ui.sheet model="showForm" width="max-w-2xl" :title="$editingId ? 'Modifier le point' : 'Nouveau point de ramassage'">
        <form id="pickup-form" wire:submit="save" class="space-y-4">
            <x-ui.select label="Commune" name="commune_code" wire:model="commune_code" :options="$communes" placeholder="Choisir" />
            <x-ui.input label="Nom du point" name="name" wire:model="name" placeholder="Gare Siporex" />
            <x-ui.location-picker lat="latitude" lng="longitude" place="name" />
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.input label="Latitude" name="latitude" wire:model="latitude" inputmode="decimal" />
                <x-ui.input label="Longitude" name="longitude" wire:model="longitude" inputmode="decimal" />
            </div>
            <x-ui.select label="Lieu desservi" name="venue_id" wire:model="venue_id" :options="$venueOptions" placeholder="Tous les lieux" hint="Réservez le point à un lieu si ses arrêts ne valent que pour ce trajet." />
            <x-ui.input label="Durée de trajet (min)" name="travel_minutes" type="number" wire:model="travel_minutes" hint="Laissez vide : estimée depuis la distance au lieu de l'événement." />
            <x-ui.checkbox label="Point principal de la commune" description="Proposé d'office quand l'admin choisit cette commune à l'étape 2." wire:model="is_main" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="pickup-form">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    <x-ui.sheet model="showStops" width="max-w-2xl" :title="'Arrêts'.($stopsPoint ? ' · '.$stopsPoint->name : '')" subtitle="Recopiés dans l'événement qui reprend ce point. Le passage se compte en minutes après le départ du point.">
        @if ($stopsPoint)
            <div class="space-y-5">
                <ol class="divide-y divide-separator overflow-hidden rounded-[var(--radius-card)] bg-surface text-[14px] ring-1 ring-hairline">
                    <li class="flex items-center gap-3 px-4 py-3">
                        <span class="grid size-7 shrink-0 place-items-center rounded-full bg-brand text-[12px] font-semibold text-white">P</span>
                        <p class="font-medium">{{ $stopsPoint->name }} <span class="text-[12px] font-normal text-ink-tertiary">· départ</span></p>
                    </li>
                    @forelse ($stopsPoint->stops as $stop)
                        <li wire:key="pickup-stop-{{ $stop->id }}" @class(['flex items-center gap-3 px-4 py-3', 'bg-brand-soft' => $editingStopId === $stop->id])>
                            <span class="grid size-7 shrink-0 place-items-center rounded-full bg-fill text-[12px] font-semibold text-ink-secondary">{{ $loop->iteration }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium">{{ $stop->name }} @if ($stop->needs_review)<x-ui.badge tone="warning" class="ml-1">Position à vérifier</x-ui.badge>@endif</p>
                                <p class="text-[12px] text-ink-tertiary tabular-nums">+{{ $stop->minutes_after_departure }} min après le départ</p>
                            </div>
                            <x-ui.button variant="ghost" size="sm" type="button" wire:click="deleteStop({{ $stop->id }})">Supprimer</x-ui.button>
                            <x-ui.button variant="secondary" size="sm" type="button" wire:click="editStop({{ $stop->id }})">Modifier</x-ui.button>
                        </li>
                    @empty
                        <li class="px-4 py-3 text-ink-tertiary">Aucun arrêt pour l'instant.</li>
                    @endforelse
                </ol>

                <form id="pickup-stop-form" wire:submit="saveStop" class="space-y-4">
                    <h3 class="text-headline">{{ $editingStopId ? 'Modifier l\'arrêt' : 'Ajouter un arrêt' }}</h3>
                    <x-ui.input label="Nom de l'arrêt" name="stop_name" wire:model="stop_name" placeholder="Carrefour Siporex" />
                    <x-ui.location-picker lat="stop_latitude" lng="stop_longitude" place="stop_name" label="Position de l'arrêt" :height="220" />
                    <div class="grid gap-4 sm:grid-cols-3">
                        <x-ui.input label="Latitude" name="stop_latitude" wire:model="stop_latitude" inputmode="decimal" />
                        <x-ui.input label="Longitude" name="stop_longitude" wire:model="stop_longitude" inputmode="decimal" />
                        <x-ui.input label="Passage (min après le départ)" name="stop_minutes" type="number" wire:model="stop_minutes" />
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
            <x-ui.button form="pickup-stop-form">{{ $editingStopId ? 'Enregistrer' : 'Ajouter l\'arrêt' }}</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
</div>
