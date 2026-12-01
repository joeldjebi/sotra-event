<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Actions\Payments\HandlePaymentNotification;
use App\Contracts\PaymentGateway;
use App\Http\Controllers\Api\V1\Customer\OrderController;
use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Webhook de l'agrégateur (PA-02) : seule source de confirmation d'un paiement, avec la réconciliation.
 */
#[Group(OrderController::PAYMENT_GROUP, OrderController::PAYMENT_GROUP_DESCRIPTION, weight: 3)]
class PaymentWebhookController extends Controller
{
    /**
     * Étape 4 · Confirmation du paiement par FineoPay (serveur à serveur).
     *
     * Appelée par FineoPay, jamais par les applications : jeton vérifié, montant comparé, commande payée et Pass émis.
     * Le serveur vérifie aussi lui-même les transactions FineoPay toutes les 5 minutes, si cette notification n'arrive pas.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $provider, PaymentGateway $gateway, HandlePaymentNotification $handler): JsonResponse
    {
        abort_unless($provider === $gateway->name(), 404);

        $handler->handle($provider, $gateway->parseWebhook($request));

        return response()->json(['received' => true]);
    }
}
