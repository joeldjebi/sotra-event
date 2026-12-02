<?php

namespace App\Actions\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Support\Facades\Cache;

/**
 * Vérifie tout de suite, auprès de l'agrégateur, un paiement encore en attente : au retour de la page de paiement,
 * pendant la page d'attente et quand l'app interroge le statut. Sans attendre le callback ni la réconciliation des
 * 5 minutes. Une seule interrogation de l'agrégateur par paiement toutes les 10 secondes.
 */
class VerifyPayment
{
    public const INTERVAL_SECONDS = 10;

    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly ApplyPaymentResult $apply,
    ) {}

    /**
     * @param  string|null  $returnReference  référence de transaction reçue au retour de la page de paiement (indice, non preuve)
     */
    public function handle(Payment $payment, ?string $returnReference = null): PaymentStatus
    {
        if ($returnReference !== null && preg_match('/^[A-Za-z0-9_-]{4,64}$/', $returnReference) === 1 && $payment->return_reference === null) {
            $payment->update(['return_reference' => $returnReference]);
        }

        if ($payment->status !== PaymentStatus::Pending || $payment->provider !== $this->gateway->name()
            || ! Cache::add('payment-verify:'.$payment->id, true, self::INTERVAL_SECONDS)) {
            return $payment->status;
        }

        $status = $this->gateway->fetchStatus($payment);

        if ($status !== PaymentStatus::Pending) {
            $this->apply->handle($payment, $status, $status === PaymentStatus::Failed ? 'Paiement refusé ou annulé.' : null);
        }

        return $payment->fresh()->status ?? $status;
    }
}
