<?php

namespace App\Http\Controllers\Web\Site;

use App\Actions\Payments\VerifyPayment;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Retour de la page de paiement FineoPay (`redirectUrl`) : le statut annoncé dans l'adresse n'est jamais cru, il est
 * relu chez FineoPay. Spectateur connecté au site : retour sur la page de paiement de sa commande (attente, puis
 * son Pass ou l'échec). Sinon (vue web de l'app mobile) : page d'attente qui se met à jour seule et affiche le
 * succès ou l'échec ; l'app peut aussi fermer la vue dès cette adresse et suivre `GET /orders/{order}/payment-status`.
 */
class PaymentReturnController extends Controller
{
    public function show(Request $request, string $reference, VerifyPayment $verify): View|RedirectResponse
    {
        $payment = $this->payment($reference);
        $verify->handle($payment, is_string($request->query('reference')) ? $request->query('reference') : null);

        $customer = auth('customer')->user();

        if ($customer instanceof Customer && $payment->order->customer_id === $customer->id) {
            return redirect()->route('site.orders.pay', $payment->order);
        }

        return view('site.payment-return', ['payment' => $payment, 'state' => self::state($payment->fresh() ?? $payment)]);
    }

    /**
     * État du paiement pour la page d'attente (interrogée toutes les 3 secondes).
     */
    public function status(string $reference, VerifyPayment $verify): JsonResponse
    {
        $payment = $this->payment($reference);
        $verify->handle($payment);

        return response()->json(['state' => self::state($payment->fresh() ?? $payment)]);
    }

    /**
     * `pending` (en attente), `paid` (Pass émis), `failed` (refusé, réessayer), `expired` (délai dépassé).
     */
    public static function state(Payment $payment): string
    {
        $order = $payment->order;

        return match (true) {
            $order->status === OrderStatus::Paid => 'paid',
            $payment->status === PaymentStatus::Failed => 'failed',
            $payment->status === PaymentStatus::Succeeded => 'paid',
            ! $order->isPayable() => 'expired',
            default => 'pending',
        };
    }

    private function payment(string $reference): Payment
    {
        return Payment::query()->with('order.event')->where('provider_reference', $reference)->firstOrFail();
    }
}
