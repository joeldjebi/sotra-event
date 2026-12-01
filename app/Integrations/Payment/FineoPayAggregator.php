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
use Illuminate\Support\Carbon;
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
 * Réconciliation (toutes les 5 minutes, sans dépendre du callback) : `GET {base_url}/transactions?page=&limit=`,
 * liste des transactions du compte, de la plus récente à la plus ancienne. Elle ne renvoie pas le `syncRef` : la
 * référence PAY-… est donc écrite à la fin du titre du lien (`payLink.title`), ce qui relie une transaction à notre
 * paiement. Le montant doit correspondre.
 *
 * FineoPay ne documente pas de remboursement : traitement manuel dans la console.
 */
class FineoPayAggregator implements PaymentGateway
{
    public const TOKEN_HEADER = 'X-Callback-Token';

    /** Transactions lues par page lors de la réconciliation, et nombre de pages au plus. */
    public const TRANSACTIONS_PER_PAGE = 50;

    public const TRANSACTIONS_MAX_PAGES = 10;

    /**
     * Transactions récentes déjà lues pendant cette exécution (une seule lecture pour tous les paiements en attente).
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $recentTransactions = null;

    private ?Carbon $transactionsReadUntil = null;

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
        // La référence PAY-… termine le titre : c'est elle qui relie la transaction FineoPay à notre paiement.
        $suffix = " · {$payment->order->quantity} Pass · {$payment->provider_reference}";
        $payload = [
            'title' => Str::limit("ACCES TRANS · {$payment->order->event->name}", 100 - mb_strlen($suffix), '').$suffix,
            'amount' => $payment->amount,
            'syncRef' => $payment->provider_reference,
            'callbackUrl' => $this->callbackUrl(),
        ];

        try {
            $response = Http::timeout((int) config('services.fineopay.timeout', 15))
                ->acceptJson()
                ->withHeaders($this->headers())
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
     * Statut d'un paiement d'après la liste des transactions FineoPay. Introuvable, montant différent ou FineoPay
     * injoignable : reste en attente (vérifié de nouveau au passage suivant).
     */
    public function fetchStatus(Payment $payment): PaymentStatus
    {
        $transaction = collect($this->transactionsSince($payment->created_at->copy()->subMinutes(10)))
            ->first(fn (array $transaction): bool => str_contains((string) data_get($transaction, 'payLink.title'), $payment->provider_reference)
                || str_contains((string) data_get($transaction, 'description'), $payment->provider_reference));

        if ($transaction === null) {
            return PaymentStatus::Pending;
        }

        if ((int) round((float) data_get($transaction, 'amount')) !== $payment->amount) {
            Log::warning('Transaction FineoPay avec un montant différent du paiement', [
                'reference' => $payment->provider_reference, 'expected' => $payment->amount, 'received' => data_get($transaction, 'amount'),
            ]);

            return PaymentStatus::Pending;
        }

        $status = $this->statusFrom((string) data_get($transaction, 'status'));
        $operatorReference = data_get($transaction, 'reference');

        if ($status !== PaymentStatus::Pending && is_string($operatorReference) && $payment->operator_reference === null) {
            $payment->update(['operator_reference' => $operatorReference]);
        }

        return $status;
    }

    /**
     * Transactions du compte depuis une date, de la plus récente à la plus ancienne, lues page par page.
     *
     * @return list<array<string, mixed>>
     */
    private function transactionsSince(Carbon $since): array
    {
        if ($this->recentTransactions !== null && $this->transactionsReadUntil !== null && $this->transactionsReadUntil->lte($since)) {
            return $this->recentTransactions;
        }

        $transactions = [];
        $oldest = null;

        for ($page = 1; $page <= self::TRANSACTIONS_MAX_PAGES; $page++) {
            try {
                $response = Http::timeout((int) config('services.fineopay.timeout', 15))
                    ->acceptJson()
                    ->withHeaders($this->headers())
                    ->get($this->endpoint('/transactions'), ['page' => $page, 'limit' => self::TRANSACTIONS_PER_PAGE]);
            } catch (ConnectionException $exception) {
                Log::warning('FineoPay injoignable pendant la réconciliation', ['error' => $exception->getMessage()]);

                break;
            }

            $batch = $response->successful() ? $response->json('data.transactions') : null;

            if (! is_array($batch) || $batch === []) {
                break;
            }

            array_push($transactions, ...array_values(array_filter($batch, 'is_array')));
            $oldest = collect($batch)->map(fn ($transaction) => data_get($transaction, 'date'))->filter()->min();

            if (count($batch) < self::TRANSACTIONS_PER_PAGE || ($oldest !== null && Carbon::parse($oldest)->lt($since))) {
                break;
            }
        }

        $this->recentTransactions = $transactions;
        $this->transactionsReadUntil = $oldest !== null ? Carbon::parse($oldest) : $since;

        return $transactions;
    }

    private function statusFrom(string $status): PaymentStatus
    {
        return match (Str::lower($status)) {
            'success', 'successful', 'succeeded', 'paid', 'completed' => PaymentStatus::Succeeded,
            'failed', 'failure', 'cancelled', 'canceled', 'rejected', 'expired', 'error' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'businessCode' => (string) config('services.fineopay.business_code'),
            'apiKey' => (string) config('services.fineopay.api_key'),
        ];
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config('services.fineopay.base_url'), '/').'/'.ltrim($path, '/');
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

        $paymentStatus = in_array(Str::lower($status), ['pending', 'initiated', 'processing'], true)
            ? PaymentStatus::Pending
            : ($this->statusFrom($status) === PaymentStatus::Succeeded ? PaymentStatus::Succeeded : PaymentStatus::Failed);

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
