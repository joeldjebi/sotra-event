<?php

namespace App\Actions\Payments;

use App\Contracts\PaymentGateway;
use App\Data\PaymentInstructions;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Support\PhoneNumber;
use Illuminate\Support\Str;

/**
 * Lance le paiement d'une commande (SP-09 à SP-13). La commande n'est payée qu'à la confirmation de
 * l'agrégateur (webhook ou réconciliation).
 */
class InitiatePayment
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    /**
     * @return array{payment: Payment, instructions: PaymentInstructions}
     */
    public function handle(Order $order, ?PaymentMethod $method, ?string $msisdn): array
    {
        if (! $order->isPayable()) {
            throw new ApiException('Cette commande ne peut plus être payée. Recommencez votre réservation.', 'ORDER_NOT_PAYABLE');
        }

        // Sans moyen choisi (page hébergée), le premier moyen du pilote ; un moyen que le pilote ne gère pas est refusé.
        $method ??= $this->gateway->methods()[0];

        if (! in_array($method, $this->gateway->methods(), true)) {
            throw new ApiException("{$method->label()} n'est pas proposé. Choisissez un moyen dans GET /payment-methods.", 'PAYMENT_METHOD_UNAVAILABLE');
        }

        if ($method->isMobileMoney()) {
            if ($msisdn === null || ! PhoneNumber::isValid($msisdn)) {
                throw new ApiException('Numéro Mobile Money invalide.', 'INVALID_MSISDN');
            }

            $msisdn = PhoneNumber::parse($msisdn)->e164;
        }

        $payment = $order->payments()->create([
            'provider' => $this->gateway->name(),
            'provider_reference' => 'PAY-'.Str::upper(Str::random(12)),
            'method' => $method,
            'msisdn' => $method->isMobileMoney() ? $msisdn : null,
            'amount' => $order->total,
            'status' => PaymentStatus::Pending,
        ]);

        try {
            $instructions = $this->gateway->initiate($payment);
        } catch (ApiException $exception) {
            $payment->update(['status' => PaymentStatus::Failed, 'failure_reason' => $exception->getMessage()]);

            throw $exception;
        }

        return ['payment' => $payment, 'instructions' => $instructions];
    }
}
