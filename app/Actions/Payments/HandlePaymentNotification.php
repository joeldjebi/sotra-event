<?php

namespace App\Actions\Payments;

use App\Data\WebhookNotification;
use App\Models\Payment;
use App\Models\PaymentEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Traite un webhook de l'agrégateur (PA-02) : enregistré une seule fois (unicité provider + id),
 * puis appliqué au paiement correspondant, sauf si le montant annoncé diffère du montant demandé.
 */
class HandlePaymentNotification
{
    public function __construct(private readonly ApplyPaymentResult $apply) {}

    public function handle(string $provider, WebhookNotification $notification): void
    {
        $event = DB::transaction(function () use ($provider, $notification): ?PaymentEvent {
            $event = PaymentEvent::query()->lockForUpdate()->firstOrCreate(
                ['provider' => $provider, 'event_id' => $notification->eventId],
                ['provider_reference' => $notification->reference, 'payload' => $notification->payload],
            );

            return $event->processed_at === null ? $event : null;
        });

        if ($event === null) {
            return;
        }

        $payment = Payment::query()->where('provider', $provider)->where('provider_reference', $notification->reference)->first();

        if ($payment === null) {
            Log::warning('Webhook de paiement pour une référence inconnue', ['provider' => $provider, 'reference' => $notification->reference]);
        } elseif ($notification->amount !== null && $notification->amount !== $payment->amount) {
            // Montant différent de celui demandé : jamais appliqué, à examiner par le support.
            Log::warning('Webhook de paiement avec un montant incorrect', [
                'provider' => $provider, 'reference' => $notification->reference, 'expected' => $payment->amount, 'received' => $notification->amount,
            ]);
        } else {
            if ($notification->operatorReference !== null && $payment->operator_reference === null) {
                $payment->update(['operator_reference' => $notification->operatorReference]);
            }

            $this->apply->handle($payment, $notification->status, $notification->failureReason);
        }

        $event->update(['processed_at' => now()]);
    }
}
