{{-- Retour de la page de paiement FineoPay, hors session du site (vue web de l'app) : attente puis succès ou échec. --}}
<x-layouts.site title="Paiement">
    <div class="py-12 text-center" data-payment-return data-status-url="{{ route('payments.return.status', $payment->provider_reference) }}" data-state="{{ $state }}">
        <div data-when="pending" @class(['hidden' => $state !== 'pending'])>
            <div class="mx-auto size-12 animate-spin rounded-full border-[3px] border-fill border-t-brand"></div>
            <h1 class="mt-5 text-title-2">Paiement en cours de confirmation</h1>
            <p class="mx-auto mt-2 max-w-sm text-[15px] text-ink-secondary">Ne fermez pas cette page : elle se met à jour dès que l'opérateur confirme (en général quelques secondes, parfois quelques minutes).</p>
        </div>
        <div data-when="paid" @class(['hidden' => $state !== 'paid'])>
            <div class="mx-auto grid size-16 place-items-center rounded-full bg-success-soft text-success"><x-ui.icon name="check" class="size-8" /></div>
            <h1 class="mt-5 text-title-2">Paiement confirmé</h1>
            <p class="mx-auto mt-2 max-w-sm text-[15px] text-ink-secondary">Votre Pass est prêt. Retrouvez-le dans l'application ACCES TRANS ou dans « Mes Pass » ; il est aussi envoyé par SMS.</p>
            <div class="mt-6"><x-ui.button :href="route('site.passes.index')">Mes Pass</x-ui.button></div>
        </div>
        <div data-when="failed" @class(['hidden' => $state !== 'failed'])>
            <div class="mx-auto grid size-16 place-items-center rounded-full bg-danger-soft text-danger"><x-ui.icon name="exclamation" class="size-8" /></div>
            <h1 class="mt-5 text-title-2">Paiement non abouti</h1>
            <p class="mx-auto mt-2 max-w-sm text-[15px] text-ink-secondary">Le paiement a été refusé ou annulé. Aucun montant n'a été débité. Vos places restent réservées jusqu'à {{ $payment->order->expires_at->format('H\hi') }} : retournez dans l'application pour réessayer.</p>
            <div class="mt-6"><x-ui.button :href="route('site.orders.pay', $payment->order)">Réessayer sur le site</x-ui.button></div>
        </div>
        <div data-when="expired" @class(['hidden' => $state !== 'expired'])>
            <div class="mx-auto grid size-16 place-items-center rounded-full bg-fill text-ink-secondary"><x-ui.icon name="exclamation" class="size-8" /></div>
            <h1 class="mt-5 text-title-2">Délai de paiement dépassé</h1>
            <p class="mx-auto mt-2 max-w-sm text-[15px] text-ink-secondary">Les places ont été libérées. Si vous avez été débité, le montant vous sera remboursé.</p>
            <div class="mt-6"><x-ui.button :href="route('site.events.show', $payment->order->event->slug)">Recommencer</x-ui.button></div>
        </div>
    </div>
    <script>
        (() => {
            const root = document.querySelector('[data-payment-return]');
            const show = (state) => {
                root.dataset.state = state;
                root.querySelectorAll('[data-when]').forEach((element) => element.classList.toggle('hidden', element.dataset.when !== state));
            };
            const poll = async () => {
                if (root.dataset.state !== 'pending') {
                    return;
                }
                try {
                    const response = await fetch(root.dataset.statusUrl, { headers: { Accept: 'application/json' } });
                    if (response.ok) {
                        show((await response.json()).state);
                    }
                } catch (error) {
                    // Réseau coupé : on réessaie au tour suivant.
                }
                setTimeout(poll, 3000);
            };
            setTimeout(poll, 3000);
        })();
    </script>
</x-layouts.site>
