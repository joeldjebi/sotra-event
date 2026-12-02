<?php

use App\Actions\Orders\CreateOrder;
use App\Actions\Passes\TransferPass;
use App\Actions\Payments\ApplyPaymentResult;
use App\Actions\Payments\InitiatePayment;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\SalesChannel;
use App\Livewire\Admin\CallCenter;
use App\Livewire\Admin\CustomerDetail;
use App\Models\AuditLog;
use App\Models\Customer;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(10, ['name' => 'Concert Ebimpé']);
    $this->customer = Customer::factory()->create(['phone' => '+2250707080839', 'first_name' => 'Awa', 'last_name' => 'Koné']);
    $this->friend = Customer::factory()->create(['phone' => '+2250505050505', 'first_name' => 'Ibou', 'last_name' => 'Traoré']);

    $order = app(CreateOrder::class)->handle($this->customer, $this->event, $this->event->boardingPoints->first()->id, Offer::Standard, PassType::RoundTrip, 2, SalesChannel::App);
    $failed = app(InitiatePayment::class)->handle($order, PaymentMethod::Wave, $this->customer->phone)['payment'];
    app(ApplyPaymentResult::class)->handle($failed, PaymentStatus::Failed, 'Solde insuffisant');
    $payment = app(InitiatePayment::class)->handle($order->fresh(), PaymentMethod::Wave, $this->customer->phone)['payment'];
    app(ApplyPaymentResult::class)->handle($payment, PaymentStatus::Succeeded);

    $this->order = $order->fresh('passes');
    app(TransferPass::class)->handle($this->order->passes->first(), $this->customer, '0505050505');

    $this->actingAs(userWithRole(Role::SuperAdmin));
});

it('ouvre la fiche complète d\'un spectateur depuis la liste et trace la consultation', function () {
    $this->get('/admin/utilisateurs-mobiles')->assertSee(route('admin.mobile-users.customer', $this->customer->id), false);

    $this->get(route('admin.mobile-users.customer', $this->customer->id))
        ->assertOk()
        ->assertSee(['Awa Koné', '+2250707080839', 'Pass achetés', 'Concert Ebimpé', $this->order->reference]);

    expect(AuditLog::query()->where('action', 'customer_viewed')->count())->toBe(1);
});

it('montre commandes, paiements réussis et échoués, Pass, transferts et messages', function () {
    $transferred = $this->order->passes->first()->fresh();

    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->set('tab', 'commandes')
        ->assertSee([$this->order->reference, '2 × Standard aller-retour', 'Solde insuffisant'])
        ->set('tab', 'pass')
        ->assertSee($this->order->passes->last()->fresh()->code)
        ->assertDontSee($transferred->code)
        ->set('tab', 'transferts')
        ->assertSee(['Donné', 'Ibou Traoré · +2250505050505', $transferred->code])
        ->set('tab', 'messages')
        ->assertSee('SMS reçus');

    // Côté bénéficiaire : le Pass reçu, avec son origine.
    Livewire::test(CustomerDetail::class, ['customerId' => $this->friend->id])
        ->set('tab', 'pass')
        ->assertSee([$transferred->code, 'Offert ou transféré par Awa Koné'])
        ->set('tab', 'transferts')
        ->assertSee('Reçu');
});

it('réserve la fiche aux profils qui voient les utilisateurs mobiles', function () {
    $this->actingAs(userWithRole(Role::CallCenter))
        ->get(route('admin.mobile-users.customer', $this->customer->id))
        ->assertForbidden();
});

it('ouvre le centre d\'appel directement sur le spectateur de la fiche', function () {
    Livewire::withQueryParams(['q' => $this->customer->phone])
        ->test(CallCenter::class)
        ->assertSet('customerId', $this->customer->id)
        ->assertSee('Awa');
});
