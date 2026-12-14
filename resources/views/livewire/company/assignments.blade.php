<div class="space-y-6">
    {{-- En-tête : événement, avancement des deux sens, accès à la flotte. --}}
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="w-full sm:w-96"><x-ui.select label="Événement" name="eventId" wire:model.live="eventId" :options="$eventOptions" placeholder="Choisir un événement" /></div>
        <div class="flex flex-wrap items-center gap-3">
            @if ($event)
                @foreach ($progress as $value => $item)
                    <span wire:key="progress-{{ $value }}" @class(['rounded-full px-3 py-1 text-[13px] font-medium', 'bg-success-soft text-success' => $item['total'] > 0 && $item['ready'] === $item['total'], 'bg-warning-soft text-warning' => $item['ready'] < $item['total'], 'bg-fill text-ink-secondary' => $item['total'] === 0])>
                        {{ $item['label'] }} · {{ $item['ready'] }} / {{ $item['total'] }} prêts
                    </span>
                @endforeach
            @endif
            <x-ui.button variant="secondary" :href="route('company.conveyors', ['evenement' => $eventId])" icon="users">Affecter les convoyeurs</x-ui.button>
            <x-ui.button variant="secondary" :href="route('company.assignments.fleet')" icon="bus">Flotte et équipages</x-ui.button>
        </div>
    </div>

    @if (! $event)
        <x-ui.card padding="p-0"><x-ui.empty-state icon="bus" title="Aucun événement à affecter" description="Les événements acceptés ou en vente de votre compagnie apparaîtront ici." /></x-ui.card>
    @else
        {{-- Étape 1 : départs de cet événement (générés d'après les ventes). --}}
        @can('operations.view')
            <livewire:company.transport-plan :event-id="$event->id" :key="'plan-'.$event->id" />
        @endcan

        {{-- Étape 2 : bus et convoyeurs. --}}
        <div class="flex items-center gap-2 pt-2">
            <span class="grid size-6 place-items-center rounded-full bg-brand text-[12px] font-semibold text-white">2</span>
            <h2 class="text-[17px] font-semibold tracking-tight">Bus et convoyeurs</h2>
            <p class="text-[13px] text-ink-secondary">· choisissez le bus de chaque départ : son convoyeur habituel le suit</p>
        </div>

        <x-ui.segmented label="Rubrique">
            <x-ui.segment :active="$tab === 'aller'" wire:click="$set('direction', 'aller')">Départs aller</x-ui.segment>
            <x-ui.segment :active="$tab === 'retour'" wire:click="$set('direction', 'retour')">Départs retour</x-ui.segment>
            <x-ui.segment :active="$tab === 'reserve'" wire:click="$set('direction', 'reserve')">Réserve et dépannage</x-ui.segment>
        </x-ui.segmented>

        @if ($tab === 'reserve')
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

        @elseif ($total === 0)
            <x-ui.card padding="p-0">
                <x-ui.empty-state icon="route" title="Aucun départ {{ mb_strtolower($directionLabel) }} pour cet événement" description="Cliquez d'abord sur « Générer les départs » à l'étape 1 ci-dessus : le nombre de bus par itinéraire découle des ventes." />
            </x-ui.card>
        @else
            {{-- Barre d'actions --}}
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-3">
                    @if ($this->canManage() && $withoutBus > 0)
                        <x-ui.button type="button" wire:click="autoAssign" wire:loading.attr="disabled" icon="bus">Affecter automatiquement ({{ $withoutBus }} sans bus)</x-ui.button>
                    @endif
                    <p class="text-[13px] text-ink-secondary">Choisissez le bus : son convoyeur et son chauffeur habituels se remplissent seuls.</p>
                </div>
                <x-ui.segmented label="Afficher">
                    <x-ui.segment :active="! $incompleteOnly" wire:click="$set('incompleteOnly', false)">Tous</x-ui.segment>
                    <x-ui.segment :active="$incompleteOnly" wire:click="$set('incompleteOnly', true)">À compléter</x-ui.segment>
                </x-ui.segmented>
            </div>

            @if ($busesWithCrew === 0)
                <x-ui.alert tone="warning">Aucun bus n'a encore de convoyeur habituel : réglez-les une fois pour toutes dans <a href="{{ route('company.assignments.fleet') }}" class="font-medium underline">Flotte et équipages</a> (colonne « Convoyeur habituel »).</x-ui.alert>
            @endif

            @if ($missionsByPoint->isEmpty())
                <x-ui.card><p class="text-[14px] text-ink-secondary">Rien à compléter : tous les départs {{ mb_strtolower($directionLabel) }} sont prêts.</p></x-ui.card>
            @endif

            @foreach ($missionsByPoint as $itinerary => $missions)
                <section wire:key="itinerary-{{ $itinerary }}" class="space-y-2">
                    <h3 class="px-1 text-[15px] font-semibold">{{ $itinerary }} <span class="font-normal text-ink-secondary">· {{ $missions->count() }} départ(s)</span></h3>
                    <x-ui.table>
                        <x-slot:head>
                            <th>Départ</th>
                            <th class="text-right">Passagers</th>
                            <th>Bus</th>
                            <th>Convoyeur</th>
                            <th>Chauffeur</th>
                            <th>Terminal</th>
                            <th>État</th>
                        </x-slot:head>
                        @foreach ($missions as $mission)
                            <tr wire:key="mission-{{ $mission->id }}">
                                <td class="whitespace-nowrap">
                                    <p class="font-medium tabular-nums">{{ $mission->planned_departure_at->format('H\hi') }}</p>
                                    <p class="text-[12px] text-ink-secondary">{{ $mission->offer->label() }} n° {{ $mission->sequence }}</p>
                                </td>
                                <td class="text-right whitespace-nowrap tabular-nums">
                                    @if ($mission->direction->value === 'aller') {{ $mission->outbound_passes_count }} / {{ $mission->seats }} @else {{ $mission->seats }} pl. @endif
                                </td>
                                @foreach ([
                                    'bus_id' => [$buses, fn ($bus) => 'Bus '.$bus->number.' · '.$bus->capacity.' pl.', 'Choisir un bus', true],
                                    'conveyor_id' => [$conveyors, fn ($staff) => $staff->fullName(), 'Choisir', true],
                                    'driver_id' => [$drivers, fn ($staff) => $staff->fullName(), 'Aucun', false],
                                    'device_id' => [$devices, fn ($device) => $device->label, 'Son téléphone', false],
                                ] as $field => [$options, $optionLabel, $placeholder, $required])
                                    <td @class(['min-w-44' => $field !== 'device_id', 'min-w-36' => $field === 'device_id']) wire:key="mission-{{ $mission->id }}-{{ $field }}">
                                        <select wire:change="assign({{ $mission->id }}, '{{ $field }}', $event.target.value)" aria-label="{{ ['bus_id' => 'Bus', 'conveyor_id' => 'Convoyeur', 'driver_id' => 'Chauffeur', 'device_id' => 'Terminal'][$field] }} du départ {{ $mission->planned_departure_at->format('H\hi') }} {{ $mission->offer->label() }} n° {{ $mission->sequence }}" @disabled(! $this->canManage())
                                                @class(['ui-field h-9 w-full cursor-pointer rounded-[9px] px-2.5 text-[13px]', 'ring-2 ring-warning/60' => $required && $mission->{$field} === null])>
                                            <option value="">{{ $placeholder }}</option>
                                            @foreach ($options as $option)
                                                @php $usedBy = $takenBy[$field][$option->id] ?? null; $elsewhere = $usedBy !== null && $usedBy['mission'] !== $mission->id; @endphp
                                                <option value="{{ $option->id }}" @selected($mission->{$field} === $option->id) @disabled($elsewhere) wire:key="opt-{{ $mission->id }}-{{ $field }}-{{ $option->id }}">{{ $optionLabel($option) }}{{ $elsewhere ? ' — pris' : '' }}</option>
                                            @endforeach
                                        </select>
                                        @error("mission.{$mission->id}.{$field}") <p class="mt-1 max-w-56 text-[11px] text-danger">{{ $message }}</p> @enderror
                                    </td>
                                @endforeach
                                <td class="whitespace-nowrap">
                                    @if ($mission->isFullyStaffed())
                                        <x-ui.badge tone="success">Prêt</x-ui.badge>
                                    @else
                                        <x-ui.badge tone="warning">{{ $mission->bus_id === null ? 'Bus à choisir' : 'Convoyeur à choisir' }}</x-ui.badge>
                                    @endif
                                    @if ($mission->assignment_changes_count > 0)
                                        <button type="button" wire:click="history({{ $mission->id }})" class="mt-1 block text-[12px] font-medium text-brand-text hover:underline">Historique ({{ $mission->assignment_changes_count }})</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </section>
            @endforeach
        @endif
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
