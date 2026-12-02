@use('App\Support\Amount')
@use('App\Enums\PaymentStatus')
@php
    $tone = fn ($status) => match ($status) {
        PaymentStatus::Succeeded => 'success',
        PaymentStatus::Pending => 'warning',
        PaymentStatus::Failed => 'danger',
        default => 'neutral',
    };
    $fineoTone = fn (string $status) => match (strtolower($status)) {
        'success', 'successful', 'succeeded', 'paid', 'completed' => 'success',
        'failed', 'failure', 'cancelled', 'canceled', 'rejected', 'expired', 'error' => 'danger',
        default => 'warning',
    };
@endphp
<div class="space-y-5">
    <x-ui.segmented label="Rubrique">
        <x-ui.segment :active="$tab === 'paiements'" wire:click="$set('tab', 'paiements')">Paiements ACCES TRANS</x-ui.segment>
        <x-ui.segment :active="$tab === 'fineopay'" wire:click="$set('tab', 'fineopay')">Transactions FineoPay (en direct)</x-ui.segment>
    </x-ui.segmented>

    @if ($tab === 'paiements')
        {{-- Filtres --}}
        <div class="flex flex-wrap items-end gap-3">
            <x-ui.search wire:model.live.debounce.400ms="search" placeholder="PAY-…, TRX…, CMD-… ou téléphone" />
            <div class="w-44"><x-ui.select label="Période" name="period" wire:model.live="period" :options="['jour' => 'Aujourd\'hui', '7' => '7 jours', '30' => '30 jours', '90' => '90 jours', 'tout' => 'Tout']" /></div>
            <div class="w-44"><x-ui.select label="Statut" name="status" wire:model.live="status" :options="$statuses" placeholder="Tous" /></div>
        </div>

        {{-- Chiffres de la sélection --}}
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-ui.kpi label="Encaissé" :value="Amount::fcfa((int) $stats->collected)" :hint="$stats->succeeded.' paiement(s) réussi(s)'" />
            <x-ui.kpi label="Échoués" :value="(int) $stats->failed" :hint="'sur '.$stats->total.' tentative(s)'" />
            <x-ui.kpi label="En attente" :value="(int) $stats->pending" hint="Vérifiés seuls toutes les 5 min" />
            <x-ui.kpi label="Taux de réussite" :value="$stats->total > 0 ? round($stats->succeeded / $stats->total * 100).' %' : '—'" hint="Réussis / tentatives" />
        </div>

        <x-ui.table>
            <x-slot:head><th>Date</th><th>Paiement</th><th>Commande</th><th>Spectateur</th><th class="text-right">Montant</th><th>Statut</th><th></th></x-slot:head>
            @forelse ($payments as $payment)
                <tr wire:key="payment-{{ $payment->id }}">
                    <td class="whitespace-nowrap text-ink-secondary">{{ $payment->created_at->format('d/m/Y H\hi') }}</td>
                    <td class="whitespace-nowrap">
                        <span class="font-mono text-[12px] font-semibold">{{ $payment->provider_reference }}</span>
                        <span class="block font-mono text-[12px] text-ink-secondary">{{ $payment->operator_reference ?? 'TRX —' }}</span>
                    </td>
                    <td><span class="font-mono text-[12px]">{{ $payment->order?->reference }}</span><span class="block text-[12px] text-ink-secondary">{{ $payment->order?->event?->name }}</span></td>
                    <td class="whitespace-nowrap">
                        @if ($payment->order?->customer)
                            @can('mobile-users.view')
                                <a href="{{ route('admin.mobile-users.customer', $payment->order->customer->id) }}" class="hover:underline">{{ $payment->order->customer->fullName() ?: $payment->order->customer->phone }}</a>
                            @else
                                {{ $payment->order->customer->fullName() ?: $payment->order->customer->phone }}
                            @endcan
                            <span class="block font-mono text-[12px] text-ink-secondary">{{ $payment->order->customer->phone }}</span>
                        @else
                            —
                        @endif
                    </td>
                    <td class="text-right font-medium whitespace-nowrap tabular-nums">{{ Amount::fcfa($payment->amount) }}</td>
                    <td>
                        <x-ui.badge :tone="$tone($payment->status)">{{ $payment->status->label() }}</x-ui.badge>
                        @if ($payment->failure_reason)<span class="block max-w-56 text-[12px] text-danger">{{ $payment->failure_reason }}</span>@endif
                        @if ($payment->confirmed_at)<span class="block text-[12px] text-ink-secondary">confirmé {{ $payment->confirmed_at->format('d/m H\hi') }}</span>@endif
                    </td>
                    <td class="text-right whitespace-nowrap">
                        @if ($payment->status === PaymentStatus::Pending)
                            <x-ui.button variant="ghost" size="sm" type="button" wire:click="verify({{ $payment->id }})" wire:loading.attr="disabled">Vérifier</x-ui.button>
                        @endif
                        <x-ui.button variant="secondary" size="sm" type="button" wire:click="show({{ $payment->id }})">Détails</x-ui.button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7"><x-ui.empty-state icon="banknotes" title="Aucun paiement" description="Aucune tentative de paiement pour ces filtres." /></td></tr>
            @endforelse
            @if ($payments->hasPages())
                <x-slot:footer>{{ $payments->links() }}</x-slot:footer>
            @endif
        </x-ui.table>
    @else
        @if (! $fineo['available'])
            <x-ui.alert tone="info">Le paiement n'est pas branché sur FineoPay dans cet environnement (pilote simulé) : pas de transactions à lire.</x-ui.alert>
        @else
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-[13px] text-ink-secondary">Transactions du compte FineoPay, lues à l'instant, les plus récentes d'abord{{ $fineo['total'] !== null ? ' · '.$fineo['total'].' au total' : '' }}. « Rapprochée » : liée à un paiement ACCES TRANS (référence PAY-… dans le titre du lien, ou transaction connue).</p>
                <div class="flex items-center gap-2">
                    <x-ui.button size="sm" variant="secondary" type="button" wire:click="fineoPrevious" :disabled="$fineoPage <= 1">Plus récentes</x-ui.button>
                    <span class="text-[13px] tabular-nums">Page {{ $fineoPage }}</span>
                    <x-ui.button size="sm" variant="secondary" type="button" wire:click="fineoNext" :disabled="count($fineo['rows']) < 50">Plus anciennes</x-ui.button>
                    <x-ui.button size="sm" variant="ghost" type="button" wire:click="$refresh">Actualiser</x-ui.button>
                </div>
            </div>

            @if ($fineo['error'])
                <x-ui.alert tone="danger">{{ $fineo['error'] }}</x-ui.alert>
            @endif

            <x-ui.table>
                <x-slot:head><th>Date</th><th>Transaction FineoPay</th><th>Canal · client</th><th class="text-right">Montant</th><th class="text-right">Frais</th><th>Statut FineoPay</th><th>Rapprochement</th></x-slot:head>
                @forelse ($fineo['rows'] as $row)
                    <tr wire:key="fineo-{{ $row['reference'] ?? $loop->index }}">
                        <td class="whitespace-nowrap text-ink-secondary">{{ $row['date'] ? \Illuminate\Support\Carbon::parse($row['date'])->format('d/m/Y H\hi') : '—' }}</td>
                        <td><span class="font-mono text-[12px] font-semibold">{{ $row['reference'] }}</span><span class="block text-[12px] text-ink-secondary">{{ $row['title'] }}</span></td>
                        <td class="whitespace-nowrap">{{ ucfirst((string) $row['canal']) }}<span class="block font-mono text-[12px] text-ink-secondary">{{ $row['client'] }}</span></td>
                        <td class="text-right font-medium whitespace-nowrap tabular-nums">{{ Amount::fcfa($row['amount']) }}</td>
                        <td class="text-right whitespace-nowrap text-ink-secondary tabular-nums">{{ Amount::fcfa($row['fees']) }}</td>
                        <td><x-ui.badge :tone="$fineoTone($row['status'])">{{ $row['status'] ?: '—' }}</x-ui.badge></td>
                        <td class="whitespace-nowrap">
                            @if ($row['payment'])
                                <button type="button" wire:click="show({{ $row['payment']->id }})" class="text-left">
                                    <x-ui.badge tone="success">Rapprochée</x-ui.badge>
                                    <span class="block font-mono text-[12px] text-brand-text hover:underline">{{ $row['payment']->provider_reference }} · {{ $row['payment']->order?->reference }}</span>
                                </button>
                            @elseif (($row['direction'] ?? 'cashin') === 'cashin')
                                <x-ui.badge tone="warning">Non rapprochée</x-ui.badge>
                                <span class="block text-[12px] text-ink-secondary">Aucun paiement ACCES TRANS</span>
                            @else
                                <span class="text-[12px] text-ink-secondary">{{ $row['direction'] }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7"><x-ui.empty-state icon="banknotes" title="Aucune transaction" description="Aucune transaction sur cette page du compte FineoPay." /></td></tr>
                @endforelse
            </x-ui.table>
        @endif
    @endif

    {{-- Détail d'un paiement --}}
    <x-ui.sheet model="showDetails" :title="$viewing ? 'Paiement '.$viewing->provider_reference : 'Paiement'" :subtitle="$viewing?->order?->event?->name">
        @if ($viewing)
            <div class="space-y-6 text-[14px]">
                <dl class="grid grid-cols-2 gap-4">
                    <div><dt class="text-ink-secondary">Statut</dt><dd><x-ui.badge :tone="$tone($viewing->status)">{{ $viewing->status->label() }}</x-ui.badge>@if ($viewing->failure_reason)<span class="block text-[12px] text-danger">{{ $viewing->failure_reason }}</span>@endif</dd></div>
                    <div><dt class="text-ink-secondary">Montant</dt><dd class="font-semibold tabular-nums">{{ Amount::fcfa($viewing->amount) }}</dd></div>
                    <div><dt class="text-ink-secondary">Agrégateur · moyen</dt><dd>{{ $viewing->provider }} · {{ $viewing->method->label() }}@if ($viewing->msisdn) · {{ $viewing->msisdn }}@endif</dd></div>
                    <div><dt class="text-ink-secondary">Transaction FineoPay</dt><dd class="font-mono text-[12px]">{{ $viewing->operator_reference ?? '—' }}@if ($viewing->return_reference && $viewing->return_reference !== $viewing->operator_reference)<span class="block text-ink-secondary">retour : {{ $viewing->return_reference }}</span>@endif</dd></div>
                    <div><dt class="text-ink-secondary">Créé</dt><dd>{{ $viewing->created_at->format('d/m/Y à H\hi:s') }}</dd></div>
                    <div><dt class="text-ink-secondary">Confirmé</dt><dd>{{ $viewing->confirmed_at?->format('d/m/Y à H\hi:s') ?? '—' }}</dd></div>
                    <div class="col-span-2"><dt class="text-ink-secondary">Commande</dt><dd><span class="font-mono">{{ $viewing->order?->reference }}</span> · {{ $viewing->order?->status->label() }} · {{ $viewing->order?->customer?->fullName() }} {{ $viewing->order?->customer?->phone }}</dd></div>
                </dl>

                @if ($viewing->order)
                    <section>
                        <h3 class="font-semibold">Contenu de la commande</h3>
                        <ul class="mt-2 divide-y divide-hairline">
                            @foreach ($viewing->order->items as $item)
                                <li wire:key="vitem-{{ $item->id }}" class="flex justify-between gap-3 py-2"><span>{{ $item->label() }}</span><span class="tabular-nums">{{ Amount::fcfa($item->subtotal) }}</span></li>
                            @endforeach
                            <li class="flex justify-between gap-3 py-2 text-ink-secondary"><span>Frais de paiement</span><span class="tabular-nums">{{ Amount::fcfa($viewing->order->fee_amount) }}</span></li>
                        </ul>
                        @if ($viewing->order->passes->whereNotNull('code')->isNotEmpty())
                            <p class="mt-2 text-[13px] text-ink-secondary">Pass émis : <span class="font-mono">{{ $viewing->order->passes->whereNotNull('code')->pluck('code')->implode(', ') }}</span></p>
                        @endif
                    </section>
                @endif

                <section>
                    <h3 class="font-semibold">Notifications reçues de FineoPay ({{ $callbacks->count() }})</h3>
                    @forelse ($callbacks as $callback)
                        <details wire:key="callback-{{ $callback->id }}" class="mt-2 rounded-xl bg-fill-subtle p-3 ring-1 ring-hairline">
                            <summary class="cursor-pointer text-[13px]">{{ $callback->created_at?->format('d/m/Y H\hi:s') }} · statut « {{ $callback->payload['status'] ?? '—' }} » · {{ $callback->processed_at ? 'traitée' : 'non traitée' }}</summary>
                            <pre class="mt-2 overflow-auto font-mono text-[12px] whitespace-pre">{{ json_encode($callback->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    @empty
                        <p class="mt-1 text-[13px] text-ink-tertiary">Aucune notification directe de FineoPay pour ce paiement (le statut est alors relu chez FineoPay : retour du spectateur, suivi de l'app ou vérification des 5 minutes).</p>
                    @endforelse
                </section>
            </div>
        @endif
        <x-slot:footer>
            @if ($viewing && $viewing->status === PaymentStatus::Pending)
                <x-ui.button type="button" wire:click="verify({{ $viewing->id }})" wire:loading.attr="disabled">Vérifier chez FineoPay</x-ui.button>
            @endif
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Fermer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
</div>
