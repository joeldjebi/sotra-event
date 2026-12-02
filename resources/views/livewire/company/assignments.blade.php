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

    {{-- Mode d'emploi : ce que la page attend, dans l'ordre. --}}
    <x-ui.card>
        <h2 class="text-[17px] font-semibold tracking-tight">Affecter un bus et un équipage à chaque départ</h2>
        <ol class="mt-3 grid gap-3 text-[14px] sm:grid-cols-3">
            <li class="flex gap-3">
                <span class="grid size-6 shrink-0 place-items-center rounded-full bg-brand text-[12px] font-semibold text-white">1</span>
                <span><span class="font-medium">Les départs viennent du <a href="{{ route('company.transport-plan') }}" class="text-brand-text hover:underline">Plan de transport</a></span><br><span class="text-ink-secondary">Une « mission » = un bus à faire partir d'un point, pour une offre (Standard n° 1, n° 2…), d'après les ventes.</span></span>
            </li>
            <li class="flex gap-3">
                <span class="grid size-6 shrink-0 place-items-center rounded-full bg-brand text-[12px] font-semibold text-white">2</span>
                <span><span class="font-medium">Pour chaque mission, choisissez</span><br><span class="text-ink-secondary">le bus, le chauffeur et le convoyeur (obligatoires), et le terminal de scan si le convoyeur n'utilise pas son téléphone. Enregistré dès le choix.</span></span>
            </li>
            <li class="flex gap-3">
                <span class="grid size-6 shrink-0 place-items-center rounded-full bg-brand text-[12px] font-semibold text-white">3</span>
                <span><span class="font-medium">Le convoyeur voit sa mission dans l'app pro</span><br><span class="text-ink-secondary">Aller et retour s'affectent séparément. Vous pouvez changer en cours de journée : chaque changement est gardé dans l'« Historique ».</span></span>
            </li>
        </ol>
        <div class="mt-4 flex flex-wrap gap-2 border-t border-hairline pt-4 text-[13px]">
            <span class="text-ink-secondary">Disponibles :</span>
            @foreach ($resources as [$label, $count, $url])
                <a href="{{ $url }}" wire:key="resource-{{ $loop->index }}" @class(['rounded-full px-2.5 py-0.5 font-medium hover:underline', 'bg-fill text-ink' => $count > 0, 'bg-danger-soft text-danger' => $count === 0 && $loop->index < 3, 'bg-fill text-ink-tertiary' => $count === 0 && $loop->index === 3])>{{ $label }}</a>
            @endforeach
        </div>
    </x-ui.card>

    @if (! $event)
        <x-ui.card padding="p-0"><x-ui.empty-state icon="bus" title="Aucun événement à affecter" description="Les événements acceptés ou en vente de votre compagnie apparaîtront ici." /></x-ui.card>
    @elseif ($total === 0)
        <x-ui.card padding="p-0">
            <x-ui.empty-state icon="route" title="Aucune mission {{ mb_strtolower($directionLabel) }} pour cet événement" description="Générez d'abord les missions depuis le Plan de transport : le nombre de bus par point découle des ventes.">
                <x-ui.button :href="route('company.transport-plan')">Plan de transport</x-ui.button>
            </x-ui.empty-state>
        </x-ui.card>
    @else
        {{-- Avancement --}}
        <x-ui.card>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-[17px] font-semibold tracking-tight">{{ $staffed }} / {{ $total }} missions {{ mb_strtolower($directionLabel) }} prêtes</p>
                    @if ($staffed < $total)
                        <p class="text-[13px] text-ink-secondary">
                            Reste à choisir :
                            {{ implode(' · ', array_keys($missing)) }}
                        </p>
                    @else
                        <p class="text-[13px] text-success">Tous les départs ont un bus, un chauffeur et un convoyeur.</p>
                    @endif
                </div>
                <x-ui.segmented label="Afficher">
                    <x-ui.segment :active="! $incompleteOnly" wire:click="$set('incompleteOnly', false)">Toutes</x-ui.segment>
                    <x-ui.segment :active="$incompleteOnly" wire:click="$set('incompleteOnly', true)">À compléter</x-ui.segment>
                </x-ui.segmented>
            </div>
            <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-fill">
                <div class="h-full rounded-full {{ $staffed === $total ? 'bg-success' : 'bg-brand' }}" style="width: {{ $total ? round($staffed / $total * 100) : 0 }}%"></div>
            </div>
        </x-ui.card>

        @if ($missionsByPoint->isEmpty())
            <x-ui.card><p class="text-[14px] text-ink-secondary">Rien à compléter : toutes les missions {{ mb_strtolower($directionLabel) }} sont prêtes.</p></x-ui.card>
        @endif

        @foreach ($missionsByPoint as $pointLabel => $missions)
            <section wire:key="point-{{ $pointLabel }}" class="space-y-3">
                <h3 class="px-1 text-[15px] font-semibold">
                    {{ $pointLabel }}
                    <span class="font-normal text-ink-secondary">· {{ $missions->count() }} mission(s)</span>
                </h3>

                @foreach ($missions as $mission)
                    @php
                        $missingFields = collect(['bus_id' => 'bus', 'driver_id' => 'chauffeur', 'conveyor_id' => 'convoyeur'])->filter(fn ($label, $field) => $mission->{$field} === null);
                    @endphp
                    <x-ui.card wire:key="mission-{{ $mission->id }}" padding="p-4 sm:p-5">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="text-[16px] font-semibold">Mission {{ $mission->offer->label() }} n° {{ $mission->sequence }}</p>
                                <p class="text-[13px] text-ink-secondary">
                                    {{ $directionLabel }} · départ {{ $mission->planned_departure_at->format('H\hi') }}
                                    · @if ($mission->direction->value === 'aller') {{ $mission->outbound_passes_count }} passager(s) prévu(s) / {{ $mission->seats }} places @else {{ $mission->seats }} places @endif
                                </p>
                            </div>
                            <div class="flex items-center gap-2">
                                @if ($missingFields->isEmpty())
                                    <x-ui.badge tone="success">Prête</x-ui.badge>
                                @else
                                    <x-ui.badge tone="warning">Manque : {{ $missingFields->implode(', ') }}</x-ui.badge>
                                @endif
                                @if ($mission->assignment_changes_count > 0)
                                    <button type="button" wire:click="history({{ $mission->id }})" class="text-[12px] font-medium text-brand-text hover:underline">Historique ({{ $mission->assignment_changes_count }})</button>
                                @endif
                            </div>
                        </div>

                        <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            @foreach ([
                                'bus_id' => ['Bus', $buses, fn ($bus) => 'Bus '.$bus->number.' · '.$bus->capacity.' places', 'Choisir un bus', null],
                                'driver_id' => ['Chauffeur', $drivers, fn ($staff) => $staff->fullName(), 'Choisir un chauffeur', null],
                                'conveyor_id' => ['Convoyeur', $conveyors, fn ($staff) => $staff->fullName(), 'Choisir un convoyeur', 'Scanne les Pass et signale les étapes dans l\'app pro.'],
                                'device_id' => ['Terminal de scan (facultatif)', $devices, fn ($device) => $device->label, 'Son téléphone', 'PDA de la compagnie, sinon le téléphone du convoyeur.'],
                            ] as $field => [$fieldLabel, $options, $optionLabel, $placeholder, $hint])
                                <div wire:key="mission-{{ $mission->id }}-{{ $field }}" class="space-y-1.5">
                                    <label for="mission-{{ $mission->id }}-{{ $field }}" class="block px-0.5 text-footnote font-medium text-ink-secondary">{{ $fieldLabel }}</label>
                                    <select id="mission-{{ $mission->id }}-{{ $field }}" wire:change="assign({{ $mission->id }}, '{{ $field }}', $event.target.value)" @disabled(! $this->canManage())
                                            @class(['ui-field h-11 w-full cursor-pointer pl-3.5', 'ring-2 ring-warning/60' => $field !== 'device_id' && $mission->{$field} === null])>
                                        <option value="">{{ $placeholder }}</option>
                                        @foreach ($options as $option)
                                            @php $usedBy = $takenBy[$field][$option->id] ?? null; @endphp
                                            <option value="{{ $option->id }}" @selected($mission->{$field} === $option->id) @disabled($usedBy !== null && $usedBy['mission'] !== $mission->id) wire:key="opt-{{ $mission->id }}-{{ $field }}-{{ $option->id }}">
                                                {{ $optionLabel($option) }}@if ($usedBy !== null && $usedBy['mission'] !== $mission->id) — déjà sur {{ $usedBy['label'] }}@endif
                                            </option>
                                        @endforeach
                                    </select>
                                    @error("mission.{$mission->id}.{$field}")
                                        <p class="px-0.5 text-footnote text-danger">{{ $message }}</p>
                                    @else
                                        @if ($options->isEmpty() && $field !== 'device_id')
                                            <p class="px-0.5 text-footnote text-danger">Aucun disponible : ajoutez-en d'abord.</p>
                                        @elseif ($hint)
                                            <p class="px-0.5 text-footnote text-ink-tertiary">{{ $hint }}</p>
                                        @endif
                                    @enderror
                                </div>
                            @endforeach
                        </div>
                    </x-ui.card>
                @endforeach
            </section>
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
