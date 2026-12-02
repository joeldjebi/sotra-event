<div>
    {{-- En-tête de l'événement --}}
    <div class="relative -mx-4 -mt-6 overflow-hidden bg-[#0a2540] text-white sm:mx-0 sm:mt-0 sm:rounded-[28px]">
        @if ($event->visualUrl())
            <img src="{{ $event->visualUrl() }}" alt="" class="absolute inset-0 size-full object-cover">
        @endif
        <div class="absolute inset-0 bg-gradient-to-t from-black/80 via-black/30 to-transparent"></div>
        <div class="relative flex min-h-[260px] flex-col justify-end p-5 sm:min-h-[320px] sm:p-7">
            @if ($event->category)
                <p class="text-[12px] font-semibold tracking-[0.08em] text-white/75 uppercase">{{ $event->category->name }}</p>
            @endif
            <h1 class="mt-1 text-[30px] leading-[1.1] font-bold tracking-[-0.025em] sm:text-[38px]">{{ $event->name }}</h1>
            <p class="mt-1.5 text-[15px] text-white/80">{{ $event->starts_at->translatedFormat('l j F') }} · {{ $event->venue->name }}</p>
        </div>
    </div>

    {{-- Informations, façon Réglages iOS --}}
    <dl class="mt-6 divide-y divide-separator overflow-hidden rounded-[18px] bg-surface text-[15px] ring-1 ring-hairline">
        <div class="flex items-center justify-between gap-4 px-4 py-3"><dt class="text-ink-secondary">Date</dt><dd class="text-right font-medium">{{ $event->starts_at->translatedFormat('l j F Y') }}</dd></div>
        <div class="flex items-center justify-between gap-4 px-4 py-3"><dt class="text-ink-secondary">Début</dt><dd class="text-right font-medium tabular-nums">{{ $event->starts_at->format('H\hi') }}@if ($event->doors_open_at) <span class="text-ink-tertiary">· portes {{ $event->doors_open_at->format('H\hi') }}</span>@endif</dd></div>
        <div class="flex items-center justify-between gap-4 px-4 py-3"><dt class="text-ink-secondary">Lieu</dt><dd class="text-right font-medium">{{ $event->venue->name }}@if ($event->venue->city)<span class="block text-[13px] font-normal text-ink-tertiary">{{ $event->venue->city }}</span>@endif</dd></div>
        <div class="flex items-center justify-between gap-4 px-4 py-3"><dt class="text-ink-secondary">Départs</dt><dd class="text-right font-medium">{{ $event->boardingPoints->count() }} {{ \Illuminate\Support\Str::plural('point', $event->boardingPoints->count()) }} d'embarquement</dd></div>
    </dl>

    @if ($event->description)
        <p class="mt-5 text-[15px] leading-relaxed whitespace-pre-line text-ink-secondary">{{ $event->description }}</p>
    @endif

    {{-- Carte des départs et zones de dépose --}}
    <section class="mt-6">
        <h2 class="mb-2 px-1 text-[13px] font-medium tracking-[0.02em] text-ink-secondary uppercase">Points d'embarquement</h2>
        <x-ui.map :data="$map" :label="'Carte des départs · '.$event->name" :height="260" />
        @if ($event->dropZones->isNotEmpty())
            <dl class="mt-3 divide-y divide-separator overflow-hidden rounded-[18px] bg-surface text-[14px] ring-1 ring-hairline">
                @foreach ($event->dropZones as $zone)
                    <div wire:key="zone-{{ $zone->id }}" class="flex items-start justify-between gap-4 px-4 py-3">
                        <dt class="shrink-0 text-ink-secondary">{{ $zone->usage->label() }}</dt>
                        <dd class="text-right font-medium">{{ $zone->name }}@if ($zone->scheduled_at)<span class="block text-[13px] font-normal text-ink-tertiary">{{ $zone->scheduled_at->format('H\hi') }}</span>@endif</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </section>

    <h2 class="mt-9 text-title-2">Choisir mon Pass</h2>

    <div class="mt-4 space-y-6">
        <x-ui.select label="Point de départ" name="pointId" wire:model.live="pointId" :options="$pointOptions" />
        @if ($point)
            <p class="-mt-4 text-[13px] text-ink-tertiary">Convocation {{ $point->boardingCallAt()->format('H\hi') }} · départ du bus {{ $point->departure_at->format('H\hi') }} · retour {{ $point->return_departure_at->format('H\hi') }}</p>

            @if ($stopOptions !== [])
                {{-- Points d'arrêt : le bus s'arrête en route, même prix --}}
                <div class="rounded-[22px] bg-surface p-4 ring-1 ring-hairline">
                    <p class="text-[15px] font-semibold">Le bus s'arrête aussi en route</p>
                    <p class="text-[13px] text-ink-secondary">Montez au plus près de chez vous, au même prix.</p>
                    <ol class="mt-3 space-y-0 text-[14px]">
                        <li class="relative flex gap-3 pb-3 pl-0.5">
                            <span class="relative z-[1] mt-1 size-2.5 shrink-0 rounded-full bg-brand"></span>
                            <span class="absolute top-3 bottom-0 left-[6px] w-px bg-separator"></span>
                            <span class="min-w-0 flex-1">{{ $point->place }} <span class="text-ink-tertiary tabular-nums">· {{ $point->departure_at->format('H\hi') }}</span></span>
                        </li>
                        @foreach ($point->stops as $stop)
                            <li wire:key="choose-stop-{{ $stop->id }}" class="relative flex gap-3 pb-3 pl-0.5">
                                <span @class(['relative z-[1] mt-1 size-2.5 shrink-0 rounded-full ring-2 ring-surface', 'bg-brand' => $stopId === $stop->id, 'bg-ink-tertiary' => $stopId !== $stop->id])></span>
                                <span class="absolute top-3 bottom-0 left-[6px] w-px bg-separator"></span>
                                <span class="min-w-0 flex-1">{{ $stop->name }} <span class="text-ink-tertiary tabular-nums">· vers {{ $stop->passageAt()->format('H\hi') }}</span></span>
                            </li>
                        @endforeach
                        <li class="relative flex gap-3 pl-0.5">
                            <span class="relative z-[1] mt-1 size-2.5 shrink-0 rounded-full bg-ink"></span>
                            <span class="min-w-0 flex-1 text-ink-secondary">{{ $event->venue->name }}</span>
                        </li>
                    </ol>
                    <div class="mt-3">
                        <x-ui.select label="Où montez-vous ?" name="stopId" wire:model.live="stopId" :options="$stopOptions" :placeholder="'Au point de départ · '.$point->place" hint="Modifiable ensuite depuis votre Pass." />
                    </div>
                </div>
            @endif
        @endif

        @if (count($availableTypes) > 1)
            <div>
                <p class="mb-1.5 text-[13px] font-medium text-ink-secondary">Trajet</p>
                <div @class(['grid rounded-xl bg-fill p-0.5 text-[14px] font-medium', 'grid-cols-2' => count($availableTypes) === 2, 'grid-cols-3' => count($availableTypes) === 3])>
                    @foreach ($availableTypes as $type)
                        <button type="button" wire:key="type-{{ $type->value }}" wire:click="$set('passType', '{{ $type->value }}')" @class(['rounded-[10px] py-2 transition', 'bg-surface shadow-sm' => $passType === $type->value, 'text-ink-secondary' => $passType !== $type->value])>{{ $type->label() }}</button>
                    @endforeach
                </div>
            </div>
        @endif

        <div>
            <p class="mb-1.5 text-[13px] font-medium text-ink-secondary">Offre ({{ mb_strtolower(\App\Enums\PassType::from($passType)->label()) }})</p>
            <div class="space-y-3">
                @foreach ($offers as $item)
                    @php($price = $item['prices'][$passType][$point?->zone] ?? null)
                    @php($remaining = $item['remaining'][$passType] ?? null)
                    @if ($price !== null)
                        <button type="button" wire:key="offer-{{ $item['offer']->value }}" wire:click="$set('offer', '{{ $item['offer']->value }}')" @disabled($remaining === 0)
                                @class(['flex w-full items-center justify-between gap-4 rounded-[22px] bg-surface p-5 text-left ring-1 transition disabled:opacity-50',
                                        'ring-2 ring-brand' => $offer === $item['offer']->value, 'ring-hairline hover:bg-canvas' => $offer !== $item['offer']->value])>
                            <span>
                                <span class="block text-[17px] font-semibold">{{ $item['offer']->label() }}</span>
                                <span class="block text-[14px] text-ink-secondary">{{ $item['offer']->tagline() }}</span>
                                @if ($remaining !== null && $remaining <= 20)
                                    <span class="mt-1 block text-[13px] font-medium {{ $remaining === 0 ? 'text-danger' : 'text-warning' }}">{{ $remaining === 0 ? 'Complet' : "Plus que {$remaining} place(s)" }}</span>
                                @endif
                            </span>
                            <span class="text-[17px] font-semibold whitespace-nowrap tabular-nums">{{ number_format($price, 0, ',', ' ') }} FCFA</span>
                        </button>
                    @endif
                @endforeach
            </div>
        </div>

        <div class="flex items-center justify-between rounded-[22px] bg-surface p-5 ring-1 ring-hairline">
            <span class="text-[17px] font-semibold">Nombre de Pass</span>
            <div class="flex items-center gap-4">
                <button type="button" wire:click="decrement" class="grid size-11 place-items-center rounded-full ring-1 ring-hairline hover:bg-canvas disabled:opacity-40" @disabled($quantity <= 1) aria-label="Retirer un Pass">−</button>
                <span class="w-6 text-center text-[19px] font-semibold tabular-nums">{{ $quantity }}</span>
                <button type="button" wire:click="increment" class="grid size-11 place-items-center rounded-full ring-1 ring-hairline hover:bg-canvas" aria-label="Ajouter un Pass">+</button>
            </div>
        </div>

        {{-- Plusieurs Pass différents dans la même commande --}}
        <div class="rounded-[22px] bg-surface p-5 ring-1 ring-hairline">
            <x-ui.button variant="secondary" class="w-full" type="button" wire:click="addToCart" :disabled="! $quote" wire:loading.attr="disabled" wire:target="addToCart">+ Ajouter à ma commande</x-ui.button>
            <p class="mt-2 text-center text-[13px] text-ink-secondary">Pour prendre aussi d'autres Pass (autre offre, autre trajet, autre point de départ) et tout payer en une fois.</p>
        </div>

        @if ($cart !== [])
            <section class="rounded-[22px] bg-surface p-5 ring-2 ring-brand/40">
                <div class="flex items-baseline justify-between">
                    <h3 class="text-[17px] font-semibold">Ma commande · {{ $cartCount }} Pass</h3>
                    <p class="text-[13px] text-ink-secondary">{{ $cartCount }} / {{ config('eventtrans.sales.max_passes_per_order') }} au plus</p>
                </div>
                <ul class="mt-3 divide-y divide-separator">
                    @foreach ($cartQuote?->lines ?? [] as $index => $line)
                        <li wire:key="cart-{{ $index }}-{{ $line['line']->key() }}" class="flex items-center justify-between gap-3 py-3">
                            <div class="min-w-0">
                                <p class="text-[15px] font-medium">{{ $line['quote']->quantity }} × {{ $line['line']->offer->label() }} · {{ mb_strtolower($line['line']->type->label()) }}</p>
                                <p class="truncate text-[13px] text-ink-secondary">{{ $line['point']->commune }} · {{ $line['point']->place }}@if ($line['line']->boardingStopId) · arrêt {{ $line['point']->stops->firstWhere('id', $line['line']->boardingStopId)?->name }}@endif</p>
                            </div>
                            <div class="flex shrink-0 items-center gap-3">
                                <span class="text-[15px] font-semibold tabular-nums">{{ number_format($line['quote']->subtotal(), 0, ',', ' ') }} FCFA</span>
                                <button type="button" wire:click="removeFromCart({{ $index }})" class="grid size-8 place-items-center rounded-full text-ink-secondary ring-1 ring-hairline hover:bg-canvas hover:text-danger" aria-label="Retirer cette ligne">×</button>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($cartError)
                    <x-ui.alert tone="danger" class="mt-2">{{ $cartError }}</x-ui.alert>
                @endif
                <p class="mt-2 text-[13px] text-ink-tertiary">La sélection ci-dessus n'est ajoutée que par « Ajouter à ma commande ».</p>
            </section>
        @endif

        @if ($gift)
            <div class="rounded-[22px] bg-brand-soft p-5">
                <x-ui.input label="Numéro du bénéficiaire" name="beneficiaryPhone" type="tel" wire:model="beneficiaryPhone" placeholder="+33 6 12 34 56 78 ou 07 00 00 00 00"
                            hint="Il recevra son Pass par SMS et WhatsApp." />
            </div>
        @endif

        @error('order') <x-ui.alert tone="danger">{{ $message }}</x-ui.alert> @enderror
    </div>

    {{-- Barre de paiement fixe, comme dans l'app --}}
    <div class="sticky bottom-20 z-20 mt-8 rounded-[22px] bg-surface/90 p-4 shadow-[var(--shadow-float)] ring-1 ring-hairline backdrop-blur-xl sm:bottom-4">
        <div class="flex items-end justify-between gap-4">
            <div class="min-w-0">
                @php($payTotal = $cart !== [] ? $cartQuote?->total() : $quote?->total())
                @php($payCount = $cart !== [] ? $cartCount : $quantity)
                <p class="text-[13px] text-ink-secondary">Total · {{ $payCount }} Pass{{ $cart !== [] ? ' · ma commande' : '' }}</p>
                <p class="text-[12px] text-ink-tertiary">frais de paiement {{ rtrim(rtrim($event->fee_rate, '0'), '.') }} % inclus</p>
            </div>
            <p class="text-[24px] leading-none font-bold tracking-[-0.02em] whitespace-nowrap tabular-nums">{{ $payTotal ? number_format($payTotal, 0, ',', ' ') : '—' }}<span class="ml-1 text-[14px] font-semibold text-ink-secondary">FCFA</span></p>
        </div>
        <label class="mt-3 flex items-start gap-2.5 text-[13px] text-ink-secondary">
            <input type="checkbox" wire:model="acceptTerms" class="mt-0.5 size-4 shrink-0 rounded accent-[var(--color-brand)]">
            <span>J'accepte les <a href="{{ route('legal.terms') }}" target="_blank" class="font-medium text-brand-text underline-offset-2 hover:underline">conditions générales de vente</a>
                et la <a href="{{ route('legal.privacy') }}" target="_blank" class="font-medium text-brand-text underline-offset-2 hover:underline">politique de confidentialité</a>.</span>
        </label>
        @error('acceptTerms')<p class="mt-1 text-[13px] text-danger">{{ $message }}</p>@enderror
        <div class="mt-3 grid gap-2 {{ $gift ? '' : 'sm:grid-cols-2' }}">
            <x-ui.button size="lg" type="button" wire:click="pay" :disabled="! $payTotal" wire:loading.attr="disabled">{{ $gift ? 'Payer et offrir' : 'Payer' }}{{ $payCount > 1 ? ' '.$payCount.' Pass' : '' }}</x-ui.button>
            @unless ($gift)
                <x-ui.button size="lg" variant="secondary" type="button" wire:click="$set('gift', true)">{{ $payCount > 1 ? 'Offrir ces Pass' : 'Offrir ce Pass' }}</x-ui.button>
            @else
                <button type="button" class="text-[14px] font-medium text-ink-secondary hover:text-ink" wire:click="$set('gift', false)">Annuler le cadeau</button>
            @endunless
        </div>
    </div>
</div>
