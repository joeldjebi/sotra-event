<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-80"><x-ui.select label="Événement" name="eventId" wire:model.live="eventId" :options="$eventOptions" placeholder="Choisir un événement" /></div>
            <x-ui.segmented label="Sens">
                <x-ui.segment :active="$direction === 'aller'" wire:click="$set('direction', 'aller')">Aller</x-ui.segment>
                <x-ui.segment :active="$direction === 'retour'" wire:click="$set('direction', 'retour')">Retour</x-ui.segment>
            </x-ui.segmented>
        </div>
        <x-ui.button variant="secondary" :href="route('company.assignments.fleet')" icon="bus">Flotte</x-ui.button>
    </div>

    @if (! $event)
        <x-ui.card padding="p-0"><x-ui.empty-state icon="bus" title="Aucun événement à affecter" description="Les événements acceptés ou en vente de votre compagnie apparaîtront ici." /></x-ui.card>
    @elseif ($total === 0)
        <x-ui.card padding="p-0">
            <x-ui.empty-state icon="route" title="Aucun départ {{ mb_strtolower($directionLabel) }} pour cet événement" description="Générez d'abord les départs depuis le Plan de transport : le nombre de bus par itinéraire découle des ventes.">
                <x-ui.button :href="route('company.transport-plan')">Plan de transport</x-ui.button>
            </x-ui.empty-state>
        </x-ui.card>
    @else
        {{-- Avancement et affectation automatique --}}
        <x-ui.card>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="min-w-0">
                    <p class="text-[17px] font-semibold tracking-tight">{{ $staffed }} / {{ $total }} départs {{ mb_strtolower($directionLabel) }} prêts</p>
                    <p class="text-[13px] text-ink-secondary">Choisissez le bus de chaque départ : son convoyeur et son chauffeur habituels (réglés dans <a href="{{ route('company.assignments.fleet') }}" class="font-medium text-brand-text hover:underline">Flotte</a>) le suivent.</p>
                </div>
                @if ($this->canManage() && $withoutBus > 0)
                    <x-ui.button type="button" wire:click="autoAssign" wire:loading.attr="disabled" icon="bus">Affecter automatiquement ({{ $withoutBus }})</x-ui.button>
                @endif
            </div>
            <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-fill">
                <div class="h-full rounded-full {{ $staffed === $total ? 'bg-success' : 'bg-brand' }}" style="width: {{ round($staffed / $total * 100) }}%"></div>
            </div>
            @if ($busesWithCrew === 0)
                <x-ui.alert tone="warning" class="mt-4">Aucun bus n'a encore de convoyeur habituel : réglez-les une fois pour toutes dans <a href="{{ route('company.assignments.fleet') }}" class="font-medium underline">Flotte</a> (colonne « Convoyeur habituel »).</x-ui.alert>
            @endif
            <div class="mt-4 flex justify-end">
                <x-ui.segmented label="Afficher">
                    <x-ui.segment :active="! $incompleteOnly" wire:click="$set('incompleteOnly', false)">Tous</x-ui.segment>
                    <x-ui.segment :active="$incompleteOnly" wire:click="$set('incompleteOnly', true)">À compléter</x-ui.segment>
                </x-ui.segmented>
            </div>
        </x-ui.card>

        @if ($missionsByPoint->isEmpty())
            <x-ui.card><p class="text-[14px] text-ink-secondary">Rien à compléter : tous les départs {{ mb_strtolower($directionLabel) }} sont prêts.</p></x-ui.card>
        @endif

        @foreach ($missionsByPoint as $itinerary => $missions)
            <x-ui.card padding="p-0" wire:key="itinerary-{{ $itinerary }}">
                <div class="border-b border-hairline px-5 py-3">
                    <p class="text-[15px] font-semibold">{{ $itinerary }}</p>
                    <p class="text-[12px] text-ink-secondary">{{ $missions->count() }} départ(s)</p>
                </div>
                <ul class="divide-y divide-hairline">
                    @foreach ($missions as $mission)
                        <li wire:key="mission-{{ $mission->id }}" x-data="{ crew: false }" class="px-5 py-3">
                            <div class="grid items-center gap-3 sm:grid-cols-[minmax(0,1fr)_14rem_minmax(0,1.2fr)_auto]">
                                <div class="min-w-0">
                                    <p class="text-[14px] font-medium">{{ $mission->planned_departure_at->format('H\hi') }} · {{ $mission->offer->label() }} n° {{ $mission->sequence }}</p>
                                    <p class="text-[12px] text-ink-secondary">
                                        @if ($mission->direction->value === 'aller') {{ $mission->outbound_passes_count }} passager(s) · @endif{{ $mission->seats }} places
                                    </p>
                                </div>

                                <div>
                                    <select wire:change="assign({{ $mission->id }}, 'bus_id', $event.target.value)" aria-label="Bus du départ {{ $mission->offer->label() }} n° {{ $mission->sequence }}" @disabled(! $this->canManage())
                                            @class(['ui-field h-10 w-full cursor-pointer pl-3 text-[14px]', 'ring-2 ring-warning/60' => $mission->bus_id === null])>
                                        <option value="">Choisir un bus</option>
                                        @foreach ($buses as $bus)
                                            @php $usedBy = $takenBy['bus_id'][$bus->id] ?? null; $elsewhere = $usedBy !== null && $usedBy['mission'] !== $mission->id; @endphp
                                            <option value="{{ $bus->id }}" @selected($mission->bus_id === $bus->id) @disabled($elsewhere) wire:key="opt-{{ $mission->id }}-bus-{{ $bus->id }}">Bus {{ $bus->number }} · {{ $bus->capacity }} pl.{{ $bus->conveyor ? ' · '.$bus->conveyor->shortName() : '' }}{{ $elsewhere ? ' — pris' : '' }}</option>
                                        @endforeach
                                    </select>
                                    @error("mission.{$mission->id}.bus_id") <p class="mt-1 text-[12px] text-danger">{{ $message }}</p> @enderror
                                </div>

                                <div class="min-w-0 text-[13px]">
                                    @if ($mission->conveyor)
                                        <p class="truncate"><span class="text-ink-secondary">Convoyeur</span> <span class="font-medium">{{ $mission->conveyor->fullName() }}</span></p>
                                    @else
                                        <p class="font-medium text-warning">Pas de convoyeur</p>
                                    @endif
                                    <p class="truncate text-ink-secondary">Chauffeur {{ $mission->driver?->fullName() ?? '—' }}@if ($mission->device) · {{ $mission->device->label }}@endif</p>
                                </div>

                                <div class="flex items-center justify-end gap-3">
                                    @if ($mission->isFullyStaffed())
                                        <x-ui.badge tone="success">Prêt</x-ui.badge>
                                    @endif
                                    @if ($this->canManage())
                                        <button type="button" x-on:click="crew = ! crew" class="text-[12px] font-medium text-brand-text hover:underline" x-text="crew ? 'Fermer' : 'Changer l\'équipage'">Changer l'équipage</button>
                                    @endif
                                    @if ($mission->assignment_changes_count > 0)
                                        <button type="button" wire:click="history({{ $mission->id }})" class="text-[12px] font-medium text-ink-secondary hover:underline">Historique ({{ $mission->assignment_changes_count }})</button>
                                    @endif
                                </div>
                            </div>

                            {{-- Remplacement ponctuel de l'équipage pour ce départ (sans changer l'équipage habituel du bus). --}}
                            <div x-cloak x-show="crew" class="mt-3 grid gap-3 rounded-xl bg-fill-subtle p-3 sm:grid-cols-3">
                                @foreach ([
                                    'conveyor_id' => ['Convoyeur', $conveyors, fn ($staff) => $staff->fullName(), 'Aucun'],
                                    'driver_id' => ['Chauffeur (facultatif)', $drivers, fn ($staff) => $staff->fullName(), 'Aucun'],
                                    'device_id' => ['Terminal de scan (facultatif)', $devices, fn ($device) => $device->label, 'Téléphone du convoyeur'],
                                ] as $field => [$fieldLabel, $options, $optionLabel, $placeholder])
                                    <div wire:key="mission-{{ $mission->id }}-{{ $field }}">
                                        <label for="mission-{{ $mission->id }}-{{ $field }}" class="mb-1 block text-footnote font-medium text-ink-secondary">{{ $fieldLabel }}</label>
                                        <select id="mission-{{ $mission->id }}-{{ $field }}" wire:change="assign({{ $mission->id }}, '{{ $field }}', $event.target.value)" class="ui-field h-10 w-full cursor-pointer pl-3 text-[14px]">
                                            <option value="">{{ $placeholder }}</option>
                                            @foreach ($options as $option)
                                                @php $usedBy = $takenBy[$field][$option->id] ?? null; $elsewhere = $usedBy !== null && $usedBy['mission'] !== $mission->id; @endphp
                                                <option value="{{ $option->id }}" @selected($mission->{$field} === $option->id) @disabled($elsewhere) wire:key="opt-{{ $mission->id }}-{{ $field }}-{{ $option->id }}">{{ $optionLabel($option) }}{{ $elsewhere ? ' — pris' : '' }}</option>
                                            @endforeach
                                        </select>
                                        @error("mission.{$mission->id}.{$field}") <p class="mt-1 text-[12px] text-danger">{{ $message }}</p> @enderror
                                    </div>
                                @endforeach
                            </div>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>
        @endforeach
    @endif

    @if ($event)
        <x-ui.card>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-[17px] font-semibold tracking-tight">Bus de réserve</h2>
                    <p class="text-[13px] text-ink-secondary">Proposés au service technique en cas de panne (ST-05).</p>
                </div>
            </div>
            <ul class="mt-4 divide-y divide-hairline">
                @forelse ($reserves as $reserve)
                    <li wire:key="reserve-{{ $reserve->id }}" class="flex items-center justify-between py-2.5">
                        <span><span class="font-medium">Bus {{ $reserve->bus->number }}</span> <span class="text-ink-secondary">· {{ $reserve->waiting_place }}</span></span>
                        @if ($this->canManage())
                            <x-ui.button variant="ghost" size="sm" type="button" wire:click="removeReserve({{ $reserve->id }})">Retirer</x-ui.button>
                        @endif
                    </li>
                @empty
                    <li class="py-3 text-[14px] text-ink-tertiary">Aucun bus de réserve.</li>
                @endforelse
            </ul>
            @if ($this->canManage())
            <form wire:submit="addReserve" class="mt-4 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <x-ui.select label="Bus" name="reserveBusId" wire:model="reserveBusId" :options="$reserveOptions" placeholder="Choisir" />
                <x-ui.input label="Position d'attente" name="waitingPlace" wire:model="waitingPlace" placeholder="Parking P5 Ebimpé" />
                <x-ui.button variant="secondary">Ajouter</x-ui.button>
            </form>
            @endif
        </x-ui.card>
    @endif
    @if ($event)
        <x-ui.card>
            <h2 class="text-[17px] font-semibold tracking-tight">Équipes techniques mobilisées</h2>
            <p class="text-[13px] text-ink-secondary">Elles reçoivent les alertes de panne de l'événement (ST-01, ST-06).</p>
            <ul class="mt-4 divide-y divide-hairline">
                @forelse ($techAssignments as $assignment)
                    <li wire:key="team-assignment-{{ $assignment->id }}" class="flex items-center justify-between py-2.5">
                        <span>
                            <span class="font-medium">Équipe {{ $assignment->techTeam->code }}</span>
                            <span class="text-ink-secondary">· {{ $assignment->sector }} · {{ $assignment->techTeam->members->count() }} technicien(s)</span>
                            <x-ui.badge :tone="$assignment->techTeam->status->tone()" class="ml-1">{{ $assignment->techTeam->status->label() }}</x-ui.badge>
                        </span>
                        @if ($this->canManage())
                            <x-ui.button variant="ghost" size="sm" type="button" wire:click="removeTechTeam({{ $assignment->id }})">Retirer</x-ui.button>
                        @endif
                    </li>
                @empty
                    <li class="py-3 text-[14px] text-ink-tertiary">Aucune équipe mobilisée.</li>
                @endforelse
            </ul>
            @if ($this->canManage())
            <form wire:submit="addTechTeam" class="mt-4 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <x-ui.select label="Équipe" name="techTeamId" wire:model="techTeamId" :options="$teamOptions" placeholder="Choisir" />
                <x-ui.input label="Secteur" name="sector" wire:model="sector" placeholder="Secteur Nord" />
                <x-ui.button variant="secondary">Mobiliser</x-ui.button>
            </form>
            @endif
        </x-ui.card>
    @endif

    <x-ui.sheet model="showHistory" :title="'Historique des affectations'" :subtitle="$historyMission ? $historyMission->boardingPoint->commune.' · '.$historyMission->offer->label().' n° '.$historyMission->sequence.' · '.$historyMission->direction->label() : null">
        @if ($historyMission)
            <ol class="divide-y divide-separator overflow-hidden rounded-[var(--radius-card)] bg-surface text-[14px] ring-1 ring-hairline">
                @forelse ($historyMission->assignmentChanges as $change)
                    <li wire:key="change-{{ $change->id }}" class="px-4 py-3">
                        <div class="flex items-baseline justify-between gap-3">
                            <p class="font-medium">{{ $change->fieldLabel() }}</p>
                            <p class="shrink-0 text-[12px] text-ink-tertiary tabular-nums">{{ $change->created_at->translatedFormat('j M · H\hi') }}</p>
                        </div>
                        <p class="text-ink-secondary">
                            <span @class(['line-through' => $change->previous_label])>{{ $change->previous_label ?? 'Aucun' }}</span>
                            → <span class="font-medium text-ink">{{ $change->new_label ?? 'Retiré' }}</span>
                        </p>
                        <p class="text-[12px] text-ink-tertiary">par {{ $change->user?->name ?? 'le système' }}</p>
                    </li>
                @empty
                    <li class="px-4 py-3 text-ink-tertiary">Aucun changement.</li>
                @endforelse
            </ol>
        @endif
    </x-ui.sheet>
</div>
