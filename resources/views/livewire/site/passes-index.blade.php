<div>
    <h1 class="text-large-title">Mes Pass</h1>
    <p class="mt-1 text-[15px] text-ink-secondary">Vos Pass à venir restent disponibles sans connexion, QR compris.</p>

    <div class="mt-5 grid grid-cols-3 rounded-xl bg-fill p-0.5 text-[14px] font-medium">
        <button type="button" wire:click="$set('period', 'a-venir')" @class(['rounded-[10px] py-2 transition', 'bg-surface shadow-sm' => $period === 'a-venir', 'text-ink-secondary' => $period !== 'a-venir'])>À venir</button>
        <button type="button" wire:click="$set('period', 'passes')" @class(['rounded-[10px] py-2 transition', 'bg-surface shadow-sm' => $period === 'passes', 'text-ink-secondary' => $period !== 'passes'])>Passés</button>
        <button type="button" wire:click="$set('period', 'achats')" @class(['rounded-[10px] py-2 transition', 'bg-surface shadow-sm' => $period === 'achats', 'text-ink-secondary' => $period !== 'achats'])>Mes achats</button>
    </div>
    @if ($period === 'achats')
        <p class="mt-3 text-[13px] text-ink-secondary">Tous les Pass que vous avez achetés, y compris ceux offerts ou transférés à quelqu'un d'autre (sans QR : seul leur nouveau détenteur peut les utiliser).</p>
    @endif

    <div class="mt-5 space-y-3">
        @forelse ($passes as $pass)
            @php
                $passRole = $pass->roleFor($customer);
                $giver = $passRole === \App\Models\Pass::ROLE_OWNER ? $pass->offeredBy() : null;
                $name = fn ($person) => $person->fullName() ?: $person->phone;
                $gift = '<svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12v8a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-8M2 7h20v5H2zM12 21V7M12 7H7.5a2.5 2.5 0 1 1 0-5C11 2 12 7 12 7Zm0 0h4.5a2.5 2.5 0 1 0 0-5C13 2 12 7 12 7Z"/></svg>';
            @endphp
            <a wire:key="pass-{{ $pass->id }}" href="{{ route('site.passes.show', $pass) }}" @if ($period === 'a-venir' && $passRole !== \App\Models\Pass::ROLE_GIFTED) data-offline-keep @endif
               @class(['flex items-center gap-4 rounded-[22px] bg-surface p-4 shadow-[var(--shadow-card)] transition active:scale-[0.99]', 'ring-2 ring-brand/70' => $giver, 'ring-1 ring-hairline' => ! $giver])>
                <div @class(['relative grid size-14 shrink-0 place-items-center rounded-2xl', 'bg-brand text-white' => $passRole !== \App\Models\Pass::ROLE_GIFTED, 'bg-fill text-ink-secondary' => $passRole === \App\Models\Pass::ROLE_GIFTED])>
                    <x-ui.icon name="qr" class="size-7" />
                    @if ($giver)
                        <span class="absolute -top-1.5 -right-1.5 grid size-6 place-items-center rounded-full bg-surface text-brand-text shadow-[var(--shadow-control)] ring-1 ring-hairline">{!! $gift !!}</span>
                    @endif
                </div>
                <div class="min-w-0 flex-1">
                    @if ($giver)
                        <p class="mb-1 inline-flex items-center gap-1 rounded-full bg-brand-soft px-2 py-0.5 text-[12px] font-semibold text-brand-text">{!! $gift !!} Cadeau de {{ $name($giver) }}</p>
                    @elseif ($passRole === \App\Models\Pass::ROLE_GIFTED)
                        <p class="mb-1 inline-flex items-center gap-1 rounded-full bg-fill px-2 py-0.5 text-[12px] font-semibold text-ink-secondary">{!! $gift !!} Offert à {{ $name($pass->holder) }}</p>
                    @elseif ($passRole === \App\Models\Pass::ROLE_SHARED_WITH_ME)
                        <p class="mb-1 inline-flex items-center gap-1 rounded-full bg-brand-soft px-2 py-0.5 text-[12px] font-semibold text-brand-text">Partagé par {{ $name($pass->holder) }}</p>
                    @endif
                    <p class="line-clamp-2 text-[17px] leading-snug font-semibold">{{ $pass->event->name }}</p>
                    <p class="truncate text-[14px] text-ink-secondary">{{ $pass->event->starts_at->translatedFormat('j M') }} · {{ $pass->offer->label() }} · {{ $pass->boardingPoint->commune }} {{ $pass->boardingPoint->boardingCallAt()->format('H\hi') }}</p>
                    <p class="mt-0.5 font-mono text-[12px] text-ink-tertiary">{{ $pass->code }}</p>
                    @if ($passRole === \App\Models\Pass::ROLE_OWNER && $pass->sharedWith)
                        <p class="mt-1 text-[12px] font-medium text-ink-secondary">Partagé avec {{ $name($pass->sharedWith) }}</p>
                    @endif
                </div>
                @if ($pass->status !== \App\Enums\PassStatus::Valid)
                    <x-ui.badge :tone="$pass->status->tone()">{{ $pass->status->label() }}</x-ui.badge>
                @else
                    <x-ui.icon name="chevron-right" class="size-5 shrink-0 text-ink-tertiary" />
                @endif
            </a>
        @empty
            <x-ui.card padding="p-0">
                <x-ui.empty-state icon="ticket" title="Aucun Pass" description="Réservez votre bus pour le prochain concert ou match.">
                    <x-ui.button :href="route('home')">Voir les événements</x-ui.button>
                </x-ui.empty-state>
            </x-ui.card>
        @endforelse
    </div>
</div>
