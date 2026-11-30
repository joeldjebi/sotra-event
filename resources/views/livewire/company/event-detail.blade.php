@php
    $tile = 'rounded-[var(--radius-control)] bg-surface p-3.5 shadow-[var(--shadow-card)] ring-1 ring-hairline';
    $box = 'overflow-x-auto rounded-[var(--radius-card)] bg-surface shadow-[var(--shadow-card)] ring-1 ring-hairline';
    $panel = 'rounded-[var(--radius-card)] bg-surface p-4 shadow-[var(--shadow-card)] ring-1 ring-hairline';
    $fcfa = fn (?int $amount) => $amount === null ? '—' : number_format($amount, 0, ',', ' ');
    $number = fn (int|float|null $value) => $value === null ? '—' : number_format((float) $value, 0, ',', ' ');
    $link = 'font-medium text-brand-text hover:underline';
    $companyShare = 100 - (float) $event->commission_rate;
@endphp

<div class="space-y-8">
    {{-- En-tête : statut, dates clés, actions. --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0 space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <x-ui.badge :tone="$event->status->tone()">{{ $event->status->label() }}</x-ui.badge>
                @if ($event->category)<x-ui.badge>{{ $event->category->name }}</x-ui.badge>@endif
                @if ($event->proposed_at)<span class="text-[13px] text-ink-secondary">Proposé le {{ $event->proposed_at->translatedFormat('j M Y à H\hi') }}</span>@endif
            </div>
            <p class="text-[15px] text-ink-secondary">{{ $event->venue->name }} · {{ $event->starts_at->translatedFormat('l j F Y, H\hi') }} → {{ $event->ends_at->translatedFormat('H\hi') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <x-ui.button variant="secondary" size="sm" :href="route('company.proposed-events')">Tous les événements</x-ui.button>
            @if ($canRespond && $event->status === \App\Enums\EventStatus::Proposed)
                <x-ui.button variant="dark" size="sm" type="button" wire:click="accept" wire:confirm="Accepter « {{ $event->name }} » aux conditions proposées ?">Accepter l'événement</x-ui.button>
            @endif
        </div>
    </div>

    {{-- Indicateurs. --}}
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        <div class="{{ $tile }}"><p class="text-caption font-semibold text-ink-secondary">Pass estimés</p><p class="mt-1 font-rounded text-[22px] leading-none font-semibold tabular-nums">{{ $number($event->estimated_passes) }}</p></div>
        <div class="{{ $tile }}"><p class="text-caption font-semibold text-ink-secondary">Places vendues</p><p class="mt-1 font-rounded text-[22px] leading-none font-semibold tabular-nums">{{ $number(collect($offers)->sum('sold')) }}</p></div>
        <div class="{{ $tile }}"><p class="text-caption font-semibold text-ink-secondary">Capacité fixée</p><p class="mt-1 font-rounded text-[22px] leading-none font-semibold tabular-nums">{{ collect($offers)->contains(fn ($row) => $row['model']->capacity() === null) ? 'Non fixée' : $number(collect($offers)->sum(fn ($row) => $row['model']->capacity())) }}</p></div>
        <div class="{{ $tile }}"><p class="text-caption font-semibold text-ink-secondary">Points d'embarquement</p><p class="mt-1 font-rounded text-[22px] leading-none font-semibold tabular-nums">{{ $event->boardingPoints->whereNull('cancelled_at')->count() }}</p></div>
        <div class="{{ $tile }}"><p class="text-caption font-semibold text-ink-secondary">Part compagnie</p><p class="mt-1 font-rounded text-[22px] leading-none font-semibold">{{ $companyShare }} %</p></div>
        <div class="{{ $tile }}"><p class="text-caption font-semibold text-ink-secondary">Missions aller · retour</p><p class="mt-1 font-rounded text-[22px] leading-none font-semibold tabular-nums">{{ $transport['aller']['missions'] }} · {{ $transport['retour']['missions'] }}</p></div>
    </div>

    <div class="grid gap-8 xl:grid-cols-[minmax(0,1fr)_380px]">
        <div class="min-w-0 space-y-8">
            {{-- Informations. --}}
            <section>
                <x-ui.section-title title="Événement" />
                <div class="grid gap-4 {{ $panel }} sm:grid-cols-[1fr_auto]">
                    <dl class="grid gap-x-6 gap-y-3 text-[14px] sm:grid-cols-2">
                        <div><dt class="text-ink-tertiary">Début</dt><dd class="font-medium">{{ $event->starts_at->translatedFormat('l j F Y, H\hi') }}</dd></div>
                        <div><dt class="text-ink-tertiary">Fin prévue</dt><dd class="font-medium">{{ $event->ends_at->translatedFormat('l j F Y, H\hi') }}</dd></div>
                        <div><dt class="text-ink-tertiary">Ouverture des portes</dt><dd class="font-medium">{{ $event->doors_open_at?->translatedFormat('H\hi') ?? '—' }}</dd></div>
                        <div><dt class="text-ink-tertiary">Lieu</dt><dd class="font-medium">{{ $event->venue->name }}</dd><dd class="text-[13px] text-ink-secondary">{{ collect([$event->venue->address, $event->venue->city])->filter()->join(', ') }}</dd></div>
                        <div><dt class="text-ink-tertiary">Canaux de vente</dt><dd class="font-medium">{{ collect($event->channels)->map(fn ($channel) => \App\Enums\SalesChannel::tryFrom($channel)?->label())->filter()->join(', ') ?: 'À définir' }}</dd></div>
                        <div><dt class="text-ink-tertiary">Vente ouverte le</dt><dd class="font-medium">{{ $event->sale_opened_at?->translatedFormat('j M Y, H\hi') ?? '—' }}</dd></div>
                        @if ($event->description)
                            <div class="sm:col-span-2"><dt class="text-ink-tertiary">Description</dt><dd class="whitespace-pre-line">{{ $event->description }}</dd></div>
                        @endif
                    </dl>
                    @if ($event->visualUrl())
                        <img src="{{ $event->visualUrl() }}" alt="Affiche de {{ $event->name }}" class="h-44 w-auto rounded-[var(--radius-control)] object-cover ring-1 ring-hairline">
                    @endif
                </div>
            </section>

            {{-- Carte. --}}
            <section>
                <x-ui.section-title title="Carte" description="Le lieu (vert), les points d'embarquement et les zones de dépose et de reprise." />
                <x-ui.map :data="$map" :label="'Carte · '.$event->name" :height="380" />
            </section>

            {{-- Offres et capacité. --}}
            <section>
                <x-ui.section-title title="Offres et capacité" description="Capacité = bus × places par bus, en général fixée vers J-2. Tant qu'elle ne l'est pas, l'offre se vend sans limite de places." />
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach ($offers as $row)
                        @php($eventOffer = $row['model'])
                        <div wire:key="offer-card-{{ $eventOffer->id }}" class="{{ $tile }}">
                            <p class="font-semibold">{{ $eventOffer->offer->label() }}</p>
                            <p class="text-[13px] text-ink-secondary">{{ $eventOffer->offer->tagline() }}</p>
                            <p class="mt-2 text-[14px] font-medium">{{ $eventOffer->capacity() ? $eventOffer->bus_count.' bus × '.$eventOffer->seats_per_bus.' places = '.$number($eventOffer->capacity()) : 'Capacité non fixée' }}</p>
                            <p class="text-[13px] text-ink-secondary">{{ $number($row['sold']) }} place(s) vendue(s)@if ($eventOffer->capacity()) · {{ (int) round($row['sold'] * 100 / max(1, $eventOffer->capacity())) }} %@endif</p>
                            @foreach ($row['warnings'] as $warning)
                                <p wire:key="offer-warning-{{ $eventOffer->id }}-{{ $loop->index }}" class="mt-1.5 text-[12px] text-warning">{{ $warning }}</p>
                            @endforeach
                        </div>
                    @endforeach
                </div>
                @can('operations.view')
                    <p class="mt-2 px-1 text-[13px]"><a href="{{ route('company.transport-plan') }}" class="{{ $link }}">Fixer les bus et places dans le Plan de transport</a></p>
                @endcan
            </section>

            {{-- Points d'embarquement. --}}
            <section>
                <x-ui.section-title title="Points d'embarquement" description="Zone tarifaire selon la distance au lieu : 1 (< 15 km), 2 (15 à 25 km), 3 (> 25 km)." />
                <div class="{{ $box }}">
                    <table class="ui-table ui-table--compact">
                        <thead><tr><th>Commune</th><th>Lieu</th><th>Distance</th><th>Zone</th><th>Convocation</th><th>Départ aller</th><th>Départ retour</th>@if ($canSeeSales)<th class="text-right">Pass</th>@endif</tr></thead>
                        <tbody>
                            @foreach ($event->boardingPoints as $point)
                                <tr wire:key="point-{{ $point->id }}" @class(['opacity-55' => $point->cancelled_at])>
                                    <td class="font-medium">{{ $point->commune }}@if ($point->cancelled_at) <x-ui.badge tone="danger" class="ml-1">Annulé</x-ui.badge>@endif</td>
                                    <td>{{ $point->place }}</td>
                                    <td class="tabular-nums whitespace-nowrap">{{ number_format((float) $point->distance_km, 1, ',', ' ') }} km</td>
                                    <td>Zone {{ $point->zone }}@if ($point->zone_forced)<span class="block text-[12px] text-ink-tertiary" title="{{ $point->zone_justification }}">zone forcée</span>@endif</td>
                                    <td class="tabular-nums">{{ $point->boardingCallAt()->format('H:i') }}</td>
                                    <td class="tabular-nums">{{ $point->departure_at->format('H:i') }}@if ($point->travel_minutes)<span class="block text-[12px] text-ink-tertiary">{{ $point->travel_minutes }} min de trajet</span>@endif</td>
                                    <td class="tabular-nums">{{ $point->return_departure_at->format('H:i') }}</td>
                                    @if ($canSeeSales)<td class="text-right tabular-nums">{{ $number($soldByPoint[$point->id] ?? 0) }}</td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- Grille tarifaire. --}}
            <section>
                <x-ui.section-title title="Grille tarifaire" description="Prix en FCFA payés par le spectateur, hors frais de paiement ({{ (float) $event->fee_rate }} % ajoutés au client)." />
                <div class="space-y-4">
                    @forelse ($grid as $passType => $table)
                        <div wire:key="grid-{{ $passType }}" class="{{ $box }}">
                            <table class="ui-table ui-table--compact">
                                <thead><tr><th>{{ $table['label'] }}</th>
                                    @foreach ($event->activeOffers() as $offer)<th wire:key="grid-head-{{ $passType }}-{{ $offer->value }}">{{ $offer->label() }}</th>@endforeach</tr></thead>
                                <tbody>
                                    @foreach ($table['rows'] as $zone => $prices)
                                        <tr wire:key="grid-row-{{ $passType }}-{{ $zone }}"><td class="font-medium">Zone {{ $zone }}</td>
                                            @foreach ($event->activeOffers() as $offer)
                                                <td wire:key="grid-cell-{{ $passType }}-{{ $zone }}-{{ $offer->value }}" class="tabular-nums">{{ $fcfa($prices[$offer->value] ?? null) }}</td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @empty
                        <p class="px-1 text-[14px] text-ink-secondary">Aucun prix défini.</p>
                    @endforelse
                </div>
            </section>

            {{-- Zones de dépose et de reprise. --}}
            <section>
                <x-ui.section-title title="Zones de dépose et de reprise" description="Où les bus déposent les spectateurs à l'aller et les reprennent au retour." />
                <div class="{{ $box }}">
                    <table class="ui-table ui-table--compact">
                        <thead><tr><th>Zone</th><th>Usage</th><th>Heure prévue</th><th>Rayon</th></tr></thead>
                        <tbody>
                            @forelse ($event->dropZones as $dropZone)
                                <tr wire:key="zone-{{ $dropZone->id }}"><td class="font-medium">{{ $dropZone->name }}</td><td>{{ $dropZone->usage->label() }}</td><td class="tabular-nums">{{ $dropZone->scheduled_at?->format('H:i') ?? '—' }}</td><td class="tabular-nums">{{ $dropZone->radius_m }} m</td></tr>
                            @empty
                                <tr><td colspan="4" class="text-ink-secondary">Pas encore définies par ACCES TRANS.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        {{-- Colonne latérale : finances, ventes, transport, contacts, échanges. --}}
        <aside class="min-w-0 space-y-8">
            <section>
                <x-ui.section-title title="Conditions financières" />
                @php($sample = $grid[\App\Enums\PassType::RoundTrip->value]['rows'][$event->usedZones()[0] ?? 1][$event->activeOffers()[0]->value ?? 'standard'] ?? null)
                <dl class="space-y-3 {{ $panel }} text-[14px]">
                    <div class="flex justify-between gap-3"><dt class="text-ink-tertiary">Part de la compagnie</dt><dd class="font-semibold">{{ $companyShare }} % du prix du Pass</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-ink-tertiary">Commission ACCES TRANS</dt><dd class="font-semibold">{{ (float) $event->commission_rate }} %</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-ink-tertiary">Frais de paiement</dt><dd class="font-semibold">{{ (float) $event->fee_rate }} %, payés par le spectateur</dd></div>
                    @if ($sample)
                        <p class="border-t border-hairline pt-3 text-[13px] text-ink-secondary">Exemple : un aller-retour {{ $event->activeOffers()[0]->label() }} en zone {{ $event->usedZones()[0] }} à {{ $fcfa($sample) }} FCFA rapporte {{ $fcfa((int) round($sample * $companyShare / 100)) }} FCFA à la compagnie.</p>
                    @endif
                </dl>
            </section>

            @if ($sales !== null)
                <section>
                    <x-ui.section-title title="Ventes" />
                    <div class="space-y-3 {{ $panel }} text-[14px]">
                        <div class="flex justify-between gap-3"><span class="text-ink-tertiary">Pass vendus</span><span class="font-semibold tabular-nums">{{ $number($sales['sold']) }}</span></div>
                        <div class="flex justify-between gap-3"><span class="text-ink-tertiary">Montant des ventes</span><span class="font-semibold tabular-nums">{{ $fcfa($sales['gross']) }} FCFA</span></div>
                        <div class="flex justify-between gap-3"><span class="text-ink-tertiary">Part de la compagnie</span><span class="font-semibold tabular-nums">{{ $fcfa($sales['company_share']) }} FCFA</span></div>
                        @foreach ($sales['by_offer'] as $row)
                            <div wire:key="sales-offer-{{ $row['offer']->value }}" class="flex justify-between gap-3 text-[13px]"><span class="text-ink-secondary">{{ $row['offer']->label() }}</span><span class="tabular-nums">{{ $number($row['passes']) }} Pass</span></div>
                        @endforeach
                        @foreach ($sales['by_channel'] as $row)
                            <div wire:key="sales-channel-{{ $row['channel']->value }}" class="flex justify-between gap-3 text-[13px]"><span class="text-ink-secondary">{{ $row['channel']->label() }}</span><span class="tabular-nums">{{ $row['share'] }} %</span></div>
                        @endforeach
                        <a href="{{ route('company.sales', ['evenement' => $event->id]) }}" class="block border-t border-hairline pt-3 text-[13px] {{ $link }}">Rapport de ventes détaillé</a>
                    </div>
                </section>
            @endif

            <section>
                <x-ui.section-title title="Transport" />
                <div class="space-y-3 {{ $panel }} text-[14px]">
                    @foreach ($transport as $direction => $row)
                        <div wire:key="transport-{{ $direction }}" class="flex justify-between gap-3">
                            <span class="text-ink-tertiary">Missions {{ mb_strtolower($row['label']) }}</span>
                            <span class="font-semibold tabular-nums">{{ $row['missions'] === 0 ? 'Pas encore générées' : $row['assigned'].' / '.$row['missions'].' affectées' }}</span>
                        </div>
                    @endforeach
                    <div class="flex flex-wrap gap-x-4 gap-y-1 border-t border-hairline pt-3 text-[13px]">
                        @can('operations.view')<a href="{{ route('company.transport-plan') }}" class="{{ $link }}">Plan de transport</a>@endcan
                        @can('fleet.view')<a href="{{ route('company.assignments', ['evenement' => $event->id]) }}" class="{{ $link }}">Bus &amp; affectations</a>@endcan
                        @can('reports.view')<a href="{{ route('company.reports') }}" class="{{ $link }}">Rapports</a>@endcan
                    </div>
                </div>
            </section>

            <section>
                <x-ui.section-title title="Contacts" />
                <dl class="space-y-3 {{ $panel }} text-[14px]">
                    <div><dt class="text-ink-tertiary">Promoteur</dt><dd class="font-medium">{{ $event->promoter->name }}</dd><dd class="text-[13px] text-ink-secondary">{{ collect([$event->promoter->phone, $event->promoter->email])->filter()->join(' · ') }}</dd></div>
                    <div><dt class="text-ink-tertiary">Chef de projet transport</dt>
                        @if ($event->transportLead)
                            <dd class="font-medium">{{ $event->transportLead->name }}</dd><dd class="text-[13px] text-ink-secondary">{{ collect([$event->transportLead->phone, $event->transportLead->email])->filter()->join(' · ') }}</dd>
                        @else
                            <dd class="text-ink-secondary">Non désigné</dd>
                        @endif
                    </div>
                </dl>
            </section>

            <section>
                <x-ui.section-title title="Échanges avec ACCES TRANS" />
                <x-ui.negotiation-thread :messages="$event->negotiations" viewer-side="company" />

                @if ($canRespond)
                    <form wire:submit="negotiate" class="mt-5 space-y-3 {{ $panel }}">
                        <x-ui.select label="Objet" name="subject" wire:model="subject" :options="$subjects" />
                        <x-ui.textarea label="Votre demande" name="message" wire:model="message" placeholder="Ex. : nous proposons 3 500 FCFA en zone 1 pour couvrir le carburant." />
                        @error('event') <p class="text-[13px] text-danger">{{ $message }}</p> @enderror
                        <x-ui.button variant="secondary" size="sm">Envoyer la demande</x-ui.button>
                    </form>
                @endif
            </section>
        </aside>
    </div>
</div>
