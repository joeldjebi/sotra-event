<?php

use App\Actions\Payments\ApplyPaymentResult;
use App\Actions\Payments\InitiatePayment;
use App\Enums\Offer;
use App\Enums\OrderStatus;
use App\Enums\PassType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Site\ChoosePass;
use App\Livewire\Site\PayOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Pass;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    // Deuxième point (Cocody, zone 1) et offre Premium à 4 places.
    $this->cocody = $this->event->boardingPoints()->create([
        'commune' => 'Cocody', 'commune_code' => 'COC', 'place' => 'Riviera 2', 'location' => Point::makeGeodetic(5.36, -3.98),
        'distance_km' => 10, 'zone' => 1, 'departure_at' => '2026-11-15 16:00', 'return_departure_at' => '2026-11-15 23:30', 'travel_minutes' => 30,
    ]);
    $this->yopougon = $this->event->boardingPoints->first();
    $this->event->offers()->create(['offer' => Offer::Premium, 'bus_count' => 1, 'seats_per_bus' => 4]);

    foreach ([[PassType::RoundTrip, 6000], [PassType::Outbound, 4000], [PassType::Return, 4000]] as [$type, $price]) {
        $this->event->prices()->create(['zone' => 1, 'offer' => Offer::Premium, 'pass_type' => $type, 'price' => $price]);
    }

    $this->customer = Customer::factory()->create();
    Sanctum::actingAs($this->customer, ['customer']);
});

/**
 * @param  list<array<string, mixed>>  $items
 */
function multiOrder(array $items): TestResponse
{
    return test()->postJson('/api/v1/orders', ['event_id' => test()->event->id, 'items' => $items, 'accept_terms' => true]);
}

it('réunit plusieurs Pass de types, offres et points différents dans une seule commande', function () {
    $reference = multiOrder([
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'premium', 'pass_type' => 'aller_retour', 'quantity' => 2],
        ['boarding_point_id' => $this->cocody->id, 'offer' => 'standard', 'pass_type' => 'aller_simple', 'quantity' => 1],
    ])
        ->assertCreated()
        ->assertJsonPath('data.quantity', 3)
        ->assertJsonPath('data.subtotal', 14000)
        ->assertJsonPath('data.fee_amount', 280)
        ->assertJsonPath('data.total', 14280)
        ->assertJsonCount(2, 'data.items')
        ->assertJsonPath('data.items.0.offer', 'premium')
        ->assertJsonPath('data.items.0.quantity', 2)
        ->assertJsonPath('data.items.1.boarding_point.commune', 'Cocody')
        ->assertJsonPath('data.items.1.pass_type', 'aller_simple')
        ->json('data.reference');

    $order = Order::query()->where('reference', $reference)->sole();
    $passes = $order->passes()->orderBy('id')->get();

    expect($passes)->toHaveCount(3)
        ->and($passes->map(fn (Pass $pass) => [$pass->offer, $pass->pass_type, $pass->boarding_point_id, $pass->price])->all())->toBe([
            [Offer::Premium, PassType::RoundTrip, $this->yopougon->id, 6000],
            [Offer::Premium, PassType::RoundTrip, $this->yopougon->id, 6000],
            [Offer::Standard, PassType::Outbound, $this->cocody->id, 2000],
        ]);

    // Paiement : un seul pour toute la commande, chaque Pass prend le code de la commune de son point.
    $payment = app(InitiatePayment::class)->handle($order, PaymentMethod::Wave, $this->customer->phone)['payment'];
    app(ApplyPaymentResult::class)->handle($payment, PaymentStatus::Succeeded);

    expect($payment->amount)->toBe(14280)
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->passes()->orderBy('id')->pluck('code')->map(fn (string $code) => substr($code, -3))->all())->toBe(['YOP', 'YOP', 'COC']);
});

it('chiffre une commande à plusieurs lignes sans rien réserver', function () {
    $this->postJson('/api/v1/orders/quote', ['event_id' => $this->event->id, 'items' => [
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'standard', 'pass_type' => 'aller_retour', 'quantity' => 1],
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'standard', 'pass_type' => 'aller_retour', 'quantity' => 1],
        ['boarding_point_id' => $this->cocody->id, 'offer' => 'premium', 'pass_type' => 'retour_simple', 'quantity' => 1],
    ]])
        ->assertOk()
        ->assertJsonPath('data.quantity', 3)
        ->assertJsonPath('data.total', 10200)
        // Lignes identiques regroupées.
        ->assertJsonCount(2, 'data.items')
        ->assertJsonPath('data.items.0.quantity', 2)
        ->assertJsonPath('data.items.1.offer_label', 'Premium');

    expect(Order::query()->count())->toBe(0);
});

it('ne réserve rien si une des lignes n\'a plus de place (tout ou rien)', function () {
    multiOrder([
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'standard', 'pass_type' => 'aller_retour', 'quantity' => 2],
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'premium', 'pass_type' => 'aller_retour', 'quantity' => 5],
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CAPACITY_REACHED')
        ->assertJsonPath('message', 'Il ne reste que 4 place(s) en Premium.');

    expect(Order::query()->count())->toBe(0)->and(Pass::query()->count())->toBe(0);
});

it('compte ensemble les places de toutes les lignes d\'une même offre, sens par sens', function () {
    // Premium : 4 places. 3 aller-retour + 2 allers simples = 5 places à l'aller.
    multiOrder([
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'premium', 'pass_type' => 'aller_retour', 'quantity' => 3],
        ['boarding_point_id' => $this->cocody->id, 'offer' => 'premium', 'pass_type' => 'aller_simple', 'quantity' => 2],
    ])->assertStatus(409);

    // 3 aller-retour + 1 aller simple + 1 retour simple : 4 places dans chaque sens.
    multiOrder([
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'premium', 'pass_type' => 'aller_retour', 'quantity' => 3],
        ['boarding_point_id' => $this->cocody->id, 'offer' => 'premium', 'pass_type' => 'aller_simple', 'quantity' => 1],
        ['boarding_point_id' => $this->cocody->id, 'offer' => 'premium', 'pass_type' => 'retour_simple', 'quantity' => 1],
    ])->assertCreated()->assertJsonPath('data.quantity', 5);
});

it('limite une commande à 10 Pass au total, toutes lignes confondues', function () {
    multiOrder([
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'standard', 'pass_type' => 'aller_retour', 'quantity' => 6],
        ['boarding_point_id' => $this->cocody->id, 'offer' => 'standard', 'pass_type' => 'aller_simple', 'quantity' => 5],
    ])->assertStatus(422)->assertJsonPath('code', 'QUANTITY_OUT_OF_RANGE');
});

it('accepte toujours l\'ancien format à une ligne', function () {
    $this->postJson('/api/v1/orders', [
        'event_id' => $this->event->id, 'boarding_point_id' => $this->cocody->id, 'offer' => 'premium', 'pass_type' => 'aller_retour', 'quantity' => 2, 'accept_terms' => true,
    ])->assertCreated()->assertJsonPath('data.offer', 'premium')->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.quantity', 2);
});

it('compose une commande à plusieurs lignes sur le site et la paie en une fois', function () {
    $this->actingAs($this->customer, 'customer');

    $component = Livewire::test(ChoosePass::class, ['slug' => $this->event->slug])
        ->set('pointId', $this->yopougon->id)->set('offer', 'premium')->set('passType', 'aller_retour')
        ->call('increment')
        ->call('addToCart')
        ->set('pointId', $this->cocody->id)->set('offer', 'standard')->set('passType', 'aller_simple')
        ->call('addToCart')
        ->assertSee('Ma commande · 3 Pass')
        ->assertSee('Payer 3 Pass')
        ->set('acceptTerms', true)
        ->call('pay');

    $order = Order::query()->sole();
    $component->assertRedirect(route('site.orders.pay', $order));

    expect($order->items)->toHaveCount(2)
        ->and($order->total)->toBe(14280)
        ->and(session('cart.'.$this->event->id))->toBeNull();

    Livewire::test(PayOrder::class, ['order' => $order])
        ->assertSee('Pass Premium aller-retour × 2')
        ->assertSee('Cocody · Riviera 2');
});

it('retire une ligne du panier', function () {
    $this->actingAs($this->customer, 'customer');

    Livewire::test(ChoosePass::class, ['slug' => $this->event->slug])
        ->call('addToCart')
        ->set('offer', 'premium')
        ->call('addToCart')
        ->assertSee('Ma commande · 2 Pass')
        ->call('removeFromCart', 0)
        ->assertSee('Ma commande · 1 Pass');
});

it('répond en français avec un code stable quand l\'événement n\'existe pas ou n\'est pas en vente', function () {
    $this->postJson('/api/v1/orders', ['event_id' => 999999, 'items' => [
        ['boarding_point_id' => $this->yopougon->id, 'offer' => 'standard', 'pass_type' => 'aller_retour', 'quantity' => 1],
    ], 'accept_terms' => true])
        ->assertNotFound()
        ->assertJsonPath('code', 'EVENT_NOT_FOUND')
        ->assertJsonPath('message', 'Événement introuvable ou pas en vente sur l\'application : prenez son identifiant dans GET /events.');

    $this->getJson('/api/v1/orders/CMD-INCONNUE')->assertNotFound()->assertJsonPath('code', 'ORDER_NOT_FOUND');
    $this->getJson('/api/v1/adresse-inexistante')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('signale un corps JSON mal formé au lieu de dire que tous les champs manquent', function () {
    $this->call('POST', '/api/v1/orders', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        '{"event_id": 5, "items": [{"boarding_point_id": 21 "offer": "standard"}]}')
        ->assertStatus(400)
        ->assertJsonPath('code', 'INVALID_JSON');
});

it('traduit en français les champs obligatoires sans items', function () {
    $this->postJson('/api/v1/orders', ['event_id' => $this->event->id, 'accept_terms' => true])
        ->assertStatus(422)
        ->assertJsonPath('errors.offer.0', 'Le champ offre est obligatoire quand lignes de la commande (items) n\'est pas renseigné.');
});
