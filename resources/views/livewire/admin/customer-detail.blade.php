@use('App\Support\Amount')
@use('App\Enums\OrderStatus')
@use('App\Enums\PaymentStatus')
@php
    $orderTone = fn ($status) => match ($status) {
        OrderStatus::Paid => 'success',
        OrderStatus::PendingPayment => 'warning',
        OrderStatus::RefundRequired, OrderStatus::Failed => 'danger',
        default => 'neutral',
    };
    $paymentTone = fn ($status) => match ($status) {
        PaymentStatus::Succeeded => 'success',
        PaymentStatus::Pending => 'warning',
        PaymentStatus::Failed => 'danger',
        default => 'neutral',
    };
    $person = fn ($someone) => $someone ? trim(($someone->fullName() ?: 'Sans nom').' · '.$someone->phone) : '—';
@endphp
<div class="space-y-6">
    {{-- Identité --}}
    <x-ui.card>
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-[13px] text-ink-secondary"><a href="{{ route('admin.mobile-users') }}" class="hover:underline">Utilisateurs mobiles</a> › Spectateur</p>
                <h1 class="mt-1 text-title-2">{{ $customer->fullName() ?: 'Spectateur sans nom' }}</h1>
                <p class="mt-1 font-mono text-[14px]">{{ $customer->phone }}@if ($customer->email) <span class="font-sans text-ink-secondary">· {{ $customer->email }}</span>@endif</p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($customer->anonymized_at)
                    <x-ui.badge tone="danger">Compte supprimé le {{ $customer->anonymized_at->format('d/m/Y') }}</x-ui.badge>
                @endif
                <x-ui.badge :tone="$customer->password ? 'success' : 'neutral'">{{ $customer->password ? 'Mot de passe' : 'Code SMS seul' }}</x-ui.badge>
                @if ($customer->isDisabled())
                    <x-ui.badge tone="danger">Suspendu</x-ui.badge>
                @endif
                @can('call-center.access')
                    <x-ui.button size="sm" variant="secondary" :href="route('admin.call-center', ['q' => $customer->phone])">Ouvrir au centre d'appel</x-ui.button>
                @endcan
            </div>
        </div>

        @if ($customer->isDisabled())
            <x-ui.alert tone="danger" class="mt-4">Compte suspendu le {{ $customer->disabled_at->format('d/m/Y à H\hi') }} : {{ $customer->disabled_reason }}. Le spectateur ne peut plus se connecter (app et site) ; ses Pass restent valides au bus.</x-ui.alert>
        @endif

        {{-- Actions de la console (droit « gérer les utilisateurs mobiles ») --}}
        @if ($this->canManage() && ! $customer->anonymized_at)
            <div class="mt-4 flex flex-wrap gap-2 border-t border-hairline pt-4">
                <x-ui.button size="sm" variant="secondary" type="button" wire:click="edit">Modifier</x-ui.button>
                @if ($customer->isDisabled())
                    <x-ui.button size="sm" variant="secondary" type="button" wire:click="enable" wire:confirm="Réactiver ce compte ? Le spectateur pourra de nouveau se connecter.">Réactiver</x-ui.button>
                @else
                    <x-ui.button size="sm" variant="secondary" type="button" wire:click="confirmDisable">Suspendre</x-ui.button>
                @endif
                <x-ui.button size="sm" variant="secondary" type="button" wire:click="logoutDevices" wire:confirm="Déconnecter tous les appareils ? Le spectateur devra se reconnecter par code SMS.">Déconnecter les appareils ({{ $customer->tokens_count }})</x-ui.button>
                <x-ui.button size="sm" variant="ghost" type="button" wire:click="confirmDelete" class="text-danger">Supprimer le compte</x-ui.button>
            </div>
        @endif
        <dl class="mt-5 grid gap-x-6 gap-y-3 text-[14px] sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-ink-secondary">Inscrit le</dt><dd class="font-medium">{{ $customer->created_at?->format('d/m/Y à H\hi') }}</dd></div>
            <div><dt class="text-ink-secondary">Dernière connexion</dt><dd class="font-medium">{{ $customer->last_login_at?->format('d/m/Y à H\hi') ?? 'Jamais' }}</dd></div>
            <div><dt class="text-ink-secondary">Sessions ouvertes (app)</dt><dd class="font-medium">{{ $customer->tokens_count }}</dd></div>
            <div><dt class="text-ink-secondary">Téléphones (notifications)</dt><dd class="font-medium">{{ $devices->isEmpty() ? 'Aucun' : $devices->map(fn ($device) => ucfirst($device->platform).($device->last_seen_at ? ' · vu '.$device->last_seen_at->diffForHumans() : ''))->implode(', ') }}</dd></div>
        </dl>
    </x-ui.card>

    {{-- Chiffres clés --}}
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <x-ui.kpi label="Dépensé (commandes payées)" :value="Amount::fcfa($stats['spent'])" :hint="$stats['paid_orders'].' commande(s) payée(s) sur '.$stats['orders']" />
        <x-ui.kpi label="Pass achetés" :value="$stats['passes_bought']" :hint="$givenPasses->count().' offert(s) ou transféré(s)'" />
        <x-ui.kpi label="Pass détenus" :value="$stats['passes_held']" :hint="$passes->where('shared_with_id', $customer->id)->count().' partagé(s) avec lui'" />
        <x-ui.kpi label="Remboursé" :value="Amount::fcfa($stats['refunded'])" :hint="$stats['payments_failed'].' paiement(s) échoué(s)'" />
    </div>

    {{-- Onglets --}}
    <div class="overflow-x-auto">
        <x-ui.segmented label="Rubrique">
            @foreach ([
                'resume' => 'Résumé',
                'commandes' => 'Commandes et paiements ('.$orders->count().')',
                'pass' => 'Pass ('.$passes->count().')',
                'transferts' => 'Transferts et cadeaux ('.($transfers->count() + $givenPasses->count()).')',
                'remboursements' => 'Remboursements ('.$refunds->count().')',
                'reclamations' => 'Réclamations et avis ('.($complaints->count() + $reviews->count()).')',
                'messages' => 'Messages ('.($sms->count() + $notifications->count()).')',
                'api' => 'Réponse de l\'app',
            ] as $value => $label)
                <x-ui.segment wire:key="tab-{{ $value }}" :active="$tab === $value" wire:click="$set('tab', '{{ $value }}')">{{ $label }}</x-ui.segment>
            @endforeach
        </x-ui.segmented>
    </div>

    @if ($tab === 'resume')
        <div class="grid gap-6 lg:grid-cols-2">
            <x-ui.card>
                <h2 class="text-[17px] font-semibold">Dernières commandes</h2>
                <ul class="mt-3 divide-y divide-hairline text-[14px]">
                    @forelse ($orders->take(5) as $order)
                        <li wire:key="sum-order-{{ $order->id }}" class="flex items-center justify-between gap-3 py-2.5">
                            <span class="min-w-0"><span class="font-mono text-[12px]">{{ $order->reference }}</span> · {{ $order->event->name }}<span class="block truncate text-[12px] text-ink-secondary">{{ $order->summary() }}</span></span>
                            <span class="shrink-0 text-right"><span class="block tabular-nums">{{ Amount::fcfa($order->total) }}</span><x-ui.badge :tone="$orderTone($order->status)">{{ $order->status->label() }}</x-ui.badge></span>
                        </li>
                    @empty
                        <li class="py-3 text-ink-tertiary">Aucune commande.</li>
                    @endforelse
                </ul>
            </x-ui.card>
            <x-ui.card>
                <h2 class="text-[17px] font-semibold">Pass détenus</h2>
                <ul class="mt-3 divide-y divide-hairline text-[14px]">
                    @forelse ($passes->take(5) as $pass)
                        <li wire:key="sum-pass-{{ $pass->id }}" class="flex items-center justify-between gap-3 py-2.5">
                            <span class="min-w-0"><span class="font-mono text-[12px]">{{ $pass->code ?? '—' }}</span> · {{ $pass->event->name }}<span class="block text-[12px] text-ink-secondary">{{ $pass->offer->label() }} {{ mb_strtolower($pass->pass_type->label()) }} · {{ $pass->boardingPoint->commune }}</span></span>
                            <x-ui.badge :tone="$pass->status->tone()">{{ $pass->status->label() }}</x-ui.badge>
                        </li>
                    @empty
                        <li class="py-3 text-ink-tertiary">Aucun Pass.</li>
                    @endforelse
                </ul>
            </x-ui.card>
        </div>
    @elseif ($tab === 'commandes')
        @forelse ($orders as $order)
            <x-ui.card wire:key="order-{{ $order->id }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="text-[16px] font-semibold"><span class="font-mono">{{ $order->reference }}</span> · {{ $order->event->name }}</p>
                        <p class="text-[13px] text-ink-secondary">Le {{ $order->created_at->format('d/m/Y à H\hi') }} · canal {{ $order->channel->label() }}@if ($order->paid_at) · payée le {{ $order->paid_at->format('d/m/Y à H\hi') }}@endif
                            @if ($order->beneficiary_phone) · <span class="text-brand-text">offerte au {{ $order->beneficiary_phone }}</span>@endif</p>
                    </div>
                    <div class="flex items-start gap-3">
                        <div class="text-right">
                            <p class="text-[17px] font-semibold tabular-nums">{{ Amount::fcfa($order->total) }}</p>
                            <x-ui.badge :tone="$orderTone($order->status)">{{ $order->status->label() }}</x-ui.badge>
                        </div>
                        <button type="button" wire:click="showApiResponse('order', {{ $order->id }})" class="inline-grid size-8 place-items-center rounded-full text-ink-secondary ring-1 ring-hairline hover:bg-fill hover:text-brand-text" title="Réponse de l'API dans l'app" aria-label="Voir la réponse de l'API"><x-ui.icon name="code" class="size-4" /></button>
                    </div>
                </div>

                <table class="ui-table ui-table--compact mt-4">
                    <thead><tr><th>Ligne</th><th>Point</th><th class="text-right">Prix unitaire</th><th class="text-right">Sous-total</th></tr></thead>
                    <tbody>
                        @foreach ($order->items as $item)
                            <tr wire:key="item-{{ $item->id }}">
                                <td>{{ $item->quantity }} × {{ $item->offer->label() }} {{ mb_strtolower($item->pass_type->label()) }}</td>
                                <td>{{ $item->boardingPoint->commune }} · {{ $item->boardingPoint->place }}</td>
                                <td class="text-right tabular-nums">{{ Amount::fcfa($item->unit_price) }}</td>
                                <td class="text-right tabular-nums">{{ Amount::fcfa($item->subtotal) }}</td>
                            </tr>
                        @endforeach
                        <tr><td colspan="3" class="text-right text-ink-secondary">Frais de paiement</td><td class="text-right tabular-nums">{{ Amount::fcfa($order->fee_amount) }}</td></tr>
                    </tbody>
                </table>

                <h3 class="mt-4 text-[14px] font-semibold">Paiements ({{ $order->payments->count() }})</h3>
                @if ($order->payments->isEmpty())
                    <p class="mt-1 text-[13px] text-ink-tertiary">Aucune tentative de paiement.</p>
                @else
                    <table class="ui-table ui-table--compact mt-2">
                        <thead><tr><th>Référence</th><th>Moyen</th><th>Transaction opérateur</th><th class="text-right">Montant</th><th>Statut</th><th>Date</th></tr></thead>
                        <tbody>
                            @foreach ($order->payments as $payment)
                                <tr wire:key="payment-{{ $payment->id }}">
                                    <td class="font-mono text-[12px]">{{ $payment->provider_reference }}</td>
                                    <td>{{ $payment->method->label() }}@if ($payment->msisdn) <span class="text-ink-secondary">· {{ $payment->msisdn }}</span>@endif</td>
                                    <td class="font-mono text-[12px]">{{ $payment->operator_reference ?? '—' }}</td>
                                    <td class="text-right tabular-nums">{{ Amount::fcfa($payment->amount) }}</td>
                                    <td><x-ui.badge :tone="$paymentTone($payment->status)">{{ $payment->status->label() }}</x-ui.badge>@if ($payment->failure_reason)<span class="block text-[12px] text-danger">{{ $payment->failure_reason }}</span>@endif</td>
                                    <td class="text-ink-secondary">{{ $payment->created_at->format('d/m H\hi') }}@if ($payment->confirmed_at)<span class="block text-[12px]">confirmé {{ $payment->confirmed_at->format('d/m H\hi') }}</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </x-ui.card>
        @empty
            <x-ui.card padding="p-0"><x-ui.empty-state icon="ticket" title="Aucune commande" description="Ce spectateur n'a encore rien commandé." /></x-ui.card>
        @endforelse
    @elseif ($tab === 'pass')
        <x-ui.table>
            <x-slot:head><th>Pass</th><th>Dans l'app</th><th>Événement</th><th>Trajet</th><th>Statut</th><th>Montées</th><th>Origine</th><th></th></x-slot:head>
            @forelse ($passes as $pass)
                <tr wire:key="pass-{{ $pass->id }}">
                    <td class="whitespace-nowrap"><span class="font-mono text-[13px]">{{ $pass->code ?? '—' }}</span>
                        @if ($pass->shared_with_id === $customer->id)<span class="block text-[12px] text-brand-text">Partagé avec lui par {{ $person($pass->holder) }}</span>@endif
                        @if ($pass->holder_id === $customer->id && $pass->sharedWith)<span class="block text-[12px] text-ink-secondary">Partagé avec {{ $person($pass->sharedWith) }}</span>@endif
                    </td>
                    <td class="whitespace-nowrap">
                        @php($role = $roles[$pass->id] ?? 'owner')
                        <x-ui.badge :tone="in_array($pass->id, $historyIds, true) ? 'neutral' : 'brand'">{{ in_array($pass->id, $historyIds, true) ? 'Historique' : 'À venir' }}</x-ui.badge>
                        <span class="block text-[12px] text-ink-secondary">{{ ['owner' => 'Son Pass (QR)', 'shared_with_me' => 'Partagé avec lui (QR)', 'gifted' => 'Offert ou transféré (sans QR)'][$role] ?? $role }}</span>
                    </td>
                    <td>{{ $pass->event->name }}<span class="block text-[12px] text-ink-secondary">{{ $pass->event->starts_at->format('d/m/Y') }}</span></td>
                    <td>{{ $pass->offer->label() }} · {{ mb_strtolower($pass->pass_type->label()) }}<span class="block text-[12px] text-ink-secondary">{{ $pass->boardingPoint->commune }} · {{ $pass->boardingPoint->place }}</span></td>
                    <td><x-ui.badge :tone="$pass->status->tone()">{{ $pass->status->label() }}</x-ui.badge>@if ($pass->refund)<span class="block text-[12px] text-ink-secondary">Remboursement {{ mb_strtolower($pass->refund->status->label()) }}</span>@endif</td>
                    <td class="text-[13px]">
                        @forelse ($pass->scans as $scan)
                            <span wire:key="scan-{{ $scan->id }}" class="block {{ in_array($scan->result->value, ['vert', 'orange'], true) ? '' : 'text-danger' }}">{{ $scan->segment->label() }} · {{ $scan->scanned_at->format('d/m H\hi') }} · {{ $scan->result->value }}{{ $scan->reason ? ' ('.$scan->reason->label().')' : '' }}</span>
                        @empty
                            <span class="text-ink-tertiary">Pas encore scanné</span>
                        @endforelse
                    </td>
                    <td class="text-[13px] text-ink-secondary">
                        @if ($pass->holder_id !== $customer->id && $pass->shared_with_id !== $customer->id)
                            Donné à {{ $person($pass->holder) }}
                        @elseif ($pass->order && $pass->order->customer_id !== $customer->id)
                            Offert ou transféré par {{ $person($pass->order->customer) }}
                        @else
                            Commande <span class="font-mono">{{ $pass->order?->reference }}</span>
                        @endif
                    </td>
                    <td class="text-right"><button type="button" wire:click="showApiResponse('pass', {{ $pass->id }})" class="inline-grid size-8 place-items-center rounded-full text-ink-secondary ring-1 ring-hairline hover:bg-fill hover:text-brand-text" title="Réponse de l'API dans l'app" aria-label="Voir la réponse de l'API"><x-ui.icon name="code" class="size-4" /></button></td>
                </tr>
            @empty
                <tr><td colspan="8"><x-ui.empty-state icon="ticket" title="Aucun Pass" description="Ni acheté, ni reçu, ni partagé." /></td></tr>
            @endforelse
        </x-ui.table>
    @elseif ($tab === 'transferts')
        <x-ui.table>
            <x-slot:head><th>Date</th><th>Pass</th><th>Sens</th><th>Autre personne</th><th></th></x-slot:head>
            @forelse ($transfers as $transfer)
                @php($outgoing = $transfer->from_customer_id === $customer->id)
                <tr wire:key="transfer-{{ $transfer->id }}">
                    <td class="text-ink-secondary">{{ $transfer->created_at->format('d/m/Y à H\hi') }}</td>
                    <td><span class="font-mono text-[13px]">{{ $transfer->pass?->code }}</span><span class="block text-[12px] text-ink-secondary">{{ $transfer->pass?->event?->name }}</span></td>
                    <td><x-ui.badge :tone="$outgoing ? 'warning' : 'success'">{{ $outgoing ? 'Donné' : 'Reçu' }}</x-ui.badge></td>
                    <td>{{ $person($outgoing ? $transfer->to : $transfer->from) }}</td>
                    <td class="text-right">@if ($transfer->pass)<button type="button" wire:click="showApiResponse('pass', {{ $transfer->pass->id }})" class="inline-grid size-8 place-items-center rounded-full text-ink-secondary ring-1 ring-hairline hover:bg-fill hover:text-brand-text" title="Réponse de l'API dans l'app" aria-label="Voir la réponse de l'API"><x-ui.icon name="code" class="size-4" /></button>@endif</td>
                </tr>
            @empty
                <tr><td colspan="5"><x-ui.empty-state icon="users" title="Aucun transfert" description="Pass donnés ou reçus après l'achat." /></td></tr>
            @endforelse
        </x-ui.table>

        <x-ui.card>
            <h2 class="text-[17px] font-semibold">Pass achetés pour d'autres ({{ $givenPasses->count() }})</h2>
            <p class="text-[13px] text-ink-secondary">Payés par ce spectateur, détenus aujourd'hui par quelqu'un d'autre (cadeau à l'achat ou transfert).</p>
            <ul class="mt-3 divide-y divide-hairline text-[14px]">
                @forelse ($givenPasses as $pass)
                    <li wire:key="given-{{ $pass->id }}" class="flex justify-between gap-3 py-2.5">
                        <span><span class="font-mono text-[13px]">{{ $pass->code ?? '—' }}</span> · {{ $pass->offer->label() }} {{ mb_strtolower($pass->pass_type->label()) }}</span>
                        <span class="flex items-center gap-3 text-ink-secondary">{{ $person($pass->holder) }} <button type="button" wire:click="showApiResponse('pass', {{ $pass->id }})" class="inline-grid size-8 place-items-center rounded-full text-ink-secondary ring-1 ring-hairline hover:bg-fill hover:text-brand-text" title="Réponse de l'API dans l'app" aria-label="Voir la réponse de l'API"><x-ui.icon name="code" class="size-4" /></button></span>
                    </li>
                @empty
                    <li class="py-3 text-ink-tertiary">Aucun.</li>
                @endforelse
            </ul>
        </x-ui.card>
    @elseif ($tab === 'remboursements')
        <x-ui.table>
            <x-slot:head><th>Référence</th><th>Pass</th><th>Motif</th><th class="text-right">Payé</th><th class="text-right">Remboursé</th><th>Statut</th><th>Traité</th></x-slot:head>
            @forelse ($refunds as $refund)
                <tr wire:key="refund-{{ $refund->id }}">
                    <td class="font-mono text-[12px]">{{ $refund->reference }}</td>
                    <td><span class="font-mono text-[13px]">{{ $refund->pass?->code }}</span><span class="block text-[12px] text-ink-secondary">{{ $refund->event?->name }}</span></td>
                    <td>{{ $refund->reason->label() }}</td>
                    <td class="text-right tabular-nums">{{ Amount::fcfa($refund->paid_amount) }}</td>
                    <td class="text-right font-medium tabular-nums">{{ Amount::fcfa($refund->amount) }}</td>
                    <td><x-ui.badge :tone="$refund->status->tone()">{{ $refund->status->label() }}</x-ui.badge>@if ($refund->failure_reason)<span class="block text-[12px] text-danger">{{ $refund->failure_reason }}</span>@endif</td>
                    <td class="text-ink-secondary">{{ $refund->refunded_at?->format('d/m/Y') ?? 'avant le '.$refund->due_at->format('d/m/Y') }}@if ($refund->processor)<span class="block text-[12px]">par {{ $refund->processor->name }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7"><x-ui.empty-state icon="banknotes" title="Aucun remboursement" description="Annulations de Pass, événements annulés ou paiements tardifs." /></td></tr>
            @endforelse
        </x-ui.table>
    @elseif ($tab === 'reclamations')
        <x-ui.table>
            <x-slot:head><th>Réclamation</th><th>Événement</th><th>Catégorie</th><th>Statut</th><th>Réponse</th></x-slot:head>
            @forelse ($complaints as $complaint)
                <tr wire:key="complaint-{{ $complaint->id }}">
                    <td><span class="font-mono text-[12px]">{{ $complaint->number }}</span><span class="block font-medium">{{ $complaint->title }}</span><span class="block text-[12px] text-ink-secondary">{{ $complaint->created_at->format('d/m/Y à H\hi') }}</span></td>
                    <td>{{ $complaint->event?->name }}</td>
                    <td>{{ $complaint->category->label() }}</td>
                    <td><x-ui.badge :tone="$complaint->status->tone()">{{ $complaint->status->label() }}</x-ui.badge></td>
                    <td class="max-w-80 text-[13px] text-ink-secondary">{{ $complaint->resolution ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5"><x-ui.empty-state icon="lifebuoy" title="Aucune réclamation" description="" /></td></tr>
            @endforelse
        </x-ui.table>

        <x-ui.table>
            <x-slot:head><th>Avis</th><th>Événement</th><th class="text-right">Note moyenne</th><th>Commentaire</th></x-slot:head>
            @forelse ($reviews as $review)
                <tr wire:key="review-{{ $review->id }}">
                    <td class="text-ink-secondary">{{ $review->created_at->format('d/m/Y') }}<span class="block font-mono text-[12px]">{{ $review->pass?->code }}</span></td>
                    <td>{{ $review->event?->name }}</td>
                    <td class="text-right font-medium tabular-nums">{{ number_format($review->average(), 1, ',', ' ') }} / 5</td>
                    <td class="max-w-96 text-[13px]">{{ $review->comment ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="4"><x-ui.empty-state icon="star" title="Aucun avis" description="" /></td></tr>
            @endforelse
        </x-ui.table>
    @elseif ($tab === 'api')
        <x-ui.card>
            <div x-data="{ copied: false }" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="font-mono text-[15px] font-semibold">GET /api/v1/me/passes?status={{ $appListStatus }}{{ $appListGrouped ? '&group=event' : '' }}</h2>
                        <p class="text-[13px] text-ink-secondary">Exactement la réponse que l'app de ce spectateur reçoit (même requête que l'API). Secrets du QR masqués.</p>
                    </div>
                    <x-ui.segmented label="Vue">
                        @foreach (['history' => 'Historique', 'upcoming' => 'À venir', 'purchased' => 'Mes achats', 'all' => 'Tout'] as $value => $label)
                            <x-ui.segment wire:key="app-list-{{ $value }}" :active="$appListStatus === $value" wire:click="$set('appListStatus', '{{ $value }}')">{{ $label }}</x-ui.segment>
                        @endforeach
                    </x-ui.segmented>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-4">
                        <label class="inline-flex items-center gap-2 text-[13px] font-medium">
                            <input type="checkbox" wire:model.live="appListGrouped" class="size-4 rounded accent-[var(--color-brand)]">
                            Regroupé par événement (<span class="font-mono">group=event</span>, accordéon de l'app)
                        </label>
                        <p class="text-[13px] text-ink-secondary">{{ count(json_decode($appListJson, true)['data'] ?? []) }} {{ $appListGrouped ? 'événement(s)' : 'Pass' }} dans la réponse</p>
                    </div>
                    <button type="button" class="text-[13px] font-medium text-brand-text hover:underline" x-on:click="navigator.clipboard.writeText($refs.list.innerText); copied = true; setTimeout(() => copied = false, 2000)" x-text="copied ? 'Copié' : 'Copier le JSON'">Copier le JSON</button>
                </div>
                <pre x-ref="list" class="max-h-[70vh] overflow-auto rounded-xl bg-fill-subtle p-4 font-mono text-[12px] leading-relaxed whitespace-pre text-ink ring-1 ring-hairline">{{ $appListJson }}</pre>
            </div>
        </x-ui.card>
    @else
        <div class="grid gap-6 lg:grid-cols-2">
            <x-ui.card>
                <h2 class="text-[17px] font-semibold">SMS reçus ({{ $sms->count() }})</h2>
                <ul class="mt-3 divide-y divide-hairline text-[13px]">
                    @forelse ($sms as $message)
                        <li wire:key="sms-{{ $message->id }}" class="py-2.5">
                            <div class="flex justify-between gap-3"><span class="text-ink-secondary">{{ $message->created_at?->format('d/m/Y H\hi') }}</span><x-ui.badge :tone="in_array($message->status, ['sent', 'delivered'], true) ? 'success' : ($message->status === 'failed' ? 'danger' : 'neutral')">{{ $message->status }}</x-ui.badge></div>
                            <p class="mt-1">{{ $message->body }}</p>
                            @if ($message->error)<p class="text-danger">{{ $message->error }}</p>@endif
                        </li>
                    @empty
                        <li class="py-3 text-ink-tertiary">Aucun SMS.</li>
                    @endforelse
                </ul>
            </x-ui.card>
            <x-ui.card>
                <h2 class="text-[17px] font-semibold">Notifications et WhatsApp ({{ $notifications->count() }})</h2>
                <ul class="mt-3 divide-y divide-hairline text-[13px]">
                    @forelse ($notifications as $message)
                        <li wire:key="notif-{{ $message->id }}" class="py-2.5">
                            <div class="flex justify-between gap-3"><span class="text-ink-secondary">{{ $message->created_at?->format('d/m/Y H\hi') }} · {{ $message->channel }}</span><x-ui.badge :tone="$message->status === 'sent' ? 'success' : ($message->status === 'failed' ? 'danger' : 'neutral')">{{ $message->status }}</x-ui.badge></div>
                            <p class="mt-1 font-medium">{{ $message->template }}</p>
                            <p class="text-ink-secondary">{{ $message->body }}</p>
                        </li>
                    @empty
                        <li class="py-3 text-ink-tertiary">Aucune notification.</li>
                    @endforelse
                </ul>
            </x-ui.card>
        </div>
    @endif


    {{-- Réponse de l'API telle que l'app du spectateur la reçoit --}}
    <x-ui.sheet model="showApi" title="Réponse de l'API dans l'app" :subtitle="$apiTitle.' · vue par '.($customer->fullName() ?: $customer->phone)">
        <div x-data="{ copied: false }" class="space-y-3">
            <p class="text-[13px] text-ink-secondary">Exactement ce que l'application de ce spectateur reçoit. Les secrets du QR (jeton signé, secret du code tournant, liens signés) sont masqués.</p>
            <div class="flex justify-end">
                <button type="button" class="text-[13px] font-medium text-brand-text hover:underline" x-on:click="navigator.clipboard.writeText($refs.json.innerText); copied = true; setTimeout(() => copied = false, 2000)" x-text="copied ? 'Copié' : 'Copier le JSON'">Copier le JSON</button>
            </div>
            <pre x-ref="json" class="max-h-[65vh] overflow-auto rounded-xl bg-fill-subtle p-4 font-mono text-[12px] leading-relaxed whitespace-pre text-ink ring-1 ring-hairline">{{ $apiJson }}</pre>
        </div>
    </x-ui.sheet>

    {{-- Modifier le profil --}}
    <x-ui.sheet model="showEdit" title="Modifier le spectateur">
        <form id="customer-edit" wire:submit="saveProfile" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.input label="Prénom" name="firstName" wire:model="firstName" />
                <x-ui.input label="Nom" name="lastName" wire:model="lastName" />
            </div>
            <x-ui.input label="Téléphone" name="phone" type="tel" wire:model="phone" hint="C'est son identifiant de connexion : il se connectera avec ce numéro." />
            <x-ui.input label="E-mail (facultatif)" name="email" type="email" wire:model="email" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="customer-edit">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    {{-- Suspendre --}}
    <x-ui.sheet model="showDisable" title="Suspendre le compte">
        <form id="customer-disable" wire:submit="disable" class="space-y-4">
            <p class="text-[14px] text-ink-secondary">Le spectateur ne pourra plus se connecter (app et site) et ses appareils sont déconnectés. Ses Pass déjà achetés restent valides au bus. Réactivable à tout moment.</p>
            <x-ui.textarea label="Motif (visible dans la fiche et le journal)" name="disableReason" wire:model="disableReason" placeholder="Fraude au paiement, abus signalé, demande du titulaire…" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="customer-disable">Suspendre</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    {{-- Supprimer --}}
    <x-ui.sheet model="showDelete" title="Supprimer le compte">
        <form id="customer-delete" wire:submit="deleteAccount" class="space-y-4">
            <x-ui.alert tone="danger">Définitif : numéro, nom, e-mail, connexions, codes et messages sont effacés. Les ventes restent pour la comptabilité, sans lien avec la personne. Impossible tant qu'il détient un Pass pour un événement à venir (l'annuler d'abord au centre d'appel).</x-ui.alert>
            <x-ui.input label="Saisissez SUPPRIMER pour confirmer" name="deleteConfirmation" wire:model="deleteConfirmation" autocomplete="off" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="customer-delete" class="bg-danger hover:bg-danger">Supprimer définitivement</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
</div>
