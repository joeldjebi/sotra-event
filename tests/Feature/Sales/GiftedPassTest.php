<?php

use App\Actions\Orders\CreateOrder;
use App\Actions\Payments\ApplyPaymentResult;
use App\Actions\Payments\InitiatePayment;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SalesChannel;
use App\Livewire\Site\PassesIndex;
use App\Livewire\Site\PassShow;
use App\Livewire\Site\Trip;
use App\Models\Customer;
use App\Models\Pass;
use App\Models\SmsMessage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    $this->buyer = Customer::factory()->create(['phone' => '+2250700000099', 'first_name' => 'Awa', 'last_name' => 'Koné']);
    $order = app(CreateOrder::class)->handle($this->buyer, $this->event, $this->event->boardingPoints->first()->id, Offer::Standard, PassType::RoundTrip, 1, SalesChannel::App, '0758754662');
    $payment = app(InitiatePayment::class)->handle($order, PaymentMethod::Wave, $this->buyer->phone)['payment'];
    app(ApplyPaymentResult::class)->handle($payment, PaymentStatus::Succeeded);
    $this->pass = Pass::query()->sole();
    $this->beneficiary = Customer::query()->where('phone', '+2250758754662')->sole();
});

it('montre le Pass offert à l\'acheteur, sans QR ni action, et au bénéficiaire avec « offert par »', function () {
    expect($this->pass->holder_id)->toBe($this->beneficiary->id);

    Sanctum::actingAs($this->buyer, ['customer']);
    // Acheté pour quelqu'un d'autre : dans l'historique de l'acheteur (motif « Offert »), plus dans « À venir ».
    $this->getJson('/api/v1/me/passes')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/me/passes?status=history')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.history.reason', 'gifted')
        ->assertJsonPath('data.0.ownership', 'gifted')
        ->assertJsonPath('data.0.qr_token', null)
        ->assertJsonPath('data.0.public_url', null)
        ->assertJsonPath('data.0.wallet.apple_url', null)
        ->assertJsonPath('data.0.gift.offered_to.phone', '+2250758754662')
        ->assertJsonPath('data.0.transferable', false)
        ->assertJsonPath('data.0.cancellation.allowed', false)
        ->assertJsonPath('data.0.cancellation.message', 'Ce Pass appartient maintenant à la personne à qui vous l\'avez offert : elle seule peut l\'annuler.')
        ->assertJsonPath('data.0.sharing.shareable', false);

    $this->postJson("/api/v1/passes/{$this->pass->code}/share", ['phone' => '0505050505'])->assertForbidden();
    $this->postJson("/api/v1/passes/{$this->pass->code}/transfer", ['phone' => '0505050505'])->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');
    $this->postJson("/api/v1/passes/{$this->pass->code}/complaints", ['category' => 'retard', 'details' => 'Le bus était en retard.'])->assertNotFound();

    Sanctum::actingAs($this->beneficiary, ['customer']);
    $this->getJson('/api/v1/me/passes')
        ->assertJsonPath('data.0.ownership', 'owner')
        ->assertJsonPath('data.0.gift.received', true)
        ->assertJsonPath('data.0.gift.offered_by.name', 'Awa Koné')
        ->assertJsonPath('data.0.gift.offered_by.phone', '+2250700000099')
        ->assertJsonPath('data.0.qr_token', fn ($token) => is_string($token) && $token !== '');

    expect(SmsMessage::query()->where('to', '+2250758754662')->value('body'))->toContain('Awa Koné (+2250700000099) vous offre un Pass');
});

it('garde le Pass dans l\'historique de la personne qui l\'a transféré, sans QR', function () {
    Sanctum::actingAs($this->beneficiary, ['customer']);
    $this->postJson("/api/v1/passes/{$this->pass->code}/transfer", ['phone' => '0505050505'])->assertOk();

    $this->getJson('/api/v1/me/passes')->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/me/passes?status=history')
        ->assertJsonPath('data.0.ownership', 'gifted')
        ->assertJsonPath('data.0.history.reason', 'transferred')
        ->assertJsonPath('data.0.qr_token', null)
        ->assertJsonPath('data.0.gift.offered_to.phone', '+2250505050505');

    Sanctum::actingAs(Customer::query()->where('phone', '+2250505050505')->sole(), ['customer']);
    $this->getJson('/api/v1/me/passes')->assertJsonPath('data.0.gift.offered_by.phone', '+2250758754662');
});

it('affiche le Pass offert sur le site : sans QR chez l\'acheteur, « offert par » chez le bénéficiaire', function () {
    $this->actingAs($this->buyer, 'customer');

    Livewire::test(PassesIndex::class)->assertDontSee($this->pass->code);
    Livewire::test(PassesIndex::class)->set('period', 'passes')->assertSee($this->pass->code)->assertSee('Offert à');
    Livewire::test(PassShow::class, ['pass' => $this->pass])
        ->assertSee('Pass offert')
        ->assertSee('vous ne pouvez plus le faire scanner')
        ->assertDontSee('<svg xmlns="http://www.w3.org/2000/svg" version="1.1" width="224"', false)
        ->assertDontSee('Faire une réclamation');

    $this->actingAs($this->beneficiary, 'customer');
    Livewire::test(PassesIndex::class)->assertSee('Cadeau de Awa Koné');
    Livewire::test(PassShow::class, ['pass' => $this->pass->fresh()])->assertSee('Pass offert par')->assertSee('Awa Koné');
});

it('laisse l\'acheteur suivre le bus du Pass qu\'il a offert', function () {
    $this->actingAs($this->buyer, 'customer');

    Livewire::test(Trip::class)->assertSee($this->pass->code);
});
