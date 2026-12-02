<?php

use App\Contracts\PaymentGateway;
use App\Data\RefundResult;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Site\PayOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

const FINEOPAY_CHECKOUT = 'https://dev.fineopay.com/api/v1/business/dev/checkout-link';
const FINEOPAY_LINK = 'https://dev.fineopay.com/api/v1/business/dev/acces_trans/abcdef/checkout';

beforeEach(function () {
    config([
        'eventtrans.drivers.payment' => 'fineopay',
        'services.fineopay.base_url' => 'https://dev.fineopay.com/api/v1/business/dev',
        'services.fineopay.checkout_path' => '/checkout-link',
        'services.fineopay.business_code' => 'acces_trans',
        'services.fineopay.api_key' => 'cle-de-test',
        'services.fineopay.callback_token' => 'jeton-callback',
    ]);

    Http::fake([FINEOPAY_CHECKOUT => Http::response(['success' => true, 'message' => 'Lien de paiement généré avec succès', 'data' => ['checkoutLink' => FINEOPAY_LINK]])]);

    $this->event = eventOnSale(seats: 10);
    $this->customer = Customer::factory()->create(['phone' => '+2250707080839']);
    Sanctum::actingAs($this->customer, ['customer']);
});

function fineoOrder(int $quantity = 2): Order
{
    $reference = test()->postJson('/api/v1/orders', [
        'event_id' => test()->event->id,
        'boarding_point_id' => test()->event->boardingPoints->first()->id,
        'offer' => 'standard',
        'pass_type' => 'aller_retour',
        'quantity' => $quantity,
        'accept_terms' => true,
    ])->assertCreated()->json('data.reference');

    return Order::query()->where('reference', $reference)->sole();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fineoCallback(Payment $payment, array $overrides = [], ?string $token = 'jeton-callback'): TestResponse
{
    $url = '/api/v1/payments/webhook/fineopay'.($token !== null ? '?token='.$token : '');

    return test()->postJson($url, $overrides + [
        'syncRef' => $payment->provider_reference,
        'reference' => 'TRXYQW1744389459349',
        'amount' => $payment->amount,
        'fees' => 1,
        'status' => 'success',
        'clientAccountNumber' => '0707080839',
        'timestamp' => now()->toIso8601String(),
    ]);
}

it('crée le lien de paiement FineoPay et renvoie la page à ouvrir, sans moyen de paiement à choisir', function () {
    $order = fineoOrder();

    $this->postJson("/api/v1/orders/{$order->reference}/pay")
        ->assertStatus(202)
        ->assertJsonPath('data.instructions.redirect_url', FINEOPAY_LINK)
        ->assertJsonPath('data.instructions.simulator_url', null);

    $payment = Payment::query()->sole();

    expect($payment->provider)->toBe('fineopay')
        ->and($payment->method->value)->toBe('fineopay')
        ->and($payment->checkout_url)->toBe(FINEOPAY_LINK);

    Http::assertSent(fn (HttpRequest $request) => $request->url() === FINEOPAY_CHECKOUT
        && $request->header('businessCode') === ['acces_trans']
        && $request->header('apiKey') === ['cle-de-test']
        && $request['amount'] === $order->total
        && $request['syncRef'] === $payment->provider_reference
        && $request['callbackUrl'] === route('api.v1.payments.webhook', ['provider' => 'fineopay']).'?token=jeton-callback'
        && str_starts_with($request['title'], 'ACCES TRANS · ')
        && str_ends_with($request['title'], ' · 2 Pass · '.$payment->provider_reference)
        && mb_strlen($request['title']) <= 100);
});

it('ne propose que FineoPay comme moyen de paiement et refuse un autre moyen', function () {
    $this->getJson('/api/v1/payment-methods')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.method', 'fineopay')
        ->assertJsonPath('data.0.type', 'checkout')
        ->assertJsonPath('data.0.requires_msisdn', false);

    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay", ['method' => 'orange_money', 'msisdn' => '0707080839'])->assertUnprocessable();
});

it('répond 502 et marque le paiement en échec quand FineoPay ne renvoie pas de lien', function () {
    config(['services.fineopay.base_url' => 'https://refus.fineopay.test/api']);
    Http::fake(['https://refus.fineopay.test/*' => Http::response(['success' => false, 'message' => 'apiKey invalide'], 401)]);
    $order = fineoOrder();

    $this->postJson("/api/v1/orders/{$order->reference}/pay")
        ->assertStatus(502)
        ->assertJsonPath('code', 'PAYMENT_PROVIDER_UNAVAILABLE');

    expect(Payment::query()->sole()->status)->toBe(PaymentStatus::Failed)
        ->and($order->fresh()->isPayable())->toBeTrue();
});

it('confirme le paiement au callback FineoPay et émet les Pass une seule fois', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay")->assertStatus(202);
    $payment = Payment::query()->sole();

    fineoCallback($payment)->assertOk();
    fineoCallback($payment)->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->passes()->count())->toBe(2)
        ->and($payment->fresh()->operator_reference)->toBe('TRXYQW1744389459349');

    $this->getJson("/api/v1/orders/{$order->reference}")->assertJsonPath('data.status', 'payee');
});

it('accepte le jeton du callback en en-tête', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();

    $this->withHeader('X-Callback-Token', 'jeton-callback');
    fineoCallback($payment, token: null)->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('refuse un callback sans jeton valide', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();

    fineoCallback($payment, token: null)->assertUnauthorized();
    fineoCallback($payment, token: 'mauvais-jeton')->assertUnauthorized();

    expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
});

it('marque le paiement en échec et laisse réessayer quand FineoPay signale un échec', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();

    fineoCallback($payment, ['status' => 'failed'])->assertOk();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Failed)
        ->and($order->fresh()->isPayable())->toBeTrue();
});

it('n\'applique pas un callback dont le montant diffère du paiement', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();

    fineoCallback($payment, ['amount' => 100])->assertOk();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
});

it('renvoie les remboursements FineoPay au traitement manuel', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");

    $result = app(PaymentGateway::class)->refund(Payment::query()->sole(), 1000, 'RB-1');

    expect($result->status)->toBe(RefundResult::UNSUPPORTED);
});

it('redirige le site vers la page FineoPay puis reprend l\'attente au retour', function () {
    $order = fineoOrder();
    $this->actingAs($this->customer, 'customer');

    Livewire::test(PayOrder::class, ['order' => $order])
        ->assertSet('method', 'fineopay')
        ->call('pay')
        ->assertRedirect(FINEOPAY_LINK);

    Livewire::test(PayOrder::class, ['order' => $order->fresh()])
        ->assertSet('paymentId', Payment::query()->sole()->id)
        ->assertSee('Rouvrir la page de paiement');
});

/**
 * Transaction telle que la renvoie GET /transactions.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fineoTransaction(Payment $payment, array $overrides = []): array
{
    return $overrides + [
        'reference' => 'TRXGMA1796071957697',
        'amount' => $payment->amount,
        'description' => 'Paiement',
        'fees' => 0,
        'clientAccountNumber' => '0707080839',
        'direction' => 'cashin',
        'canal' => 'wave',
        'date' => now()->toIso8601String(),
        'formValue' => [],
        'status' => 'success',
        'payLink' => ['title' => 'ACCES TRANS · Concert · 2 Pass · '.$payment->provider_reference, 'inputs' => null, 'redirectUrl' => ''],
    ];
}

/**
 * @param  list<array<string, mixed>>  $transactions
 */
function fakeFineoTransactions(array $transactions): void
{
    Http::fake([
        'https://dev.fineopay.com/api/v1/business/dev/transactions*' => Http::response([
            'success' => true, 'message' => 'Liste des transactions récupérée avec succès',
            'data' => ['transactions' => $transactions, 'total' => count($transactions)],
        ]),
    ]);
}

it('confirme seul un paiement réussi lu dans les transactions FineoPay, sans callback', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();
    $other = ['reference' => 'TRXAUTRE', 'amount' => 300000, 'status' => 'success', 'date' => now()->toIso8601String(), 'payLink' => ['title' => 'Event | TRINITY ASSINIE | PayOut']];
    fakeFineoTransactions([$other, fineoTransaction($payment)]);

    $this->travel(3)->minutes();
    $this->artisan('payments:reconcile')->assertSuccessful();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->passes()->count())->toBe(2)
        ->and($payment->fresh()->operator_reference)->toBe('TRXGMA1796071957697');

    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/transactions?')
        && $request->header('businessCode') === ['acces_trans']);
});

it('laisse en attente un paiement encore en cours, absent ou au montant différent chez FineoPay', function (string $case) {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();

    fakeFineoTransactions(match ($case) {
        'en cours' => [fineoTransaction($payment, ['status' => 'pending'])],
        'absent' => [],
        'montant différent' => [fineoTransaction($payment, ['amount' => 100])],
    });

    $this->travel(3)->minutes();
    $this->artisan('payments:reconcile')->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
})->with(['en cours', 'absent', 'montant différent']);

it('marque en échec un paiement refusé lu dans les transactions FineoPay', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();
    fakeFineoTransactions([fineoTransaction($payment, ['status' => 'failed'])]);

    $this->travel(3)->minutes();
    $this->artisan('payments:reconcile')->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Failed)
        ->and($order->fresh()->isPayable())->toBeTrue();
});

/**
 * Détail d'une transaction (GET /transactions/{reference}).
 *
 * @param  array<string, mixed>  $transaction
 */
function fakeFineoDetail(string $reference, array $transaction): void
{
    Http::fake([
        "https://dev.fineopay.com/api/v1/business/dev/transactions/{$reference}" => Http::response(['success' => true, 'data' => $transaction]),
        'https://dev.fineopay.com/api/v1/business/dev/transactions*' => Http::response(['success' => true, 'data' => ['transactions' => [], 'total' => 0]]),
    ]);
}

it('demande à FineoPay de renvoyer le spectateur sur la page de retour après le paiement', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay")->assertStatus(202);
    $payment = Payment::query()->sole();

    Http::assertSent(fn (HttpRequest $request) => $request->url() === FINEOPAY_CHECKOUT
        && $request['redirectUrl'] === route('payments.return', $payment->provider_reference)
        && $request['autoRedirect'] === true);
});

it('vérifie le paiement chez FineoPay au retour et affiche le succès, sans croire le statut de l\'adresse', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();
    fakeFineoDetail('TRXOK123', ['reference' => 'TRXOK123', 'syncRef' => $payment->provider_reference, 'amount' => $payment->amount, 'status' => 'success']);

    $this->get("/paiement/retour/{$payment->provider_reference}?reference=TRXOK123&syncRef={$payment->provider_reference}&status=success")
        ->assertOk()
        ->assertSee('data-state="paid"', false)
        ->assertSee('Paiement confirmé');

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment->fresh()->operator_reference)->toBe('TRXOK123');
});

it('ignore au retour une référence FineoPay qui n\'est pas celle de ce paiement', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();
    // Transaction réussie d'un autre paiement, de même montant : ne doit pas payer cette commande.
    fakeFineoDetail('TRXAUTRE', ['reference' => 'TRXAUTRE', 'syncRef' => 'PAY-AUTRECOMMANDE', 'amount' => $payment->amount, 'status' => 'success']);

    $this->get("/paiement/retour/{$payment->provider_reference}?reference=TRXAUTRE&status=success")
        ->assertOk()
        ->assertSee('data-state="pending"', false);

    expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
});

it('renvoie le spectateur connecté au site sur la page de paiement de sa commande', function () {
    $order = fineoOrder();
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();
    fakeFineoDetail('TRXKO', ['reference' => 'TRXKO', 'syncRef' => $payment->provider_reference, 'amount' => $payment->amount, 'status' => 'failed']);

    $this->actingAs($this->customer, 'customer')
        ->get("/paiement/retour/{$payment->provider_reference}?reference=TRXKO&status=failed")
        ->assertRedirect(route('site.orders.pay', $order));

    Livewire::test(PayOrder::class, ['order' => $order->fresh()])->assertSee('Paiement refusé');
});

it('donne à l\'app le statut du paiement vérifié chez FineoPay : en attente, puis payé avec les Pass', function () {
    $order = fineoOrder(1);
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();
    Http::fake(['https://dev.fineopay.com/api/v1/business/dev/transactions*' => Http::sequence()
        ->push(['success' => true, 'data' => ['transactions' => [], 'total' => 0]])
        ->push(['success' => true, 'data' => ['transactions' => [fineoTransaction($payment)], 'total' => 1]])]);

    $this->getJson("/api/v1/orders/{$order->reference}/payment-status")
        ->assertOk()
        ->assertJsonPath('data.state', 'pending')
        ->assertJsonPath('data.passes', []);

    // FineoPay n'est relu qu'une fois toutes les 10 secondes par paiement.
    $this->travel(11)->seconds();

    $this->getJson("/api/v1/orders/{$order->reference}/payment-status")
        ->assertOk()
        ->assertJsonPath('data.state', 'paid')
        ->assertJsonPath('data.order_status', 'payee')
        ->assertJsonCount(1, 'data.passes');
});

it('signale à l\'app un paiement refusé et le statut de la page d\'attente', function () {
    $order = fineoOrder(1);
    $this->postJson("/api/v1/orders/{$order->reference}/pay");
    $payment = Payment::query()->sole();
    fineoCallback($payment, ['status' => 'failed'])->assertOk();

    $this->getJson("/api/v1/orders/{$order->reference}/payment-status")->assertJsonPath('data.state', 'failed');
    $this->getJson("/paiement/retour/{$payment->provider_reference}/statut")->assertJsonPath('state', 'failed');
});
