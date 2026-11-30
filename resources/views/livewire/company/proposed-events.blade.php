<div class="space-y-8">
    <section>
        <h2 class="mb-3 px-1 text-title-3">À valider</h2>
        <x-ui.card padding="p-0">
            <ul class="ui-list">
                @forelse ($pending as $event)
                    <li wire:key="pending-{{ $event->id }}" class="flex flex-wrap items-center justify-between gap-4 px-6 py-4">
                        <div class="min-w-0">
                            <p class="font-semibold">{{ $event->name }}
                                @if ($event->status === \App\Enums\EventStatus::Negotiating) <x-ui.badge tone="warning" class="ml-1">En négociation</x-ui.badge> @endif
                            </p>
                            <p class="text-[13px] text-ink-secondary">
                                {{ $event->venue->name }} · {{ $event->starts_at->translatedFormat('j M Y') }}
                                · {{ $event->estimated_passes ? number_format($event->estimated_passes, 0, ',', ' ').' Pass estimés' : 'volume non estimé' }}
                                · {{ $event->boarding_points_count }} points
                            </p>
                        </div>
                        <div class="flex gap-2">
                            <x-ui.button variant="secondary" size="sm" :href="route('company.events.show', ['eventId' => $event->id])">{{ $this->canManage() ? 'Voir le détail et négocier' : 'Voir le détail' }}</x-ui.button>
                            @if ($this->canManage() && $event->status === \App\Enums\EventStatus::Proposed)
                                <x-ui.button variant="dark" size="sm" type="button" wire:click="accept({{ $event->id }})" wire:confirm="Accepter « {{ $event->name }} » aux conditions proposées ?">Accepter</x-ui.button>
                            @endif
                        </div>
                    </li>
                @empty
                    <li><x-ui.empty-state icon="calendar" title="Aucun événement à valider" description="Les nouvelles propositions d'ACCES EVENT apparaîtront ici." /></li>
                @endforelse
            </ul>
        </x-ui.card>
    </section>

    @if ($others->isNotEmpty())
        <section>
            <h2 class="mb-3 px-1 text-title-3">Suivis</h2>
            <x-ui.table>
                <x-slot:head><th>Événement</th><th>Date</th><th>Statut</th><th></th></x-slot:head>
                @foreach ($others as $event)
                    <tr wire:key="other-{{ $event->id }}">
                        <td><p class="font-medium">{{ $event->name }}</p><p class="text-[13px] text-ink-secondary">{{ $event->venue->name }}</p></td>
                        <td class="whitespace-nowrap">{{ $event->starts_at->translatedFormat('j M Y, H\hi') }}</td>
                        <td><x-ui.badge :tone="$event->status->tone()">{{ $event->status->label() }}</x-ui.badge></td>
                        <td class="text-right"><x-ui.button variant="secondary" size="sm" :href="route('company.events.show', ['eventId' => $event->id])">Détails</x-ui.button></td>
                    </tr>
                @endforeach
            </x-ui.table>
        </section>
    @endif
</div>
