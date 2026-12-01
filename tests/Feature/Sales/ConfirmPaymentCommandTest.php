<?php

use App\Actions\Orders\CreateOrder;
use App\Actions\Payments\InitiatePayment;
use App\Enums\Offer;
use App\Enums\OrderStatus;
use App\Enums\PassType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SalesChannel;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Payment;

function pendingPayment(int $quantity = 2): Payment
{
    $event = eventOnSale(seats: 10);
    $customer = Customer::factory()->create();
    $order = app(CreateOrder::class)->handle($customer, $event, $event->boardingPoints->first()->id, Offer::Standard, PassType::RoundTrip, $quantity, SalesChannel::App);

    return app(InitiatePayment::class)->handle($order, PaymentMethod::Wave, $customer->phone)['payment'];
}

it('valide à la main un paiement en attente, émet les Pass et trace l\'action', function () {
    $payment = pendingPayment();

    $this->artisan('payments:confirm', ['reference' => $payment->provider_reference, '--operator-reference' => 'TRX123', '--force' => true])
        ->expectsOutputToContain('commande '.$payment->order->reference)
        ->expectsOutputToContain('Pass émis')
        ->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->fresh()->operator_reference)->toBe('TRX123')
        ->and($payment->order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment->order->passes()->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'payment_confirmed_manually')->exists())->toBeTrue();
});

it('demande confirmation et ne change rien si on répond non', function () {
    $payment = pendingPayment();

    $this->artisan('payments:confirm', ['reference' => $payment->provider_reference, '--operator-reference' => 'TRX123'])
        ->expectsConfirmation("Valider ce paiement de {$payment->amount} FCFA (transaction TRX123) et émettre les Pass ?", 'no')
        ->assertFailed();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('exige la référence de la transaction pour valider', function () {
    $payment = pendingPayment();

    $this->artisan('payments:confirm', ['reference' => $payment->provider_reference, '--force' => true])->assertFailed();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('refuse à la main un paiement en attente', function () {
    $payment = pendingPayment();

    $this->artisan('payments:confirm', ['reference' => $payment->provider_reference, '--refuse' => true, '--reason' => 'Aucune transaction chez FineoPay', '--force' => true])
        ->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Failed)
        ->and($payment->fresh()->failure_reason)->toBe('Aucune transaction chez FineoPay')
        ->and($payment->order->fresh()->isPayable())->toBeTrue();
});

it('ne touche pas un paiement déjà traité ni une référence inconnue', function () {
    $payment = pendingPayment();
    $payment->update(['status' => PaymentStatus::Succeeded]);

    $this->artisan('payments:confirm', ['reference' => $payment->provider_reference, '--operator-reference' => 'TRX1', '--force' => true])->assertFailed();
    $this->artisan('payments:confirm', ['reference' => 'PAY-INCONNU', '--operator-reference' => 'TRX1', '--force' => true])->assertFailed();
});
