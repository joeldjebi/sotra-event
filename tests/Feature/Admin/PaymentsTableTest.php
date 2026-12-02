<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Livewire\Admin\PaymentsTable;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

const PT_CHECKOUT = 'https://dev.fineopay.com/api/v1/business/dev/checkout-link';

beforeEach(function () {
    config([
        'eventtrans.drivers.payment' => 'fineopay',
        'services.fineopay.base_url' => 'https://dev.fineopay.com/api/v1/business/dev',
        'services.fineopay.checkout_path' => '/checkout-link',
        'services.fineopay.business_code' => 'acces_trans',
        'services.fineopay.api_key' => 'cle-de-test',
        'services.fineopay.callback_token' => 'jeton-callback',
    ]);

    $this->event = eventOnSale(10, ['name' => 'Concert Fally']);
    $this->customer = Customer::factory()->create(['phone' => '+2250707080839', 'first_name' => 'Awa', 'last_name' => 'Koné']);
    Sanctum::actingAs($this->customer, ['customer']);

    $orderFor = function (): Order {
        $reference = $this->postJson('/api/v1/orders', ['event_id' => $this->event->id, 'boarding_point_id' => $this->event->boardingPoints->first()->id, 'offer' => 'standard', 'pass_type' => 'aller_retour', 'quantity' => 1, 'accept_terms' => true])->json('data.reference');

        return Order::query()->where('reference', $reference)->sole();
    };

    Http::fake([PT_CHECKOUT => Http::response(['success' => true, 'data' => ['checkoutLink' => 'https://dev.fineopay.com/pay/x/checkout']])]);
    $this->paidOrder = $orderFor();
    $this->postJson("/api/v1/orders/{$this->paidOrder->reference}/pay");
    $this->pendingOrder = $orderFor();
    $this->postJson("/api/v1/orders/{$this->pendingOrder->reference}/pay");

    $this->paid = $this->paidOrder->payments()->sole();
    $this->pending = $this->pendingOrder->payments()->sole();

    // Callback FineoPay du premier paiement.
    $this->postJson('/api/v1/payments/webhook/fineopay?token=jeton-callback', [
        'syncRef' => $this->paid->provider_reference, 'reference' => 'TRXPAYE001', 'amount' => $this->paid->amount, 'status' => 'success', 'fees' => 1,
    ])->assertOk();

    $this->actingAs(userWithRole(Role::Operator));
});

it('liste les paiements avec les montants encaissés, les filtres et le détail des notifications FineoPay', function () {
    Livewire::test(PaymentsTable::class)
        ->assertSee([$this->paid->provider_reference, 'TRXPAYE001', $this->pending->provider_reference, 'Awa Koné', 'Concert Fally'])
        ->set('status', PaymentStatus::Pending->value)
        ->assertSee($this->pending->provider_reference)
        ->assertDontSee($this->paid->provider_reference)
        ->set('status', '')
        ->set('search', $this->paidOrder->reference)
        ->assertSee($this->paid->provider_reference)
        ->assertDontSee($this->pending->provider_reference)
        ->call('show', $this->paid->id)
        ->assertSee(['Notifications reçues de FineoPay (1)', 'TRXPAYE001', 'traitée']);
});

it('vérifie un paiement en attente chez FineoPay et l\'applique', function () {
    Http::fake(['https://dev.fineopay.com/api/v1/business/dev/transactions*' => Http::response(['success' => true, 'data' => ['transactions' => [[
        'reference' => 'TRXATTENTE', 'amount' => $this->pending->amount, 'status' => 'success', 'date' => now()->toIso8601String(),
        'payLink' => ['title' => 'ACCES TRANS · 1 Pass · '.$this->pending->provider_reference],
    ]], 'total' => 1]])]);

    Livewire::test(PaymentsTable::class)->call('verify', $this->pending->id);

    expect($this->pending->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($this->pendingOrder->fresh()->status)->toBe(OrderStatus::Paid);
});

it('lit les transactions FineoPay en direct et signale celles sans paiement ACCES TRANS', function () {
    Http::fake(['https://dev.fineopay.com/api/v1/business/dev/transactions*' => Http::response(['success' => true, 'data' => ['transactions' => [
        ['reference' => 'TRXPAYE001', 'amount' => $this->paid->amount, 'fees' => 30, 'status' => 'success', 'canal' => 'wave', 'clientAccountNumber' => '0707080839', 'direction' => 'cashin', 'date' => now()->toIso8601String(), 'payLink' => ['title' => 'ACCES TRANS · 1 Pass · '.$this->paid->provider_reference]],
        ['reference' => 'TRXINCONNUE', 'amount' => 5000, 'fees' => 150, 'status' => 'success', 'canal' => 'orange', 'clientAccountNumber' => '0101010101', 'direction' => 'cashin', 'date' => now()->toIso8601String(), 'payLink' => ['title' => 'Autre lien']],
    ], 'total' => 2]])]);

    Livewire::test(PaymentsTable::class)
        ->set('tab', 'fineopay')
        ->assertSee(['TRXPAYE001', 'Rapprochée', $this->paidOrder->reference, 'TRXINCONNUE', 'Non rapprochée', '2 au total']);
});

it('signale FineoPay injoignable sans casser la page', function () {
    Http::fake(['https://dev.fineopay.com/api/v1/business/dev/transactions*' => Http::response(['message' => 'Unauthorized'], 401)]);

    Livewire::test(PaymentsTable::class)->set('tab', 'fineopay')->assertSee('FineoPay a refusé la lecture des transactions (HTTP 401).');
});

it('réserve la page aux profils qui gèrent les ventes', function () {
    $this->actingAs(userWithRole(Role::CallCenter))->get('/admin/paiements')->assertForbidden();
    $this->actingAs(userWithRole(Role::Operator))->get('/admin/paiements')->assertOk()->assertSee('Paiements');
});
