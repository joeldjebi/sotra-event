<div class="space-y-6">
    {{-- Événement et bilan --}}
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="w-full sm:w-96"><x-ui.select label="Événement" name="eventId" wire:model.live="eventId" :options="$eventOptions" placeholder="Choisir un événement" /></div>
        <div class="flex flex-wrap gap-2">
            <x-ui.button variant="secondary" :href="route('company.staff')" icon="id-card">Ajouter un convoyeur</x-ui.button>
            <x-ui.button variant="secondary" :href="route('company.assignments', ['evenement' => $eventId])" icon="bus">Bus des départs</x-ui.button>
        </div>
    </div>

    @if (! $event)
        <x-ui.card padding="p-0"><x-ui.empty-state icon="users" title="Aucun événement à préparer" description="Les événements acceptés ou en vente apparaîtront ici." /></x-ui.card>
    @elseif ($summary['outbound_total'] + $summary['return_total'] === 0)
        <x-ui.card padding="p-0">
            <x-ui.empty-state icon="route" title="Aucun départ pour cet événement" description="Générez d'abord les départs (Plan de transport et affectations, étape 1) : ils dépendent des ventes.">
                <x-ui.button :href="route('company.assignments', ['evenement' => $event->id])">Générer les départs</x-ui.button>
            </x-ui.empty-state>
        </x-ui.card>
    @else
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            @foreach ([
                ['Départs aller sans convoyeur', $summary['outbound_missing'], $summary['outbound_total']],
                ['Départs retour sans convoyeur', $summary['return_missing'], $summary['return_total']],
            ] as [$label, $missing, $total])
                <div wire:key="summary-{{ $loop->index }}" @class(['rounded-[var(--radius-card)] p-4 ring-1', 'bg-success-soft ring-success/20' => $missing === 0, 'bg-warning-soft ring-warning/20' => $missing > 0])>
                    <p class="text-[13px] text-ink-secondary">{{ $label }}</p>
                    <p class="font-rounded text-[28px] leading-tight font-semibold tabular-nums">{{ $missing }} <span class="text-[15px] font-normal text-ink-secondary">/ {{ $total }}</span></p>
                    <p class="text-[13px]">{{ $missing === 0 ? 'Tous les départs ont un convoyeur.' : 'À compléter ci-dessous.' }}</p>
                </div>
            @endforeach
            <div class="rounded-[var(--radius-card)] bg-surface p-4 ring-1 ring-hairline">
                <p class="text-[13px] text-ink-secondary">Convoyeurs libres</p>
                <p class="font-rounded text-[28px] leading-tight font-semibold tabular-nums">{{ $summary['free'] }} <span class="text-[15px] font-normal text-ink-secondary">/ {{ $summary['conveyors'] }}</span></p>
                <p class="text-[13px]">Sans aucun départ sur cet événement.</p>
            </div>
        </div>

        <x-ui.alert tone="info">
            Pour chaque convoyeur, choisissez <strong>son départ aller</strong> et <strong>son départ retour</strong>. C'est enregistré tout de suite et le convoyeur voit sa mission dans l'app pro.
            Choisir un départ qui a déjà un convoyeur le remplace : l'ancien redevient libre. Chaque changement est gardé dans l'historique.
        </x-ui.alert>

        {{-- Filtres --}}
        <div class="flex flex-wrap items-center gap-4">
            <x-ui.search wire:model.live.debounce.300ms="search" placeholder="Nom ou téléphone du convoyeur" />
            <label class="inline-flex items-center gap-2 text-[14px]">
                <input type="checkbox" wire:model.live="freeOnly" class="size-4 rounded accent-[var(--color-brand)]">
                Seulement ceux qui ont un départ à recevoir
            </label>
        </div>

        <x-ui.table>
            <x-slot:head>
                <th>Convoyeur</th>
                <th>Départ aller</th>
                <th>Départ retour</th>
            </x-slot:head>
            @forelse ($rows as $row)
                @php($staff = $row['staff'])
                <tr wire:key="conveyor-{{ $staff->id }}">
                    <td class="min-w-48">
                        <p class="font-medium">{{ $staff->fullName() }}</p>
                        <p class="font-mono text-[12px] text-ink-secondary">{{ $staff->phone }}</p>
                        @if ($usualBuses->has($staff->id))
                            <p class="text-[12px] text-ink-tertiary">Bus habituel {{ $usualBuses[$staff->id] }}</p>
                        @endif
                    </td>
                    @foreach (['aller' => 'outbound', 'retour' => 'return'] as $direction => $key)
                        <td class="min-w-80" wire:key="conveyor-{{ $staff->id }}-{{ $direction }}">
                            <select wire:change="assign({{ $staff->id }}, '{{ $direction }}', $event.target.value)" @disabled(! $this->canManage())
                                    aria-label="Départ {{ $direction }} de {{ $staff->fullName() }}"
                                    @class(['ui-field h-10 w-full cursor-pointer rounded-[10px] px-3 text-[14px]', 'text-ink-tertiary' => $row[$key] === null])>
                                <option value="">— Pas de départ {{ $direction }} —</option>
                                @foreach ($options[$direction] as $missionId => $option)
                                    <option value="{{ $missionId }}" @selected($row[$key]?->id === $missionId) wire:key="opt-{{ $staff->id }}-{{ $direction }}-{{ $missionId }}">
                                        {{ $option['label'] }}{{ $option['conveyor_id'] !== null && $option['conveyor_id'] !== $staff->id ? ' — déjà : '.$option['conveyor'] : '' }}
                                    </option>
                                @endforeach
                            </select>
                            @if ($row[$key])
                                <p class="mt-1 text-[12px] text-success">Affecté</p>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="3"><x-ui.empty-state icon="users" title="Aucun convoyeur" description="Ajoutez vos convoyeurs dans Chauffeurs & convoyeurs (nom, téléphone, mot de passe envoyé par SMS)." /></td></tr>
            @endforelse
        </x-ui.table>

        {{-- Départs encore sans convoyeur --}}
        @if ($summary['outbound_missing'] + $summary['return_missing'] > 0)
            <x-ui.card>
                <h2 class="text-[17px] font-semibold">Départs encore sans convoyeur</h2>
                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    @foreach (['aller' => 'Aller', 'retour' => 'Retour'] as $direction => $label)
                        <div wire:key="missing-{{ $direction }}">
                            <p class="text-[13px] font-semibold text-ink-secondary">{{ $label }} ({{ count($unstaffed[$direction]) }})</p>
                            <ul class="mt-1 space-y-1 text-[14px]">
                                @forelse ($unstaffed[$direction] as $label)
                                    <li wire:key="missing-{{ $direction }}-{{ $loop->index }}">{{ $label }}</li>
                                @empty
                                    <li class="text-ink-tertiary">Aucun.</li>
                                @endforelse
                            </ul>
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
        @endif
    @endif
</div>
