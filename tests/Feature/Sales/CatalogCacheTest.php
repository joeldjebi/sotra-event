<?php

use App\Enums\Offer;
use App\Exceptions\ApiException;

beforeEach(function () {
    config(['eventtrans.performance.catalog_cache_seconds' => 10]);
    $this->event = eventOnSale(seats: 10);
});

it('sert le catalogue public depuis un cache de quelques secondes à l\'ouverture des ventes', function () {
    $this->getJson("/api/v1/events/{$this->event->id}")->assertOk()->assertHeader('X-Cache', 'MISS')
        ->assertJsonPath('data.offers.0.remaining', fn (array $remaining) => $remaining['aller_retour'] === 10);

    paidOrder($this->event, 2);

    // Encore servi depuis le cache, puis recalculé à l'expiration.
    $this->getJson("/api/v1/events/{$this->event->id}")->assertOk()->assertHeader('X-Cache', 'HIT');
    $this->travel(11)->seconds();
    $this->getJson("/api/v1/events/{$this->event->id}")->assertOk()->assertHeader('X-Cache', 'MISS')
        ->assertJsonPath('data.offers.0.remaining', fn (array $remaining) => $remaining['aller_retour'] === 8);
});

it('ne met jamais une erreur en cache et revérifie la capacité à la commande', function () {
    $this->getJson('/api/v1/events/999999')->assertNotFound();
    $this->getJson('/api/v1/events/999999')->assertNotFound()->assertHeaderMissing('X-Cache');

    $this->getJson("/api/v1/events/{$this->event->id}")->assertOk();
    $this->event->offers()->where('offer', Offer::Standard)->update(['seats_per_bus' => 2]);

    // Le catalogue en cache annonce encore 10 places, mais la commande revérifie la capacité.
    $this->getJson("/api/v1/events/{$this->event->id}")->assertHeader('X-Cache', 'HIT')
        ->assertJsonPath('data.offers.0.remaining', fn (array $remaining) => $remaining['aller_retour'] === 10);
    expect(fn () => paidOrder($this->event, 3))->toThrow(ApiException::class, 'Il ne reste que 2 place(s)');
});

it('laisse passer beaucoup d\'appels sans connexion depuis une même adresse (opérateurs mobiles)', function () {
    config(['eventtrans.performance.catalog_cache_seconds' => 0]);

    foreach (range(1, 650) as $call) {
        $response = $this->getJson('/api/v1/categories');
    }

    $response->assertOk();
});
