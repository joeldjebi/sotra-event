<div>
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.search wire:model.live.debounce.300ms="search" placeholder="Rechercher un événement" />
            <div class="w-52"><x-ui.select label="" name="statusFilter" wire:model.live="statusFilter" :options="$statuses" placeholder="Tous les statuts" /></div>
        </div>
        @if ($this->canManage())
            <x-ui.button :href="route('admin.events.create')" icon="calendar">Nouvel événement</x-ui.button>
        @endif
    </div>

    <x-ui.table>
        <x-slot:head>
            <th>Événement</th>
            <th>Date</th>
            <th>Compagnie</th>
            <th>Promoteur</th>
            <th class="text-right">Points</th>
            <th>Statut</th>
            @if ($this->canDelete())
                <th></th>
            @endif
        </x-slot:head>
        @forelse ($events as $event)
            @php
                // Consultation seule : l'événement ouvre ses ventes au lieu de l'éditeur.
                $eventUrl = $this->canManage() ? route('admin.events.edit', $event)
                    : (auth()->user()->can('platform-sales.view') ? route('admin.sales', ['evenement' => $event->id]) : null);
            @endphp
            <tr wire:key="event-{{ $event->id }}" @class(['hover:bg-fill-subtle', 'cursor-pointer' => $eventUrl]) @if ($eventUrl) onclick="window.location='{{ $eventUrl }}'" @endif>
                <td>
                    @if ($eventUrl)
                        <a href="{{ $eventUrl }}" class="font-medium hover:text-brand-text">{{ $event->name }}</a>
                    @else
                        <span class="font-medium">{{ $event->name }}</span>
                    @endif
                    <p class="text-[13px] text-ink-secondary">{{ $event->venue->name }}</p>
                </td>
                <td class="whitespace-nowrap">
                    <p>{{ $event->starts_at->translatedFormat('D j M Y') }}</p>
                    <p class="text-[13px] text-ink-secondary">{{ $event->starts_at->format('H\hi') }}</p>
                </td>
                <td>{{ $event->company->name }}</td>
                <td class="text-ink-secondary">{{ $event->promoter->name }}</td>
                <td class="text-right tabular-nums">{{ $event->boarding_points_count }}</td>
                <td><x-ui.badge :tone="$event->status->tone()">{{ $event->status->label() }}</x-ui.badge></td>
                @if ($this->canDelete())
                    <td class="text-right" onclick="event.stopPropagation()">
                        <x-ui.button variant="ghost" size="sm" type="button" wire:click="confirmDelete({{ $event->id }})" class="text-danger">Supprimer</x-ui.button>
                    </td>
                @endif
            </tr>
        @empty
            <tr><td colspan="{{ $this->canDelete() ? 7 : 6 }}">
                <x-ui.empty-state icon="calendar" title="Aucun événement" description="Créez un événement : informations, points d'embarquement, grille tarifaire, puis canaux et publication.">
                    @if ($this->canManage())
                        <x-ui.button :href="route('admin.events.create')">Créer un événement</x-ui.button>
                    @endif
                </x-ui.empty-state>
            </td></tr>
        @endforelse
        @if ($events->hasPages())
            <x-slot:footer>{{ $events->links() }}</x-slot:footer>
        @endif
    </x-ui.table>

    @if ($this->canDelete())
        <x-ui.sheet model="showDelete" title="Supprimer définitivement l'événement" subtitle="Action irréversible, réservée au super administrateur.">
            @if ($deleting && $deletionSummary)
                <div class="space-y-4">
                    <x-ui.alert tone="danger">
                        « {{ $deleting->name }} » ({{ $deleting->starts_at->translatedFormat('j M Y') }}) sera effacé avec <strong>tout ce qui lui est lié</strong>. Les comptes des spectateurs sont conservés ; un récapitulatif reste dans le journal d'audit.
                    </x-ui.alert>
                    <dl class="divide-y divide-separator overflow-hidden rounded-[var(--radius-card)] bg-surface text-[14px] ring-1 ring-hairline">
                        @foreach ([
                            'Commandes' => $deletionSummary['orders'],
                            'Pass payés' => $deletionSummary['paid_passes'],
                            'Montant encaissé' => number_format($deletionSummary['paid_amount'], 0, ',', ' ').' FCFA',
                            'Remboursements' => $deletionSummary['refunds'],
                            'Reversements' => $deletionSummary['payouts'],
                            'Missions (bus)' => $deletionSummary['missions'],
                            'Scans' => $deletionSummary['scans'],
                            'Réclamations' => $deletionSummary['complaints'],
                            'Avis' => $deletionSummary['reviews'],
                            'Points d\'embarquement' => $deletionSummary['boarding_points'],
                        ] as $label => $value)
                            <div wire:key="summary-{{ $loop->index }}" class="flex items-center justify-between gap-4 px-4 py-2.5">
                                <dt class="text-ink-secondary">{{ $label }}</dt>
                                <dd class="font-medium tabular-nums">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    @if ($deletionSummary['paid_passes'] > 0)
                        <x-ui.alert tone="warning">Cet événement a des Pass payés : les spectateurs ne seront ni prévenus ni remboursés. Pour annuler en remboursant, utilisez plutôt « Annuler ou reporter » dans l'événement.</x-ui.alert>
                    @endif
                    <form id="delete-event-form" wire:submit="delete">
                        <x-ui.input label="Pour confirmer, retapez le nom de l'événement" name="confirmName" wire:model="confirmName" :placeholder="$deleting->name" autocomplete="off" />
                    </form>
                </div>
            @endif
            <x-slot:footer>
                <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
                <x-ui.button variant="danger" form="delete-event-form">Supprimer définitivement</x-ui.button>
            </x-slot:footer>
        </x-ui.sheet>
    @endif
</div>
