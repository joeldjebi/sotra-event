<div>
    <h1 class="text-large-title">Mes réclamations</h1>
    <p class="mt-1 text-[15px] text-ink-secondary">Suivez vos réclamations et la réponse de la compagnie, aussi envoyée par SMS.</p>

    <div class="mt-6 space-y-3">
        @forelse ($complaints as $complaint)
            <article wire:key="complaint-{{ $complaint->id }}" class="rounded-[22px] bg-surface p-5 shadow-[var(--shadow-card)] ring-1 ring-hairline">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-[13px] text-ink-tertiary">{{ $complaint->number }} · {{ $complaint->created_at->translatedFormat('j M Y, H\hi') }}</p>
                        <h2 class="mt-0.5 text-[17px] font-semibold">{{ $complaint->category->label() }}</h2>
                        <p class="text-[14px] text-ink-secondary">{{ $complaint->event->name }}@if ($complaint->pass) · Pass {{ $complaint->pass->code }}@endif</p>
                    </div>
                    <x-ui.badge :tone="$complaint->status->tone()">{{ $complaint->status->label() }}</x-ui.badge>
                </div>
                @if ($complaint->details)
                    <p class="mt-3 text-[15px] leading-relaxed whitespace-pre-line">{{ $complaint->details }}</p>
                @endif
                @if ($complaint->resolution)
                    <div class="mt-4 rounded-[14px] bg-fill-subtle p-4">
                        <p class="text-[13px] font-medium text-ink-secondary">Réponse de la compagnie{{ $complaint->resolved_at ? ' · '.$complaint->resolved_at->translatedFormat('j M Y') : '' }}</p>
                        <p class="mt-1 text-[15px] leading-relaxed whitespace-pre-line">{{ $complaint->resolution }}</p>
                    </div>
                @elseif ($complaint->status === \App\Enums\ComplaintStatus::InProgress)
                    <p class="mt-3 text-[14px] text-ink-secondary">La compagnie traite votre réclamation.</p>
                @endif
            </article>
        @empty
            <x-ui.card padding="p-0">
                <x-ui.empty-state icon="chat" title="Aucune réclamation" description="Un souci pendant le trajet ? Ouvrez votre Pass puis « Faire une réclamation »." />
            </x-ui.card>
        @endforelse
    </div>
</div>
