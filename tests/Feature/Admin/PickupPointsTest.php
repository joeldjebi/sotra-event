<?php

use App\Enums\Role;
use App\Livewire\Admin\Events\BoardingPointsStep;
use App\Livewire\Admin\PickupPointsTable;
use App\Models\Event;
use App\Models\PickupPoint;
use App\Models\PickupPointStop;
use App\Models\Venue;
use Clickbar\Magellan\Data\Geometries\Point;
use Database\Seeders\AbidjanPickupPointsSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(userWithRole(Role::Operator));
    $this->venue = Venue::factory()->create(['location' => Point::makeGeodetic(5.4881, -4.1105)]);
    $this->event = Event::factory()->create(['venue_id' => $this->venue->id, 'starts_at' => '2026-11-15 18:00', 'ends_at' => '2026-11-15 23:00']);
});

it('gère le catalogue : plusieurs points par commune, un seul principal, et leurs arrêts', function () {
    $component = Livewire::test(PickupPointsTable::class)
        ->call('create')
        ->set('commune_code', 'ABO')->set('name', 'Gare d\'Abobo')->set('latitude', '5.4180')->set('longitude', '-4.0200')->set('is_main', true)
        ->call('save')->assertHasNoErrors()
        ->call('create')
        ->set('commune_code', 'ABO')->set('name', 'Pharmacie Siporex')->set('latitude', '5.4100')->set('longitude', '-4.0300')->set('is_main', true)
        ->call('save')->assertHasNoErrors();

    $gare = PickupPoint::query()->where('name', 'Gare d\'Abobo')->sole();
    $pharmacie = PickupPoint::query()->where('name', 'Pharmacie Siporex')->sole();
    expect($gare->fresh()->is_main)->toBeFalse()->and($pharmacie->is_main)->toBeTrue();

    $component->call('manageStops', $pharmacie->id)
        ->set('stop_name', 'Carrefour Samaké')->set('stop_latitude', '5.4050')->set('stop_longitude', '-4.0400')->set('stop_minutes', '10')
        ->call('saveStop')->assertHasNoErrors()
        ->assertSee('Carrefour Samaké');

    expect($pharmacie->stops()->sole()->minutes_after_departure)->toBe(10);

    $this->get(route('admin.pickup-points'))->assertOk()->assertSee('Pharmacie Siporex')->assertSee('Principal');
});

it('reprend le point principal de la commune à l\'étape 2 : position, trajet, horaires et arrêts', function () {
    $main = PickupPoint::factory()->main()->create(['commune_code' => 'ABO', 'name' => 'Pharmacie Siporex', 'travel_minutes' => 45]);
    $main->stops()->create(['name' => 'Carrefour Samaké', 'location' => Point::makeGeodetic(5.405, -4.04), 'minutes_after_departure' => 10, 'position' => 1]);
    PickupPoint::factory()->create(['commune_code' => 'ABO', 'name' => 'Gare d\'Abobo']);

    Livewire::test(BoardingPointsStep::class, ['event' => $this->event])
        ->call('create')
        ->set('commune_code', 'ABO')
        ->assertSet('pickup_point_id', (string) $main->id)
        ->assertSet('place', 'Pharmacie Siporex')
        ->assertSet('latitude', (string) $main->location->getLatitude())
        ->assertSet('travel_minutes', '45')
        // Arrivée 30 min avant le début (18h00 - 45 - 30 = 16h45), retour 30 min après la fin.
        ->assertSet('departure_time', '16:45')
        ->assertSet('return_time', '23:30')
        ->assertSee('Gare d&#039;Abobo', false)
        ->call('save')
        ->assertHasNoErrors();

    $point = $this->event->boardingPoints()->with('stops')->sole();
    expect($point->pickup_point_id)->toBe($main->id)
        ->and($point->place)->toBe('Pharmacie Siporex')
        ->and($point->stops->pluck('name')->all())->toBe(['Carrefour Samaké']);

    // Le catalogue peut changer ensuite : l'événement garde sa copie.
    $main->stops()->delete();
    $main->delete();
    expect($point->fresh(['stops'])->stops)->toHaveCount(1)->and($point->fresh()->pickup_point_id)->toBeNull();
});

it('laisse choisir un autre point de la commune et ignore ceux réservés à un autre lieu', function () {
    PickupPoint::factory()->main()->create(['commune_code' => 'ABO', 'name' => 'Pharmacie Siporex']);
    $gare = PickupPoint::factory()->create(['commune_code' => 'ABO', 'name' => 'Gare d\'Abobo']);
    PickupPoint::factory()->create(['commune_code' => 'ABO', 'name' => 'Rond-point réservé', 'venue_id' => Venue::factory()->create()->id]);

    Livewire::test(BoardingPointsStep::class, ['event' => $this->event])
        ->call('create')
        ->set('commune_code', 'ABO')
        ->assertDontSee('Rond-point réservé')
        ->set('pickup_point_id', (string) $gare->id)
        ->assertSet('place', 'Gare d\'Abobo')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->event->boardingPoints()->sole()->pickup_point_id)->toBe($gare->id);
});

it('laisse saisir librement une commune sans point au catalogue', function () {
    Livewire::test(BoardingPointsStep::class, ['event' => $this->event])
        ->call('create')
        ->set('commune_code', 'YOP')
        ->assertSet('pickup_point_id', '')
        ->assertSet('place', '');
});

it('charge les lieux et un point principal par commune, avec 5 arrêts au plus, sans écraser les corrections', function () {
    $this->seed(AbidjanPickupPointsSeeder::class);

    $communes = array_keys((array) config('eventtrans.communes'));
    $points = PickupPoint::query()->withCount('stops')->get();

    expect($points->pluck('commune_code')->sort()->values()->all())->toBe(collect($communes)->sort()->values()->all())
        ->and($points->every(fn (PickupPoint $point) => $point->is_main && $point->venue_id === null && $point->stops_count >= 1 && $point->stops_count <= 5))->toBeTrue()
        ->and(Venue::query()->where('name', 'Parc des Expositions d\'Abidjan')->exists())->toBeTrue();

    // Arrêts introuvables sur OpenStreetMap : créés à la position du point et signalés.
    $unplaced = PickupPointStop::query()->where('needs_review', true)->with('pickupPoint')->get();
    expect($unplaced->pluck('name')->sort()->values()->all())->toBe(['Cité Eden', 'Grand Marché d\'Anyama'])
        ->and($unplaced->every(fn (PickupPointStop $stop) => $stop->location->getLatitude() === $stop->pickupPoint->location->getLatitude()))->toBeTrue();

    // Rejouer ne crée pas de doublon et garde ce que l'admin a corrigé.
    $gare = PickupPoint::query()->where('commune_code', 'ABO')->sole();
    $gare->update(['travel_minutes' => 40]);
    $venueCount = Venue::query()->count();

    $this->seed(AbidjanPickupPointsSeeder::class);

    expect(PickupPoint::query()->count())->toBe(count($communes))
        ->and(Venue::query()->count())->toBe($venueCount)
        ->and($gare->fresh()->travel_minutes)->toBe(40);
});

it('ne recopie pas dans l\'événement un arrêt dont la position reste à vérifier, et lève le signalement une fois placé', function () {
    $main = PickupPoint::factory()->main()->create(['commune_code' => 'ANY', 'name' => 'Gare d\'Anyama', 'travel_minutes' => 40]);
    $main->stops()->create(['name' => 'Mairie d\'Anyama', 'location' => Point::makeGeodetic(5.507, -4.054), 'minutes_after_departure' => 10, 'position' => 1]);
    $marche = $main->stops()->create(['name' => 'Grand Marché d\'Anyama', 'location' => $main->location, 'minutes_after_departure' => 15, 'position' => 2, 'needs_review' => true]);

    $this->get(route('admin.pickup-points'))->assertOk()->assertSee('Position à vérifier')->assertSee('1 à placer');

    Livewire::test(BoardingPointsStep::class, ['event' => $this->event])
        ->call('create')->set('commune_code', 'ANY')->call('save')->assertHasNoErrors();

    expect($this->event->boardingPoints()->sole()->stops()->pluck('name')->all())->toBe(['Mairie d\'Anyama']);

    Livewire::test(PickupPointsTable::class)
        ->call('manageStops', $main->id)
        ->call('editStop', $marche->id)
        ->set('stop_latitude', '5.4950')->set('stop_longitude', '-4.0520')
        ->call('saveStop')->assertHasNoErrors();

    expect($marche->fresh()->needs_review)->toBeFalse();
});
