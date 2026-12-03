<?php

use App\Actions\Orders\CreateOrder;
use App\Enums\Direction;
use App\Enums\Offer;
use App\Enums\PassStatus;
use App\Enums\PassType;
use App\Enums\Role;
use App\Enums\SalesChannel;
use App\Enums\StaffRole;
use App\Livewire\Admin\Events\BoardingPointsStep;
use App\Livewire\Site\ChoosePass;
use App\Livewire\Site\PassShow;
use App\Models\BoardingStop;
use App\Models\Customer;
use App\Models\Mission;
use App\Models\Order;
use App\Models\OutboundMessage;
use App\Models\SmsMessage;
use App\Models\Staff;
use App\Services\Operations\MissionPlanner;
use App\Services\Sales\PassTokenService;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    $this->point = $this->event->boardingPoints->first();
    $this->stop = BoardingStop::factory()->create([
        'boarding_point_id' => $this->point->id, 'name' => 'Carrefour Lavage', 'location' => Point::makeGeodetic(5.40, -4.08), 'minutes_after_departure' => 12,
    ]);
});

function stopPushesTo(Customer $customer): Collection
{
    return OutboundMessage::query()->where('channel', 'push')->where('recipient', 'customer:'.$customer->id)->orderBy('id')->get()
        ->filter(fn (OutboundMessage $message) => ($message->meta['type'] ?? null) === 'trip_step')->values();
}

it('permet à l\'admin d\'ajouter, modifier et supprimer les points d\'arrêt d\'un point', function () {
    $this->actingAs(userWithRole(Role::Operator));

    $component = Livewire::test(BoardingPointsStep::class, ['event' => $this->event])
        ->call('manageStops', $this->point->id)
        ->assertSee('Carrefour Lavage')
        ->set('stop_name', 'Pharmacie Ananeraie')->set('stop_latitude', '5.36')->set('stop_longitude', '-4.07')
        ->set('stop_minutes', '45')
        ->call('saveStop')
        ->assertHasErrors('stop_minutes')
        ->set('stop_minutes', '6')
        ->call('saveStop')
        ->assertHasNoErrors();

    $added = BoardingStop::query()->where('name', 'Pharmacie Ananeraie')->sole();
    expect($added->passageAt()->format('H:i'))->toBe('15:51')
        ->and($this->point->stops()->pluck('name')->all())->toBe(['Pharmacie Ananeraie', 'Carrefour Lavage']);

    $component->call('editStop', $added->id)->set('stop_minutes', '20')->call('saveStop')->assertHasNoErrors();
    expect($added->fresh()->minutes_after_departure)->toBe(20);

    $component->call('deleteStop', $added->id);
    expect(BoardingStop::query()->whereKey($added->id)->exists())->toBeFalse();
});

it('montre les arrêts avant l\'achat dans l\'API et accepte l\'arrêt à la commande', function () {
    $this->getJson("/api/v1/events/{$this->event->id}")
        ->assertOk()
        ->assertJsonPath('data.boarding_points.0.stops.0.name', 'Carrefour Lavage')
        ->assertJsonPath('data.boarding_points.0.stops.0.minutes_after_departure', 12);

    $this->getJson("/api/v1/events/{$this->event->id}/boarding-points")
        ->assertOk()
        ->assertJsonPath('data.0.stops.0.id', $this->stop->id);

    $customer = Customer::factory()->create();
    Sanctum::actingAs($customer, ['customer']);
    $payload = ['event_id' => $this->event->id, 'boarding_point_id' => $this->point->id, 'offer' => 'standard', 'pass_type' => 'aller_retour', 'quantity' => 2, 'accept_terms' => true];

    $other = BoardingStop::factory()->create(['boarding_point_id' => $this->point->id]);
    $other->update(['boarding_point_id' => eventOnSale()->boardingPoints->first()->id]);

    $this->postJson('/api/v1/orders', $payload + ['boarding_stop_id' => $other->id])->assertStatus(422)->assertJsonPath('code', 'STOP_NOT_FOUND');
    $this->postJson('/api/v1/orders', $payload + ['boarding_stop_id' => $this->stop->id])->assertCreated();

    expect(Order::query()->sole()->passes->pluck('boarding_stop_id')->unique()->all())->toBe([$this->stop->id]);
});

it('laisse le détenteur choisir son arrêt après l\'achat, jusqu\'au départ du bus', function () {
    $order = paidOrder($this->event, 1);
    $pass = $order->passes->first();
    Sanctum::actingAs($pass->holder, ['customer']);

    $this->getJson("/api/v1/passes/{$pass->code}")
        ->assertOk()
        ->assertJsonPath('data.boarding_stop', null)
        ->assertJsonPath('data.stops.0.name', 'Carrefour Lavage')
        ->assertJsonPath('data.can_choose_stop', true);

    $this->putJson("/api/v1/passes/{$pass->code}/stop", ['boarding_stop_id' => $this->stop->id])
        ->assertOk()
        ->assertJsonPath('data.boarding_stop.name', 'Carrefour Lavage');

    $this->putJson("/api/v1/passes/{$pass->code}/stop", ['boarding_stop_id' => null])->assertOk()->assertJsonPath('data.boarding_stop', null);

    // Le Pass offert : l'acheteur le voit mais ne choisit pas l'arrêt.
    $gift = app(CreateOrder::class)->handle($pass->holder, $this->event, $this->point->id, Offer::Standard, PassType::RoundTrip, 1, SalesChannel::App, '0505050505');
    expect($gift->passes->first()->boarding_stop_id)->toBeNull();

    app(MissionPlanner::class)->plan($this->event);
    $mission = Mission::query()->where('direction', Direction::Outbound)->sole();
    $pass->update(['outbound_mission_id' => $mission->id]);
    $mission->update(['actual_departure_at' => now()]);

    $this->putJson("/api/v1/passes/{$pass->code}/stop", ['boarding_stop_id' => $this->stop->id])->assertStatus(409)->assertJsonPath('code', 'STOP_NOT_EDITABLE');
});

it('prévient les passagers d\'un arrêt avec l\'heure de passage, puis à l\'approche du bus', function () {
    $this->event->offers()->update(['bus_count' => 5]);
    $atPoint = paidOrder($this->event, 1);
    $atStop = paidOrder($this->event, 1);
    $atStop->passes->first()->update(['boarding_stop_id' => $this->stop->id]);
    app(MissionPlanner::class)->plan($this->event);

    $mission = Mission::query()->where('direction', Direction::Outbound)->sole();
    $conveyor = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id]);
    $mission->update(['conveyor_id' => $conveyor->id]);
    Sanctum::actingAs($conveyor, ['conveyor']);

    $this->postJson("/api/v1/missions/{$mission->id}/leave-depot")
        ->assertOk()
        ->assertJsonPath('data.stops.0.name', 'Carrefour Lavage')
        ->assertJsonPath('data.stops.0.waiting', 1);

    expect(stopPushesTo($atStop->customer)->last()->body)->toContain('Passage estimé à votre arrêt Carrefour Lavage vers 15h57')
        ->and(stopPushesTo($atPoint->customer)->last()->body)->toContain('Arrivée estimée à Gare Siporex');

    // Bus au point : seuls ceux du point sont convoqués. Départ : pas de « parti sans vous » pour ceux de l'arrêt.
    $this->postJson("/api/v1/missions/{$mission->id}/at-stop")->assertOk();
    $this->postJson('/api/v1/scans', ['mission_id' => $mission->id, 'input' => app(PassTokenService::class)->rotating($atPoint->passes->first()->fresh()), 'client_uuid' => (string) Str::uuid()])->assertOk();
    $this->postJson("/api/v1/missions/{$mission->id}/depart")->assertOk();

    $steps = stopPushesTo($atStop->customer)->pluck('meta')->pluck('step')->all();
    expect($steps)->toBe(['depart_depot', 'depart'])
        ->and(stopPushesTo($atStop->customer)->last()->body)->toContain('Passage à votre arrêt Carrefour Lavage');

    // GPS à l'approche de l'arrêt : notification et SMS, une seule fois.
    foreach ([5.4045, 5.4040] as $latitude) {
        $this->postJson("/api/v1/missions/{$mission->id}/positions", ['positions' => [
            ['latitude' => $latitude, 'longitude' => -4.0805, 'recorded_at' => now()->toIso8601String(), 'speed_kmh' => 30],
        ]])->assertOk();
    }

    $near = stopPushesTo($atStop->customer)->where('meta.step', 'arret_proche');
    expect($near)->toHaveCount(1)
        ->and($near->first()->body)->toContain('arrive à votre arrêt Carrefour Lavage')
        ->and(SmsMessage::query()->where('to', $atStop->customer->phone)->latest('id')->value('body'))->toContain('arrive à votre arrêt')
        ->and(stopPushesTo($atPoint->customer)->where('meta.step', 'arret_proche'))->toBeEmpty();

    // Mon trajet : passage à l'arrêt dans la chronologie. Le QR reste valable à l'arrêt.
    Sanctum::actingAs($atStop->customer, ['customer']);
    $this->getJson("/api/v1/passes/{$atStop->passes->first()->code}/trip")
        ->assertOk()
        ->assertJsonFragment(['label' => 'Passage à votre arrêt · Carrefour Lavage']);

    Sanctum::actingAs($conveyor, ['conveyor']);
    $this->postJson('/api/v1/scans', ['mission_id' => $mission->id, 'input' => app(PassTokenService::class)->rotating($atStop->passes->first()->fresh()), 'client_uuid' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('data.result', 'vert');
});

it('affiche les arrêts sur le site et enregistre l\'arrêt choisi à l\'achat puis sur le Pass', function () {
    $customer = Customer::factory()->create();
    $this->actingAs($customer, 'customer');

    Livewire::test(ChoosePass::class, ['slug' => $this->event->slug])
        ->assertSee('Le bus s\'arrête aussi en route', false)
        ->assertSee('Carrefour Lavage')
        ->set('stopId', $this->stop->id)
        ->set('acceptTerms', true)
        ->call('pay');

    $pass = Order::query()->sole()->passes->first();
    expect($pass->boarding_stop_id)->toBe($this->stop->id);

    $pass->update(['status' => PassStatus::Valid, 'code' => 'PASS-STOP1']);

    Livewire::test(PassShow::class, ['pass' => $pass->fresh()])
        ->assertSee('Où montez-vous ?')
        ->set('stopChoice', '')
        ->assertSee('vous montez au point d', false);

    expect($pass->fresh()->boarding_stop_id)->toBeNull();
});
