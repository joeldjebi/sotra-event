<div class="-mx-4 -my-6 min-h-[calc(100vh-3.5rem)] bg-[#0a2540] px-4 py-6 sm:mx-0 sm:my-0 sm:rounded-[32px] sm:p-8">
    @php
        $person = fn (?\App\Models\Customer $customer): string => $customer === null ? '' : ($customer->fullName() !== '' ? $customer->fullName() : $customer->phone);
        $ghost = 'inline-flex h-12 items-center justify-center gap-2 rounded-full text-[15px] font-medium text-white ring-1 ring-white/25 transition hover:bg-white/10 active:scale-[0.98]';
    @endphp
    <div class="mb-5 flex items-center justify-between gap-3">
        <h1 class="text-[28px] font-bold tracking-tight text-white">{{ match ($role) { 'gifted' => 'Pass offert', 'shared_with_me' => 'Pass partagé', default => 'Mon Pass' } }}</h1>
        <x-ui.badge :tone="$pass->status->tone()" class="px-3 py-1 text-[13px]">{{ $pass->pass_type->label() }} · {{ mb_strtolower($pass->status->label()) }}</x-ui.badge>
    </div>

    {{-- Cadeau --}}
    @if ($role === 'gifted')
        <div class="mb-5 flex items-center gap-3 rounded-[18px] bg-white/[0.08] px-4 py-3 text-white ring-1 ring-white/10">
            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-white/15"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12v8a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-8M2 7h20v5H2zM12 21V7M12 7H7.5a2.5 2.5 0 1 1 0-5C11 2 12 7 12 7Zm0 0h4.5a2.5 2.5 0 1 0 0-5C13 2 12 7 12 7Z"/></svg></span>
            <p class="text-[14px] leading-snug">Vous avez offert ce Pass à <span class="font-semibold">{{ $person($pass->holder) }}</span>@if ($person($pass->holder) !== $pass->holder->phone) <span class="text-white/60">· {{ $pass->holder->phone }}</span>@endif.
                <span class="block text-white/60">Le QR est sur son téléphone : vous ne pouvez plus le faire scanner.</span></p>
        </div>
    @elseif ($offeredBy)
        <div class="mb-5 flex items-center gap-3 rounded-[18px] bg-white/[0.08] px-4 py-3 text-white ring-1 ring-white/10">
            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-white/15 text-[14px] font-semibold">{{ mb_strtoupper(mb_substr($person($offeredBy), 0, 1)) }}</span>
            <p class="text-[14px] leading-snug">Pass offert par <span class="font-semibold">{{ $person($offeredBy) }}</span>@if ($person($offeredBy) !== $offeredBy->phone) <span class="text-white/60">· {{ $offeredBy->phone }}</span>@endif</p>
        </div>
    @endif

    {{-- Partage --}}
    @if ($role === 'shared_with_me')
        <div class="mb-5 flex items-center gap-3 rounded-[18px] bg-white/[0.08] px-4 py-3 text-white ring-1 ring-white/10">
            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-white/15 text-[14px] font-semibold">{{ mb_strtoupper(mb_substr($person($pass->holder), 0, 1)) }}</span>
            <p class="text-[14px] leading-snug"><span class="font-semibold">{{ $person($pass->holder) }}</span> partage ce Pass avec vous.<span class="block text-white/60">Même QR : un seul passage par trajet.</span></p>
        </div>
    @elseif ($pass->sharedWith)
        <div class="mb-5 flex items-center gap-3 rounded-[18px] bg-white/[0.08] px-4 py-3 text-white ring-1 ring-white/10">
            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-white/15"><x-ui.icon name="users" class="size-4" /></span>
            <p class="min-w-0 flex-1 text-[14px] leading-snug">Partagé avec <span class="font-semibold">{{ $person($pass->sharedWith) }}</span>@if ($person($pass->sharedWith) !== $pass->sharedWith->phone) <span class="text-white/60">· {{ $pass->sharedWith->phone }}</span>@endif
                <span class="block text-white/60">Depuis le {{ $pass->shared_at?->translatedFormat('j M à H\hi') }}</span></p>
            <button type="button" wire:click="stopSharing" wire:confirm="Arrêter le partage ? Le Pass n'apparaîtra plus chez cette personne." class="shrink-0 text-[13px] font-medium text-white/70 hover:text-white">Arrêter</button>
        </div>
    @endif

    <div class="[&_p.mt-4]:text-white/70">
        @include('site.partials.pass-card', ['pass' => $pass, 'showQr' => $role !== 'gifted'])
    </div>

    <div class="mt-6 grid gap-3 {{ $isOwner && ($pass->isShareable() || $pass->isTransferable()) ? 'grid-cols-2' : '' }}">
        <a href="{{ route('site.trip', ['pass' => $pass->code]) }}" class="col-span-full inline-flex h-12 items-center justify-center rounded-full bg-white text-[15px] font-semibold text-[#0a2540] transition hover:bg-white/90 active:scale-[0.98]">{{ $role === 'gifted' ? 'Suivre le bus' : 'Suivre mon bus' }}</a>
        @if ($isOwner && $pass->isShareable())
            <button type="button" wire:click="$set('showShare', true)" class="{{ $ghost }}">
                <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12M7.5 7.5 12 3l4.5 4.5M5 13v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6"/></svg>
                Partager
            </button>
        @endif
        @if ($isOwner && $pass->isTransferable())
            <button type="button" wire:click="$set('showGift', true)" class="{{ $ghost }}">
                <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12v8a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-8M2 7h20v5H2zM12 21V7M12 7H7.5a2.5 2.5 0 1 1 0-5C11 2 12 7 12 7Zm0 0h4.5a2.5 2.5 0 1 0 0-5C13 2 12 7 12 7Z"/></svg>
                Offrir
            </button>
        @endif
    </div>

    @if ($role !== 'gifted' && $pass->includesOutbound() && $pass->boardingPoint->stops->isNotEmpty())
        {{-- Points d'arrêt : où je monte --}}
        <div class="mt-6 rounded-[22px] bg-white/[0.06] p-5 text-white ring-1 ring-white/10">
            <h2 class="text-[17px] font-semibold">Où montez-vous ?</h2>
            <p class="text-[14px] text-white/70">Le bus s'arrête aussi en route. Même Pass, même QR.</p>
            <ol class="mt-4 text-[14px]">
                <li class="relative flex gap-3 pb-3">
                    <span @class(['relative z-[1] mt-1 size-2.5 shrink-0 rounded-full', 'bg-white' => $pass->boarding_stop_id === null, 'bg-white/30' => $pass->boarding_stop_id !== null])></span>
                    <span class="absolute top-3 bottom-0 left-[4.5px] w-px bg-white/15"></span>
                    <span class="min-w-0 flex-1">{{ $pass->boardingPoint->place }} <span class="text-white/55 tabular-nums">· départ {{ $pass->boardingPoint->departure_at->format('H\hi') }}</span></span>
                </li>
                @foreach ($pass->boardingPoint->stops as $stop)
                    <li wire:key="pass-stop-{{ $stop->id }}" class="relative flex gap-3 pb-3">
                        <span @class(['relative z-[1] mt-1 size-2.5 shrink-0 rounded-full', 'bg-white' => $pass->boarding_stop_id === $stop->id, 'bg-white/30' => $pass->boarding_stop_id !== $stop->id])></span>
                        <span class="absolute top-3 bottom-0 left-[4.5px] w-px bg-white/15"></span>
                        <span class="min-w-0 flex-1">{{ $stop->name }} <span class="text-white/55 tabular-nums">· vers {{ $stop->passageAt()->format('H\hi') }}</span></span>
                    </li>
                @endforeach
                <li class="relative flex gap-3">
                    <span class="relative z-[1] mt-1 size-2.5 shrink-0 rounded-full bg-white/30"></span>
                    <span class="min-w-0 flex-1 text-white/70">{{ $pass->event->venue->name }}</span>
                </li>
            </ol>
            @if ($pass->canChooseStop())
                <label for="stopChoice" class="mt-2 block text-[13px] font-medium text-white/70">Mon arrêt</label>
                <div class="relative mt-1.5">
                    <select id="stopChoice" wire:model.live="stopChoice" class="h-11 w-full cursor-pointer appearance-none rounded-xl bg-white/10 pr-10 pl-3.5 text-[15px] text-white ring-1 ring-white/15 focus:ring-2 focus:ring-white/40 focus:outline-none">
                        <option value="" class="text-ink">Au point de départ · {{ $pass->boardingPoint->place }}</option>
                        @foreach ($pass->boardingPoint->stops as $stop)
                            <option value="{{ $stop->id }}" wire:key="stop-opt-{{ $stop->id }}" class="text-ink">{{ $stop->name }} · vers {{ $stop->passageAt()->format('H\hi') }}</option>
                        @endforeach
                    </select>
                    <x-ui.icon name="chevron-up-down" class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-white/60" />
                </div>
            @elseif ($pass->boardingStop)
                <p class="mt-2 text-[14px] text-white/80">Montée prévue à {{ $pass->boardingStop->name }}.</p>
            @endif
        </div>
    @endif

    @if ($pass->event->postponed_at && $pass->status->value === 'valide')
        <p class="mt-5 rounded-2xl bg-warning/20 px-4 py-3 text-[14px] text-white">
            Événement reporté au {{ $pass->event->starts_at->translatedFormat('l j F à H\hi') }}. Votre Pass reste valable ; vous pouvez aussi demander le remboursement intégral.
        </p>
    @endif

    @if ($refund)
        <p class="mt-5 rounded-2xl bg-white/10 px-4 py-3 text-[14px] text-white">
            Remboursement {{ $refund->reference }} · {{ number_format($refund->amount, 0, ',', ' ') }} FCFA · {{ mb_strtolower($refund->status->label()) }}
        </p>
    @endif

    @if ($notice)
        <p class="mt-5 rounded-2xl bg-white/10 px-4 py-3 text-[14px] text-white" role="status">{{ $notice }}</p>
    @endif

    @if ($role !== 'gifted')
    <div class="mt-6 rounded-[22px] bg-white/[0.06] p-5 text-white ring-1 ring-white/10">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 class="text-[17px] font-semibold">Votre avis et vos réclamations</h2>
                @if ($review)
                    <p class="text-[14px] text-white/70">Avis envoyé · {{ number_format($review->average(), 1, ',', ' ') }}/5. Merci !</p>
                @elseif ($canReview)
                    <p class="text-[14px] text-white/70">Comment s'est passé votre trajet ?</p>
                @else
                    <p class="text-[14px] text-white/70">Vous pourrez donner votre avis après votre trajet.</p>
                @endif
            </div>
            <div class="flex shrink-0 gap-2">
                @if ($canReview)
                    <button type="button" wire:click="$set('showReview', true)" class="h-9 rounded-full bg-white px-4 text-[14px] font-medium text-[#0a2540]">Donner mon avis</button>
                @endif
                <button type="button" wire:click="$set('showComplaint', true)" class="h-9 rounded-full px-4 text-[14px] font-medium text-white ring-1 ring-white/30 hover:bg-white/10">Réclamation</button>
            </div>
        </div>

        @if ($complaints->isNotEmpty())
            <ul class="mt-4 divide-y divide-white/10 border-t border-white/10">
                @foreach ($complaints as $complaint)
                    <li wire:key="complaint-{{ $complaint->id }}" class="py-3 text-[14px]">
                        <div class="flex items-center justify-between gap-3">
                            <span class="font-medium">{{ $complaint->number }} · {{ $complaint->category->label() }}</span>
                            <x-ui.badge :tone="$complaint->status->tone()">{{ $complaint->status->label() }}</x-ui.badge>
                        </div>
                        @if ($complaint->resolution)
                            <p class="mt-1 text-white/70">Réponse : {{ $complaint->resolution }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
    @endif

    @if ($isOwner && $cancellation['allowed'])
        <div class="mt-4 text-center">
            <button type="button" wire:click="$set('showCancel', true)" class="text-[14px] font-medium text-white/70 underline-offset-4 hover:text-white hover:underline">Annuler mon Pass et être remboursé</button>
        </div>
    @elseif ($isOwner && $pass->status->value === 'valide')
        <p class="mt-4 text-center text-[13px] text-white/50">{{ $cancellation['message'] }}</p>
    @endif

    @if ($isOwner)
    <x-ui.sheet model="showCancel" title="Annuler mon Pass" :subtitle="$cancellation['message']">
        <dl class="space-y-3 text-[15px]">
            <div class="flex justify-between"><dt class="text-ink-secondary">Total payé</dt><dd class="tabular-nums">{{ number_format($cancellation['paid'], 0, ',', ' ') }} FCFA</dd></div>
            <div class="flex justify-between"><dt class="text-ink-secondary">Frais d'annulation (8 %)</dt><dd class="tabular-nums">− {{ number_format($cancellation['retained'], 0, ',', ' ') }} FCFA</dd></div>
            <div class="flex justify-between border-t border-hairline pt-3 font-semibold"><dt>Remboursé</dt><dd class="tabular-nums">{{ number_format($cancellation['amount'], 0, ',', ' ') }} FCFA</dd></div>
        </dl>
        @if ($cancellation['deadline'])
            <p class="mt-4 text-[13px] text-ink-secondary">Possible jusqu'au {{ $cancellation['deadline']->translatedFormat('j F à H\hi') }}. Votre QR cessera de fonctionner.</p>
        @endif
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Garder mon Pass</x-ui.button>
            <x-ui.button variant="danger" type="button" wire:click="cancelPass">Annuler le Pass</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
    @endif

    @if ($role !== 'gifted')
    <x-ui.sheet model="showReview" title="Donner mon avis" subtitle="Une note de 1 à 5 par critère.">
        <form id="review-form" wire:submit="sendReview" class="space-y-4">
            @foreach ($criteria as $key => $label)
                <div wire:key="criterion-{{ $key }}">
                    <p class="text-[14px] font-medium">{{ $label }}</p>
                    <div class="mt-1.5 flex gap-1.5" role="radiogroup" aria-label="{{ $label }}">
                        @for ($star = 1; $star <= 5; $star++)
                            <button type="button" role="radio" aria-checked="{{ ($ratings[$key] ?? 0) === $star ? 'true' : 'false' }}" aria-label="{{ $star }} sur 5"
                                    wire:click="$set('ratings.{{ $key }}', {{ $star }})"
                                    @class(['grid size-10 place-items-center rounded-xl text-[20px] ring-1 ring-inset ring-hairline', 'bg-brand text-white' => ($ratings[$key] ?? 0) >= $star, 'text-ink-tertiary' => ($ratings[$key] ?? 0) < $star])>★</button>
                        @endfor
                    </div>
                    @error("ratings.{$key}")<p class="mt-1 text-[13px] text-danger">{{ $message }}</p>@enderror
                </div>
            @endforeach
            <x-ui.textarea label="Commentaire (facultatif)" name="comment" wire:model="comment" rows="3" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="review-form">Envoyer mon avis</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    <x-ui.sheet model="showComplaint" title="Faire une réclamation" subtitle="Elle est transmise à la compagnie ; la réponse vous est envoyée par SMS.">
        <form id="complaint-form" wire:submit="sendComplaint" class="space-y-4">
            <x-ui.select label="Motif" name="category" wire:model="category" :options="$categories" placeholder="Choisir" />
            <x-ui.textarea label="Que s'est-il passé ?" name="details" wire:model="details" rows="4" placeholder="Ex. : le bus retour est parti à 23 h 05 alors que j'étais au point de reprise." />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="complaint-form">Envoyer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
    @endif

    @if ($isOwner)
    <x-ui.sheet model="showShare" title="Partager ce Pass" subtitle="Vous gardez ce Pass. La personne le voit aussi dans ses Pass, avec le même QR (un seul passage par trajet). Elle est prévenue par SMS et WhatsApp, même sans compte.">
        <form id="share-form" wire:submit="share" class="space-y-4">
            <x-ui.input label="Numéro de la personne" name="sharePhone" type="tel" wire:model="sharePhone" placeholder="07 00 00 00 00 ou +33 6 12 34 56 78"
                        hint="Sans l'application, elle retrouvera ce Pass en créant son compte avec ce numéro." />
            @if ($pass->sharedWith)
                <p class="text-[13px] text-ink-secondary">Ce Pass est déjà partagé avec {{ $pass->sharedWith->phone }} : le nouveau numéro le remplacera.</p>
            @endif
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="share-form">Partager</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    <x-ui.sheet model="showGift" title="Offrir ce Pass" subtitle="Le bénéficiaire le reçoit par SMS et WhatsApp. Votre QR cessera de fonctionner.">
        <form id="gift-form" wire:submit="offer" class="space-y-4">
            <x-ui.input label="Numéro du bénéficiaire" name="phone" type="tel" wire:model="phone" placeholder="07 00 00 00 00 ou +33 6 12 34 56 78" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="gift-form">Offrir</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
    @endif
</div>
