<div class="space-y-6">
    {{-- Le plan en trois étapes, pour chaque événement (rappel masqué quand le plan est intégré à la page d'affectation). --}}
    @unless ($embedded)
    <div class="grid gap-3 sm:grid-cols-3">
        @foreach ([
            ['1', 'Capacité', 'Nombre de bus et places par bus de chaque offre, vers J-2 : la vente s\'arrête quand la capacité est atteinte.'],
            ['2', 'Départs', 'Bus nécessaires par point, offre et sens d\'après les Pass vendus : « Générer les départs ».'],
            ['3', 'Bus et convoyeurs', 'Un bus (et son convoyeur habituel) pour chaque départ, dans « Bus & affectations ».'],
        ] as [$number, $title, $text])
            <div wire:key="step-help-{{ $number }}" class="flex gap-3 rounded-[var(--radius-card)] bg-surface p-4 ring-1 ring-hairline">
                <span class="grid size-7 shrink-0 place-items-center rounded-full bg-brand text-[13px] font-semibold text-white">{{ $number }}</span>
                <div>
                    <p class="text-[15px] font-semibold">{{ $title }}</p>
                    <p class="text-[13px] text-ink-secondary">{{ $text }}</p>
                </div>
            </div>
        @endforeach
    </div>
    @endunless

    @forelse ($events as $event)
        @php
            $plannable = in_array($event->id, $plannableIds, true);
            $rows = $planRows[$event->id] ?? [];
            $generated = collect($rows)->sum('outbound_missions') + collect($rows)->sum('return_missions');
            $ready = $readiness[$event->id];
        @endphp
        <x-ui.card wire:key="plan-{{ $event->id }}" padding="p-0">
            {{-- En-tête de l'événement --}}
            @unless ($embedded)
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-hairline px-6 py-5">
                <div>
                    <h2 class="text-title-3">{{ $event->name }}</h2>
                    <p class="text-[13px] text-ink-secondary">{{ $event->venue->name }} · {{ $event->starts_at->translatedFormat('l j F Y, H\hi') }}
                        @if ($event->estimated_passes) · {{ number_format($event->estimated_passes, 0, ',', ' ') }} Pass estimés @endif</p>
                </div>
                <x-ui.badge :tone="$event->status->tone()">{{ $event->status->label() }}</x-ui.badge>
            </div>
            @endunless

            {{-- Étape « Capacité » : masquée dans la page « Plan de transport et affectations » (réglée par ACCES TRANS
                 dans l'éditeur d'événement ou par les lignes par défaut de la compagnie ; sans capacité, vente sans limite). --}}
            @unless ($embedded)
            <form wire:submit="save({{ $event->id }})" class="border-b border-hairline px-6 py-5">
                <div class="mb-3 flex items-center gap-2">
                    <span class="grid size-6 place-items-center rounded-full bg-brand text-[12px] font-semibold text-white">1</span>
                    <h3 class="text-[16px] font-semibold">Capacité</h3>
                    <p class="text-[13px] text-ink-secondary">· tant qu'elle n'est pas fixée, l'offre se vend sans limite de places</p>
                </div>
                <div class="overflow-x-auto rounded-[var(--radius-card)] ring-1 ring-hairline">
                    <table class="ui-table ui-table--compact">
                        <thead>
                            <tr><th>Offre</th><th>Bus</th><th>Places par bus</th><th class="text-right">Capacité</th><th class="text-right">Flotte disponible</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($event->offers as $offer)
                                @php($available = $fleet[$offer->offer->value] ?? null)
                                <tr wire:key="offer-row-{{ $offer->id }}" class="[&>td]:!align-top">
                                    <td class="font-medium">{{ $offer->offer->label() }}</td>
                                    <td class="w-36">
                                        <input type="number" min="1" wire:model.live.debounce.400ms="capacity.{{ $offer->id }}.bus_count" @disabled(! $this->canManage()) aria-label="Nombre de bus {{ $offer->offer->label() }}" class="ui-field h-10 px-3" @error("capacity.{$offer->id}.bus_count") aria-invalid="true" @enderror>
                                        @error("capacity.{$offer->id}.bus_count") <p class="mt-1 text-[12px] text-danger">{{ $message }}</p> @enderror
                                    </td>
                                    <td class="w-36">
                                        <input type="number" min="10" wire:model.live.debounce.400ms="capacity.{{ $offer->id }}.seats_per_bus" @disabled(! $this->canManage()) aria-label="Places par bus {{ $offer->offer->label() }}" class="ui-field h-10 px-3" @error("capacity.{$offer->id}.seats_per_bus") aria-invalid="true" @enderror>
                                        @error("capacity.{$offer->id}.seats_per_bus") <p class="mt-1 text-[12px] text-danger">{{ $message }}</p> @enderror
                                    </td>
                                    <td class="text-right font-rounded text-[19px] font-semibold tabular-nums">{{ ($cap = $capacityOf($offer)) ? number_format($cap, 0, ',', ' ') : '—' }}</td>
                                    <td class="text-right text-[13px] text-ink-secondary">{{ $available ? $available->total.' bus' : 'aucun bus '.$offer->offer->label() }}</td>
                                </tr>
                                @if (($warnings = $fleetWarnings($event, $offer)) !== [])
                                    <tr wire:key="offer-warning-{{ $offer->id }}">
                                        <td colspan="5" class="!pt-0">
                                            <p class="flex flex-wrap items-start gap-x-1.5 text-[12px] text-warning">
                                                <x-ui.icon name="exclamation" class="mt-px size-3.5 shrink-0" />
                                                <span>{{ implode(' ', $warnings) }}</span>
                                                @can('fleet.manage')
                                                    <a href="{{ route('company.assignments.fleet') }}" class="font-medium text-brand-text hover:underline">Renseigner la flotte</a>
                                                @endcan
                                            </p>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @error('capacity') <p class="mt-2 text-[13px] text-danger">{{ $message }}</p> @enderror
                @if ($this->canManage() && $event->ends_at->isFuture())
                    <div class="mt-3 flex justify-end"><x-ui.button size="sm">Enregistrer la capacité</x-ui.button></div>
                @endif
            </form>
            @endunless

            {{-- Étape 2 · Départs --}}
            <div @class(['px-6 py-5', 'border-b border-hairline' => ! $embedded])>
                <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <span @class(['grid size-6 place-items-center rounded-full text-[12px] font-semibold', 'bg-brand text-white' => $plannable, 'bg-fill text-ink-tertiary' => ! $plannable])>{{ $embedded ? 1 : 2 }}</span>
                        <h3 class="text-[16px] font-semibold">Départs</h3>
                        <p class="text-[13px] text-ink-secondary">· bus nécessaires = Pass vendus ÷ places par bus, par point, offre et sens</p>
                    </div>
                    @if ($plannable && $this->canManage())
                        <x-ui.button size="sm" type="button" wire:click="generate({{ $event->id }})" wire:loading.attr="disabled" wire:target="generate({{ $event->id }})">
                            {{ $generated > 0 ? 'Actualiser les départs' : 'Générer les départs' }}
                        </x-ui.button>
                    @endif
                </div>

                @if (! $plannable)
                    <p class="text-[14px] text-ink-secondary">Disponible quand l'événement est accepté.</p>
                @else
                    @foreach ($planWarnings[$event->id] ?? [] as $warning)
                        <x-ui.alert tone="warning" class="mb-3" wire:key="warn-{{ $event->id }}-{{ $loop->index }}">{{ $warning }}</x-ui.alert>
                    @endforeach

                    @if ($rows === [])
                        <p class="text-[14px] text-ink-secondary">Aucun Pass vendu pour l'instant : les départs se calculent à partir des ventes.</p>
                    @else
                        <div class="overflow-x-auto rounded-[var(--radius-card)] ring-1 ring-hairline">
                            <table class="ui-table ui-table--compact">
                                <thead>
                                    <tr><th>Point d'embarquement</th><th>Offre</th><th class="text-right">Pass aller</th><th class="text-right">Départs aller</th><th class="text-right">Pass retour</th><th class="text-right">Départs retour</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr wire:key="row-{{ $event->id }}-{{ $loop->index }}">
                                            <td class="font-medium">{{ $row['point'] }}</td>
                                            <td>{{ $row['offer'] }}</td>
                                            <td class="text-right tabular-nums">{{ $row['outbound'] }}</td>
                                            <td @class(['text-right tabular-nums', 'text-warning font-medium' => $row['outbound_missions'] < $row['outbound_needed']])>
                                                {{ $row['outbound_missions'] }}<span class="text-ink-tertiary"> / {{ $row['outbound_needed'] }}</span>
                                            </td>
                                            <td class="text-right tabular-nums">{{ $row['return'] }}</td>
                                            <td @class(['text-right tabular-nums', 'text-warning font-medium' => $row['return_missions'] < $row['return_needed']])>
                                                {{ $row['return_missions'] }}<span class="text-ink-tertiary"> / {{ $row['return_needed'] }}</span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="mt-2 text-[12px] text-ink-tertiary">Départs : générés / nécessaires selon les ventes. En orange : il en manque, cliquez sur « Actualiser les départs ».</p>
                    @endif
                @endif
            </div>

            {{-- Étape 3 · Bus et convoyeurs (dans la page d'affectation, l'étape 3 suit directement). --}}
            @unless ($embedded)
            <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-5">
                <div class="flex items-center gap-2">
                    <span @class(['grid size-6 place-items-center rounded-full text-[12px] font-semibold', 'bg-brand text-white' => $ready['total'] > 0, 'bg-fill text-ink-tertiary' => $ready['total'] === 0])>3</span>
                    <h3 class="text-[16px] font-semibold">Bus et convoyeurs</h3>
                    @if ($ready['total'] > 0)
                        <x-ui.badge :tone="$ready['ready'] === $ready['total'] ? 'success' : 'warning'">{{ $ready['ready'] }} / {{ $ready['total'] }} départs prêts</x-ui.badge>
                    @else
                        <p class="text-[13px] text-ink-secondary">· après la génération des départs</p>
                    @endif
                </div>
                @if ($ready['total'] > 0)
                    <x-ui.button variant="secondary" size="sm" :href="route('company.assignments', ['evenement' => $event->id])">{{ $this->canManage() ? 'Affecter les bus' : 'Voir les affectations' }}</x-ui.button>
                @endif
            </div>
            @endunless
        </x-ui.card>
    @empty
        <x-ui.card padding="p-0"><x-ui.empty-state icon="route" title="Aucun événement à préparer" description="Les événements proposés ou acceptés par votre direction commerciale apparaîtront ici." /></x-ui.card>
    @endforelse
</div>
