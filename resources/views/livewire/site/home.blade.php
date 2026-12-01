@php
    $fcfa = fn (?int $amount): string => number_format((int) $amount, 0, ',', ' ').' FCFA';
    $chip = 'inline-flex h-9 shrink-0 items-center rounded-full px-4 text-[14px] font-medium transition active:scale-[0.97]';
    $chipOn = 'bg-brand text-white';
    $chipOff = 'bg-surface text-ink ring-1 ring-hairline hover:bg-fill-subtle';
@endphp
<div>
    <p class="text-[15px] font-medium text-ink-secondary">{{ $firstName ? 'Bonjour '.$firstName : 'Bonjour' }}</p>
    <h1 class="text-large-title sm:text-[40px]">Événements</h1>

    {{-- Recherche --}}
    <div class="relative mt-5">
        <svg class="pointer-events-none absolute top-1/2 left-4 size-[18px] -translate-y-1/2 text-ink-tertiary" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="Concert, match, lieu…" aria-label="Rechercher un événement"
               class="h-12 w-full rounded-[14px] bg-fill py-3 pr-4 pl-11 text-[16px] placeholder:text-ink-tertiary focus:bg-surface focus:ring-2 focus:ring-focus focus:outline-none">
    </div>

    {{-- Catégories et filtres --}}
    <div class="site-scroll-x -mx-4 mt-4 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:px-0">
        <button type="button" wire:click="$set('category', '')" @class([$chip, $chipOn => $category === '', $chipOff => $category !== ''])>Tous</button>
        @foreach ($categories as $item)
            <button type="button" wire:key="cat-{{ $item->slug }}" wire:click="$set('category', '{{ $item->slug }}')" @class([$chip, $chipOn => $category === $item->slug, $chipOff => $category !== $item->slug])>{{ $item->name }}</button>
        @endforeach
        <span class="mx-1 my-2 w-px shrink-0 bg-separator" aria-hidden="true"></span>
        <button type="button" wire:click="$set('showFilters', true)" @class([$chip, 'gap-1.5', $chipOn => $activeFilters > 0, $chipOff => $activeFilters === 0])>
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M7 12h10M10 18h4"/></svg>
            Filtres{{ $activeFilters > 0 ? ' · '.$activeFilters : '' }}
        </button>
    </div>

    @if ($activeFilters > 0)
        <div class="mt-3 flex flex-wrap items-center gap-2 text-[13px]">
            @if ($dateFrom || $dateTo)
                <span class="rounded-full bg-brand-soft px-3 py-1 font-medium text-brand-text">{{ $dateFrom ? \Illuminate\Support\Carbon::parse($dateFrom)->translatedFormat('j M') : '…' }} → {{ $dateTo ? \Illuminate\Support\Carbon::parse($dateTo)->translatedFormat('j M') : '…' }}</span>
            @endif
            @if ($commune && isset($communes[$commune]))
                <span class="rounded-full bg-brand-soft px-3 py-1 font-medium text-brand-text">Départ {{ $communes[$commune] }}</span>
            @endif
            @if ($offer && \App\Enums\Offer::tryFrom($offer))
                <span class="rounded-full bg-brand-soft px-3 py-1 font-medium text-brand-text">{{ \App\Enums\Offer::from($offer)->label() }}</span>
            @endif
            @if ($maxPrice)
                <span class="rounded-full bg-brand-soft px-3 py-1 font-medium text-brand-text">≤ {{ $fcfa((int) $maxPrice) }}</span>
            @endif
            <button type="button" wire:click="resetFilters" class="font-medium text-ink-secondary hover:text-ink">Effacer</button>
        </div>
    @endif

    {{-- Événement mis en avant --}}
    @if ($featured)
        @php($rest = $events->reject(fn ($event) => $event->id === $featured->id))
        <a href="{{ route('site.events.show', $featured->slug) }}" class="group relative mt-7 block overflow-hidden rounded-[28px] bg-[#0a2540] text-white shadow-[var(--shadow-float)] transition duration-300 active:scale-[0.99]">
            @if ($featured->visualUrl())
                <img src="{{ $featured->visualUrl() }}" alt="" class="absolute inset-0 size-full object-cover transition duration-700 group-hover:scale-[1.02]">
            @endif
            @if ($featured->visualUrl())
                <div class="absolute inset-0 bg-gradient-to-t from-black/80 via-black/35 to-black/5"></div>
            @else
                <div class="absolute inset-0 bg-[radial-gradient(120%_80%_at_100%_0%,rgb(255_255_255/0.14),transparent_55%)]"></div>
                <svg class="absolute -top-6 -right-6 size-44 text-white/[0.06]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.2" aria-hidden="true"><rect x="4" y="5" width="16" height="12" rx="3"/><path d="M4 11h16"/><circle cx="8" cy="19" r="1.6"/><circle cx="16" cy="19" r="1.6"/></svg>
            @endif
            <div @class(['relative flex flex-col justify-end p-6 sm:p-8', 'min-h-[340px] sm:min-h-[400px]' => $featured->visualUrl(), 'min-h-[230px]' => ! $featured->visualUrl()])>
                <p class="text-[12px] font-semibold tracking-[0.08em] text-white/75 uppercase">À la une · {{ $featured->starts_at->translatedFormat('l j F') }} · {{ $featured->starts_at->format('H\hi') }}</p>
                <h2 class="mt-2 text-[30px] leading-[1.1] font-bold tracking-[-0.025em] sm:text-[40px]">{{ $featured->name }}</h2>
                <p class="mt-2 text-[15px] text-white/75">{{ $featured->venue->name }} · bus depuis {{ $featured->communes_count }} {{ \Illuminate\Support\Str::plural('commune', $featured->communes_count) }}</p>
                <div class="mt-5 flex items-center justify-between gap-4">
                    <p class="text-[15px] text-white/85">Pass dès <span class="font-semibold text-white">{{ $fcfa((int) $featured->from_price) }}</span></p>
                    <span class="inline-flex h-10 items-center rounded-full bg-white px-5 text-[15px] font-semibold text-black">Réserver</span>
                </div>
            </div>
        </a>
    @else
        @php($rest = $events)
    @endif

    {{-- Liste (masquée quand le seul événement est déjà à la une) --}}
    @if ($rest->isNotEmpty() || ! $featured)
    <div class="mt-9 mb-3 flex items-baseline justify-between">
        <h2 class="text-title-2">{{ $browsing ? 'Prochainement' : 'Résultats' }}</h2>
        <p class="text-[13px] text-ink-tertiary">{{ $rest->count() }} {{ \Illuminate\Support\Str::plural('événement', $rest->count()) }}</p>
    </div>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        @forelse ($rest as $event)
            <a wire:key="event-{{ $event->id }}" href="{{ route('site.events.show', $event->slug) }}" class="group overflow-hidden rounded-[22px] bg-surface shadow-[var(--shadow-card)] ring-1 ring-hairline transition duration-300 active:scale-[0.99]">
                <div class="relative aspect-[16/9] overflow-hidden bg-[#0a2540]">
                    @if ($event->visualUrl())
                        <img src="{{ $event->visualUrl() }}" alt="" loading="lazy" class="size-full object-cover transition duration-700 group-hover:scale-[1.03]">
                    @else
                        <div class="absolute inset-0 bg-gradient-to-br from-white/10 to-transparent"></div>
                        <p class="absolute bottom-4 left-5 text-[15px] font-semibold text-white/90">{{ $event->venue->name }}</p>
                    @endif
                    <div class="absolute top-3 left-3 grid min-w-12 place-items-center rounded-[12px] bg-white/90 px-2 py-1.5 text-black backdrop-blur">
                        <span class="text-[18px] leading-none font-bold tabular-nums">{{ $event->starts_at->format('d') }}</span>
                        <span class="text-[10px] font-semibold tracking-[0.06em] uppercase">{{ $event->starts_at->translatedFormat('M') }}</span>
                    </div>
                </div>
                <div class="p-4">
                    <p class="truncate text-[17px] font-semibold tracking-[-0.012em]">{{ $event->name }}</p>
                    <p class="mt-0.5 truncate text-[14px] text-ink-secondary">{{ $event->starts_at->translatedFormat('l j F') }} · {{ $event->starts_at->format('H\hi') }} · {{ $event->venue->name }}</p>
                    <p class="mt-2 text-[14px]">Dès <span class="font-semibold tabular-nums">{{ $fcfa((int) $event->from_price) }}</span></p>
                </div>
            </a>
        @empty
            <div class="sm:col-span-2">
                <x-ui.card padding="p-0">
                    <x-ui.empty-state icon="calendar" :title="$browsing ? 'Aucun événement en vente pour le moment' : 'Aucun événement ne correspond'"
                        :description="$browsing ? 'Revenez bientôt : les prochains concerts et matchs arrivent.' : 'Essayez une autre catégorie ou retirez des filtres.'" />
                </x-ui.card>
            </div>
        @endforelse
    </div>
    @endif

    {{-- Feuille des filtres --}}
    <x-ui.sheet model="showFilters" title="Filtres" subtitle="Affinez la liste des événements.">
        <div class="space-y-6">
            <div>
                <p class="mb-2 text-[13px] font-medium text-ink-secondary">Quand</p>
                <div class="flex flex-wrap gap-2">
                    @foreach (['week-end' => 'Ce week-end', 'semaine' => 'Cette semaine', 'mois' => 'Ce mois-ci'] as $value => $label)
                        <button type="button" wire:key="period-{{ $value }}" wire:click="period('{{ $value }}')" class="{{ $chip }} {{ $chipOff }}">{{ $label }}</button>
                    @endforeach
                </div>
                <div class="mt-3 grid grid-cols-2 gap-3">
                    <x-ui.input label="Du" name="dateFrom" type="date" wire:model.live="dateFrom" />
                    <x-ui.input label="Au" name="dateTo" type="date" wire:model.live="dateTo" />
                </div>
            </div>
            <x-ui.select label="Commune de départ" name="commune" wire:model.live="commune" :options="$communes" placeholder="Toutes les communes" />
            <div>
                <p class="mb-2 text-[13px] font-medium text-ink-secondary">Offre</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="$set('offer', '')" @class([$chip, $chipOn => $offer === '', $chipOff => $offer !== ''])>Toutes</button>
                    @foreach ($offers as $item)
                        <button type="button" wire:key="offer-{{ $item->value }}" wire:click="$set('offer', '{{ $item->value }}')" @class([$chip, $chipOn => $offer === $item->value, $chipOff => $offer !== $item->value])>{{ $item->label() }}</button>
                    @endforeach
                </div>
            </div>
            <x-ui.input label="Prix maximal (FCFA)" name="maxPrice" type="number" inputmode="numeric" min="0" step="500" wire:model.live.debounce.400ms="maxPrice" placeholder="Ex. 5000" />
        </div>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" wire:click="resetFilters">Effacer</x-ui.button>
            <x-ui.button type="button" x-on:click="open = false">Voir {{ $events->count() }} {{ \Illuminate\Support\Str::plural('résultat', $events->count()) }}</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
</div>
