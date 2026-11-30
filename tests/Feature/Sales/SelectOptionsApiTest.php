<?php

use App\Enums\EventStatus;
use App\Enums\PassType;

it('liste les points d\'embarquement actifs d\'un événement pour la liste de choix', function () {
    $event = eventOnSale();
    $event->boardingPoints()->first()->replicate()->fill(['place' => 'Ancien arrêt', 'cancelled_at' => now()])->save();

    $this->getJson("/api/v1/events/{$event->id}/boarding-points")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $event->boardingPoints->first()->id)
        ->assertJsonPath('data.0.label', 'Yopougon · Gare Siporex (zone 1)')
        ->assertJsonPath('data.0.zone', 1);
});

it('liste les offres et types de Pass avec le prix de la zone du point choisi', function () {
    $event = eventOnSale(seats: 10);
    $point = $event->boardingPoints->first();
    $event->prices()->where('pass_type', PassType::Return)->delete();

    $response = $this->getJson("/api/v1/events/{$event->id}/offers?boarding_point_id={$point->id}")->assertOk();

    expect($response->json('data.0'))->toMatchArray(['offer' => 'standard', 'label' => 'Standard'])
        ->and(collect($response->json('data.0.pass_types'))->keyBy('pass_type')->map(fn (array $row) => collect($row)->only(['price', 'remaining', 'available'])->all())->all())->toBe([
            'aller_retour' => ['price' => 3000, 'remaining' => 10, 'available' => true],
            'aller_simple' => ['price' => 2000, 'remaining' => 10, 'available' => true],
            'retour_simple' => ['price' => null, 'remaining' => 10, 'available' => false],
        ]);

    $this->getJson("/api/v1/events/{$event->id}/offers?boarding_point_id=999999")->assertNotFound();
});

it('ne liste rien pour un événement qui n\'est pas en vente', function () {
    $event = eventOnSale();
    $event->update(['status' => EventStatus::Draft]);

    $this->getJson("/api/v1/events/{$event->id}/boarding-points")->assertNotFound();
    $this->getJson("/api/v1/events/{$event->id}/offers")->assertNotFound();
});

it('liste les moyens de paiement et indique quand demander le numéro qui paie', function () {
    $methods = collect($this->getJson('/api/v1/payment-methods')->assertOk()->json('data'))->keyBy('method');

    expect($methods->keys()->all())->toBe(['orange_money', 'mtn_momo', 'moov_money', 'wave', 'carte'])
        ->and($methods['wave'])->toMatchArray(['label' => 'Wave', 'type' => 'mobile_money', 'requires_msisdn' => true])
        ->and($methods['carte'])->toMatchArray(['type' => 'card', 'requires_msisdn' => false]);
});
