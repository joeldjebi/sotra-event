<?php

namespace App\Integrations\Payment;

use App\Contracts\PaymentGateway;
use App\Data\PaymentInstructions;
use App\Data\RefundResult;
use App\Data\WebhookNotification;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\ApiException;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Agrégateur FineoPay (PAYMENT_DRIVER=fineopay), sur le modèle de l'intégration TOO AUTO :
 *
 * 1. `POST {base_url}{checkout_path}` (en-têtes `businessCode` et `apiKey`) avec `title`, `amount`, `syncRef`
 *    (notre référence PAY-…) et `callbackUrl` → `data.checkoutLink`, la page de paiement hébergée où le spectateur
 *    choisit Orange Money, MTN, Moov, Wave ou la carte ;
 * 2. FineoPay appelle `callbackUrl` (`/api/v1/payments/webhook/fineopay`) avec `syncRef`, `reference`, `amount`,
 *    `status` (`success` ou un échec), `clientAccountNumber` et `timestamp`. Le callback n'est pas signé : il est
 *    protégé par un jeton partagé (FINEOPAY_CALLBACK_TOKEN), passé dans l'URL ou en en-tête `X-Callback-Token`.
 *
 * FineoPay ne documente ni consultation de statut ni remboursement : la réconciliation laisse le paiement en
 * attente (la commande expire, un paiement tardif part en remboursement) et les remboursements passent en
 * traitement manuel dans la console.
 */
class FineoPayAggregator implements PaymentGateway
{
    public const TOKEN_HEADER = 'X-Callback-Token';

    public function name(): string
    {
        return 'fineopay';
    }

    public function methods(): array
    {
        return [PaymentMethod::FineoPay];
    }

    public function initiate(Payment $payment): PaymentInstructions
    {
        $payment->loadMissing('order.event');
        $payload = [
            'title' => Str::limit("ACCES TRANS · {$payment->order->event->name} · {$payment->order->quantity} Pass", 100, ''),
            'amount' => $payment->amount,
            'syncRef' => $payment->provider_reference,
            'callbackUrl' => $this->callbackUrl(),
        ];

        try {
            $response = Http::timeout((int) config('services.fineopay.timeout', 15))
                ->acceptJson()
                ->withHeaders([
                    'businessCode' => (string) config('services.fineopay.business_code'),
                    'apiKey' => (string) config('services.fineopay.api_key'),
                ])
                ->post($this->checkoutUrl(), $payload);
        } catch (ConnectionException $exception) {
            Log::error('FineoPay injoignable', ['reference' => $payment->provider_reference, 'error' => $exception->getMessage()]);

            throw $this->unavailable();
        }

        $checkoutLink = $response->json('data.checkoutLink');

        if (! $response->successful() || ! is_string($checkoutLink) || $checkoutLink === '') {
            Log::error('FineoPay n\'a pas renvoyé de lien de paiement', [
                'reference' => $payment->provider_reference,
                'http_status' => $response->status(),
                'body' => $response->json() ?? Str::limit($response->body(), 500),
            ]);

            throw $this->unavailable();
        }

        $payment->update(['checkout_url' => $checkoutLink]);

        return new PaymentInstructions(
            message: 'Finalisez le paiement sur la page sécurisée FineoPay : Orange Money, MTN MoMo, Moov Money, Wave ou carte bancaire.',
            redirectUrl: $checkoutLink,
        );
    }

    /**
     * Aucune consultation de statut documentée par FineoPay : seul le callback confirme le paiement.
     */
    public function fetchStatus(Payment $payment): PaymentStatus
    {
        return PaymentStatus::Pending;
    }

    public function parseWebhook(Request $request): WebhookNotification
    {
        $token = $request->header(self::TOKEN_HEADER) ?? $request->header('X-FineoPay-Token') ?? $request->query('token');
        $expected = (string) config('services.fineopay.callback_token');

        if ($expected === '' || ! is_string($token) || ! hash_equals($expected, $token)) {
            Log::warning('Callback FineoPay refusé : jeton invalide', ['sync_ref' => $request->input('syncRef'), 'ip' => $request->ip()]);
            abort(401, 'Jeton de callback invalide.');
        }

        $syncRef = $request->input('syncRef');
        $reference = $request->input('reference');
        $status = $request->input('status');

        abort_unless(is_string($syncRef) && $syncRef !== '' && is_string($status) && $status !== '' && is_numeric($request->input('amount')), 400, 'Callback FineoPay mal formé.');

        $paymentStatus = match (Str::lower($status)) {
            'success', 'successful', 'succeeded', 'paid' => PaymentStatus::Succeeded,
            'pending', 'initiated', 'processing' => PaymentStatus::Pending,
            default => PaymentStatus::Failed,
        };

        return new WebhookNotification(
            eventId: implode(':', [$syncRef, is_string($reference) ? $reference : '-', Str::lower($status)]),
            reference: $syncRef,
            status: $paymentStatus,
            payload: $request->only(['syncRef', 'reference', 'amount', 'fees', 'status', 'clientAccountNumber', 'timestamp']),
            failureReason: $paymentStatus === PaymentStatus::Failed ? "Paiement refusé ou annulé ({$status})." : null,
            amount: (int) round((float) $request->input('amount')),
            operatorReference: is_string($reference) && $reference !== '' ? $reference : null,
        );
    }

    /**
     * Aucun remboursement par API documenté : traitement manuel dans la console (Remboursements).
     */
    public function refund(Payment $payment, int $amount, string $reference): RefundResult
    {
        return RefundResult::unsupported('FineoPay : remboursement par API non disponible, à effectuer manuellement.');
    }

    public function checkoutUrl(): string
    {
        return rtrim((string) config('services.fineopay.base_url'), '/').'/'.ltrim((string) config('services.fineopay.checkout_path'), '/');
    }

    /**
     * Adresse de callback transmise à FineoPay à chaque paiement, avec le jeton partagé.
     */
    public function callbackUrl(): string
    {
        $url = route('api.v1.payments.webhook', ['provider' => $this->name()]);
        $token = (string) config('services.fineopay.callback_token');

        return $token === '' ? $url : $url.'?token='.urlencode($token);
    }

    private function unavailable(): ApiException
    {
        return new ApiException('Le service de paiement est momentanément indisponible. Réessayez dans un instant.', 'PAYMENT_PROVIDER_UNAVAILABLE', 502);
    }
}
