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
            <x-ui.empty-state icon="route" title="Plan de transport non généré" description="Les missions sont générées depuis le Plan de transport : le nombre de bus par point découle des ventes.">
                <x-ui.button :href="route('company.transport-plan')">Plan de transport</x-ui.button>
            </x-ui.empty-state>
        </x-ui.card>
    @else
        <div class="flex items-center gap-3">
            <x-ui.badge :tone="$staffed === $total ? 'success' : 'warning'">{{ $staffed }} / {{ $total }} missions complètes</x-ui.badge>
            <p class="text-[13px] text-ink-secondary">Chaque choix est enregistré immédiatement et historisé. Un bus, un convoyeur : un bus ou un membre d'équipage ne peut être que sur une mission {{ $direction }}. L'affectation peut changer dans la journée ; le convoyeur voit aussitôt sa nouvelle mission dans l'app pro.</p>
        </div>

        @foreach ($missionsByPoint as $pointLabel => $missions)
            <x-ui.table wire:key="point-{{ $loop->index }}">
                <x-slot:head>
                    <th>{{ $pointLabel }}</th>
                    <th>Départ</th>
                    <th>Passagers</th>
                    <th>Bus</th>
                    <th>Chauffeur</th>
                    <th>Convoyeur</th>
                    <th>Terminal</th>
                </x-slot:head>
                @foreach ($missions as $mission)
                    <tr wire:key="mission-{{ $mission->id }}">
                        <td class="whitespace-nowrap">
                            <p class="font-medium">{{ $mission->offer->label() }} n° {{ $mission->sequence }}</p>
                            @if ($mission->isFullyStaffed())
                                <x-ui.badge tone="success">Prête</x-ui.badge>
                            @else
                                <x-ui.badge tone="warning">À compléter</x-ui.badge>
                            @endif
                            @if ($mission->assignment_changes_count > 0)
                                <button type="button" wire:click="history({{ $mission->id }})" class="mt-1 block text-[12px] font-medium text-brand-text hover:underline">Historique ({{ $mission->assignment_changes_count }})</button>
                            @endif
                        </td>
                        <td class="tabular-nums whitespace-nowrap">{{ $mission->planned_departure_at->format('H\hi') }}</td>
                        <td class="tabular-nums whitespace-nowrap">
                            @if ($mission->direction->value === 'aller')
                                {{ $mission->outbound_passes_count }} / {{ $mission->seats }}
                            @else
                                <span class="text-ink-secondary">{{ $mission->seats }} places</span>
                            @endif
                        </td>
                        @foreach ([
                            'bus_id' => [$buses, fn ($bus) => 'Bus '.$bus->number.' · '.$bus->capacity.' pl.'],
                            'driver_id' => [$drivers, fn ($staff) => $staff->shortName()],
                            'conveyor_id' => [$conveyors, fn ($staff) => $staff->shortName()],
                            'device_id' => [$devices, fn ($device) => $device->label],
                        ] as $field => [$options, $label])
                            <td class="min-w-36">
                                <select wire:change="assign({{ $mission->id }}, '{{ $field }}', $event.target.value)" aria-label="{{ $field }}" @disabled(! $this->canManage())
                                        class="ui-field h-9 w-full rounded-[9px] bg-field px-2.5 text-[13px] ring-1 ring-inset ring-hairline focus:ring-2 focus:ring-brand focus:outline-none">
                                    <option value="">—</option>
                                    @foreach ($options as $option)
                                        <option value="{{ $option->id }}" @selected($mission->{$field} === $option->id) wire:key="opt-{{ $mission->id }}-{{ $field }}-{{ $option->id }}">{{ $label($option) }}</option>
                                    @endforeach
                                </select>
                                @error("mission.{$mission->id}.{$field}") <p class="mt-1 text-[11px] text-danger">{{ $message }}</p> @enderror
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </x-ui.table>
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
