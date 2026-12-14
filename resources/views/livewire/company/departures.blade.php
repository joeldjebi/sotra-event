<div class="space-y-6">
    {{-- 1. Événement --}}
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="w-full sm:w-[28rem]"><x-ui.select label="Événement" name="eventId" wire:model.live="eventId" :options="$eventOptions" placeholder="Choisir un événement" /></div>
        @if ($event && $this->canManage())
            <x-ui.button type="button" wire:click="create" icon="route">Nouveau départ</x-ui.button>
        @endif
    </div>

    @if (! $event)
        <x-ui.card padding="p-0"><x-ui.empty-state icon="route" title="Aucun événement à préparer" description="Les événements acceptés ou en vente apparaîtront ici." /></x-ui.card>
    @else
        <x-ui.alert tone="info">
            Un départ = <strong>un convoyeur</strong>, un chauffeur (facultatif), <strong>un bus</strong>, <strong>un point de montée</strong> et une heure.
            Cochez « Avec retour » pour créer le retour avec le même équipage. Le convoyeur voit aussitôt ses missions dans l'app pro.
        </x-ui.alert>

        <x-ui.table>
            <x-slot:head>
                <th>Départ</th>
                <th>Sens</th>
                <th>Point de montée</th>
                <th>Bus</th>
                <th>Convoyeur</th>
                <th>Chauffeur</th>
                <th>Statut</th>
                <th class="text-right">Actions</th>
            </x-slot:head>
            @forelse ($missions as $mission)
                <tr wire:key="departure-{{ $mission->id }}">
                    <td class="whitespace-nowrap font-medium tabular-nums">{{ $mission->planned_departure_at->translatedFormat('D j M · H\hi') }}</td>
                    <td>{{ $mission->direction->label() }}</td>
                    <td>{{ $mission->boardingPoint->commune }} <span class="text-ink-secondary">· {{ $mission->boardingPoint->place }}</span></td>
                    <td class="whitespace-nowrap">{{ $mission->bus ? 'Bus '.$mission->bus->number : '—' }} <span class="text-ink-secondary">· {{ $mission->offer->label() }}</span></td>
                    <td>{{ $mission->conveyor?->fullName() ?? '—' }}</td>
                    <td>{{ $mission->driver?->fullName() ?? '—' }}</td>
                    <td><x-ui.badge :tone="$mission->status->tone()">{{ $mission->status->label() }}</x-ui.badge></td>
                    <td class="whitespace-nowrap text-right">
                        @if ($this->canManage() && $mission->status === \App\Enums\MissionStatus::Planned)
                            <x-ui.button variant="ghost" size="sm" type="button" wire:click="delete({{ $mission->id }})" wire:confirm="Supprimer ce départ ? Le convoyeur ne le verra plus dans l'app.">Supprimer</x-ui.button>
                            <x-ui.button variant="secondary" size="sm" type="button" wire:click="edit({{ $mission->id }})">Modifier</x-ui.button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">
                    <x-ui.empty-state icon="route" title="Aucun départ pour cet événement" description="Cliquez sur « Nouveau départ » : convoyeur, chauffeur, bus, point de montée et heure.">
                        @if ($this->canManage())
                            <x-ui.button type="button" wire:click="create">Nouveau départ</x-ui.button>
                        @endif
                    </x-ui.empty-state>
                </td></tr>
            @endforelse
        </x-ui.table>

        {{-- Facultatif : réserve et service technique --}}
        <details class="group rounded-[var(--radius-card)] bg-surface ring-1 ring-hairline">
            <summary class="cursor-pointer px-5 py-4 text-[15px] font-semibold">Facultatif · bus de réserve et équipes techniques</summary>
            <div class="grid gap-6 px-5 pb-5 lg:grid-cols-2">
                <div>
                    <h2 class="text-[15px] font-semibold">Bus de réserve</h2>
                    <p class="text-[13px] text-ink-secondary">Proposés au service technique en cas de panne.</p>
                    <ul class="mt-3 divide-y divide-hairline">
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
                        <form wire:submit="addReserve" class="mt-3 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                            <x-ui.select label="Bus" name="reserveBusId" wire:model="reserveBusId" :options="$reserveOptions" placeholder="Choisir" />
                            <x-ui.input label="Position d'attente" name="waitingPlace" wire:model="waitingPlace" placeholder="Parking P5 Ebimpé" />
                            <x-ui.button variant="secondary">Ajouter</x-ui.button>
                        </form>
                    @endif
                </div>
                <div>
                    <h2 class="text-[15px] font-semibold">Équipes techniques mobilisées</h2>
                    <p class="text-[13px] text-ink-secondary">Elles reçoivent les alertes de panne de l'événement.</p>
                    <ul class="mt-3 divide-y divide-hairline">
                        @forelse ($techAssignments as $assignment)
                            <li wire:key="team-assignment-{{ $assignment->id }}" class="flex items-center justify-between py-2.5">
                                <span>
                                    <span class="font-medium">Équipe {{ $assignment->techTeam->code }}</span>
                                    <span class="text-ink-secondary">· {{ $assignment->sector }} · {{ $assignment->techTeam->members->count() }} technicien(s)</span>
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
                        <form wire:submit="addTechTeam" class="mt-3 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                            <x-ui.select label="Équipe" name="techTeamId" wire:model="techTeamId" :options="$teamOptions" placeholder="Choisir" />
                            <x-ui.input label="Secteur" name="sector" wire:model="sector" placeholder="Secteur Nord" />
                            <x-ui.button variant="secondary">Mobiliser</x-ui.button>
                        </form>
                    @endif
                </div>
            </div>
        </details>
    @endif

    {{-- Formulaire : convoyeur → chauffeur → bus → point de montée → heure --}}
    <x-ui.sheet model="showForm" :title="$editingId ? 'Modifier le départ' : 'Nouveau départ'">
        <form id="departure-form" wire:submit="save" class="space-y-4">
            <x-ui.select label="1. Convoyeur" name="conveyor_id" wire:model.live="conveyor_id" :options="$conveyorOptions" placeholder="Choisir le convoyeur" hint="Son bus habituel et son chauffeur sont proposés automatiquement." />
            <x-ui.select label="2. Chauffeur (facultatif)" name="driver_id" wire:model="driver_id" :options="$driverOptions" placeholder="Aucun chauffeur" />
            <x-ui.select label="3. Bus" name="bus_id" wire:model="bus_id" :options="$busOptions" placeholder="Choisir le bus" hint="La gamme du bus donne l'offre du départ (Standard, Premium…)." />
            <x-ui.select label="4. Point de montée" name="boarding_point_id" wire:model.live="boarding_point_id" :options="$pointOptions" placeholder="Choisir le point de montée" :disabled="$editingId !== null" />
            <x-ui.input label="5. Heure de départ" name="departure_at" type="datetime-local" wire:model="departure_at" />
            @if ($editingId === null)
                <x-ui.checkbox label="Avec retour" description="Crée aussi le départ retour, avec le même convoyeur, chauffeur et bus." wire:model.live="with_return" />
                @if ($with_return)
                    <x-ui.input label="Heure du retour" name="return_at" type="datetime-local" wire:model="return_at" />
                @endif
            @endif
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="departure-form">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
</div>
