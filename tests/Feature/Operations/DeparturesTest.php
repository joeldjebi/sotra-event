<?php

use App\Enums\BusStatus;
use App\Enums\Direction;
use App\Enums\MissionStatus;
use App\Enums\Offer;
use App\Enums\Role;
use App\Enums\StaffRole;
use App\Livewire\Company\BusesTable;
use App\Livewire\Company\Departures;
use App\Livewire\Company\SalesReport;
use App\Models\Bus;
use App\Models\Mission;
use App\Models\Staff;
use App\Services\Operations\MissionAssignment;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 10)->setTime(10, 0));
    $this->event = eventOnSale(seats: 10);
    $this->event->offers()->update(['bus_count' => 5]);
    paidOrder($this->event, 6);
    $this->point = $this->event->boardingPoints->first();
    $this->company = $this->event->company_id;
    $this->conveyor = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->company, 'first_name' => 'Konan', 'last_name' => 'Yao']);
    $this->driver = Staff::factory()->role(StaffRole::Driver)->create(['company_id' => $this->company]);
    $this->bus = Bus::factory()->create(['company_id' => $this->company, 'number' => '15', 'capacity' => 50, 'category' => 'standard']);
    $this->actingAs(userWithRole(Role::Operations, ['company_id' => $this->company]));
});

/**
 * Formulaire « Nouveau départ » rempli dans l'ordre de la page.
 */
function departureForm(object $test, array $overrides = []): Testable
{
    $values = $overrides + [
        'conveyor_id' => (string) $test->conveyor->id,
        'driver_id' => (string) $test->driver->id,
        'bus_id' => (string) $test->bus->id,
        'boarding_point_id' => (string) $test->point->id,
    ];

    $component = Livewire::test(Departures::class, ['eventId' => $test->event->id])->call('create');

    foreach ($values as $field => $value) {
        $component->set($field, $value);
    }

    return $component;
}

it('crée un départ aller et retour que le convoyeur voit aussitôt dans l\'app pro', function () {
    departureForm($this)->call('save')->assertHasNoErrors()->assertSet('showForm', false);

    $missions = Mission::query()->orderBy('direction')->get();

    expect($missions)->toHaveCount(2)
        ->and($missions->pluck('direction')->all())->toBe([Direction::Outbound, Direction::Return])
        ->and($missions->pluck('conveyor_id')->unique()->all())->toBe([$this->conveyor->id])
        ->and($missions->pluck('driver_id')->unique()->all())->toBe([$this->driver->id])
        ->and($missions->pluck('bus_id')->unique()->all())->toBe([$this->bus->id])
        ->and($missions[0]->offer)->toBe(Offer::Standard)
        ->and($missions[0]->planned_departure_at->format('Y-m-d H:i'))->toBe('2026-11-15 15:45')
        ->and($missions[1]->planned_departure_at->format('Y-m-d H:i'))->toBe('2026-11-15 23:30')
        ->and($missions[0]->status)->toBe(MissionStatus::Planned);

    app('auth')->forgetGuards();
    Sanctum::actingAs($this->conveyor, ['conveyor']);
    expect($this->getJson('/api/v1/me/missions')->assertOk()->json('data.*.id'))->toBe($missions->sortBy('planned_departure_at')->pluck('id')->values()->all());
});

it('propose le bus habituel et le chauffeur du convoyeur, et les heures du point de montée', function () {
    $this->bus->update(['conveyor_id' => $this->conveyor->id, 'driver_id' => $this->driver->id]);

    Livewire::test(Departures::class, ['eventId' => $this->event->id])
        ->call('create')
        ->set('conveyor_id', (string) $this->conveyor->id)
        ->assertSet('bus_id', (string) $this->bus->id)
        ->assertSet('driver_id', (string) $this->driver->id)
        ->set('boarding_point_id', (string) $this->point->id)
        ->assertSet('departure_at', '2026-11-15T15:45')
        ->assertSet('return_at', '2026-11-15T23:30');
});

it('crée un départ aller seul, sans chauffeur', function () {
    departureForm($this, ['driver_id' => '', 'with_return' => false])->call('save')->assertHasNoErrors();

    expect(Mission::query()->sole())->direction->toBe(Direction::Outbound)->driver_id->toBeNull();
});

it('refuse un bus d\'une gamme que l\'événement ne vend pas', function () {
    $premium = Bus::factory()->create(['company_id' => $this->company, 'category' => 'premium', 'number' => '90']);

    departureForm($this, ['bus_id' => (string) $premium->id])->call('save')->assertHasErrors('bus_id');

    expect(Mission::query()->count())->toBe(0);
});

it('refuse un mauvais rôle, un bus en panne et un bus d\'une autre compagnie', function (Closure $resource, string $field) {
    departureForm($this, [$field => (string) $resource($this)->id])->call('save')->assertHasErrors($field);

    expect(Mission::query()->count())->toBe(0);
})->with([
    'convoyeur comme chauffeur' => [fn ($test) => Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $test->company]), 'driver_id'],
    'bus en panne' => [fn ($test) => Bus::factory()->create(['company_id' => $test->company, 'category' => 'standard', 'status' => BusStatus::Broken]), 'bus_id'],
    'bus d\'une autre compagnie' => [fn ($test) => Bus::factory()->create(['category' => 'standard']), 'bus_id'],
]);

it('refuse le même bus ou le même convoyeur sur deux départs du même sens', function () {
    departureForm($this)->call('save')->assertHasNoErrors();

    $otherBus = Bus::factory()->create(['company_id' => $this->company, 'category' => 'standard', 'number' => '40']);
    departureForm($this, ['bus_id' => (string) $otherBus->id])->call('save')->assertHasErrors('conveyor_id');

    $otherConveyor = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->company]);
    departureForm($this, ['conveyor_id' => (string) $otherConveyor->id, 'driver_id' => ''])->call('save')->assertHasErrors('bus_id');

    expect(Mission::query()->count())->toBe(2);
});

it('modifie et supprime un départ pas encore commencé', function () {
    departureForm($this, ['with_return' => false])->call('save');
    $mission = Mission::query()->sole();
    $awa = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->company, 'first_name' => 'Awa', 'last_name' => 'Koné']);

    Livewire::test(Departures::class, ['eventId' => $this->event->id])
        ->call('edit', $mission->id)
        ->assertSet('conveyor_id', (string) $this->conveyor->id)
        ->set('conveyor_id', (string) $awa->id)
        ->set('departure_at', '2026-11-15T16:30')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Awa Koné');

    expect($mission->fresh())->conveyor_id->toBe($awa->id)
        ->and($mission->fresh()->planned_departure_at->format('H:i'))->toBe('16:30');

    Livewire::test(Departures::class, ['eventId' => $this->event->id])->call('delete', $mission->id);
    expect(Mission::query()->count())->toBe(0);
});

it('ne supprime pas un départ déjà commencé', function () {
    departureForm($this, ['with_return' => false])->call('save');
    $mission = Mission::query()->sole();
    $mission->update(['status' => MissionStatus::Boarding]);

    Livewire::test(Departures::class, ['eventId' => $this->event->id])->call('delete', $mission->id)->assertDispatched('notify');

    expect(Mission::query()->count())->toBe(1);
});

it('gère les bus de réserve de l\'événement', function () {
    Livewire::test(Departures::class, ['eventId' => $this->event->id])
        ->set('reserveBusId', $this->bus->id)
        ->set('waitingPlace', 'Parking P5 Ebimpé')
        ->call('addReserve')
        ->assertHasNoErrors()
        ->assertSee('Parking P5 Ebimpé');

    expect($this->event->reserveBuses()->sole()->bus_id)->toBe($this->bus->id);
});

it('affiche les ventes à la direction commerciale et exporte en Excel (CO-01 à CO-06)', function () {
    Excel::fake();
    planDepartures($this->event);
    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $this->company]));

    Livewire::test(SalesReport::class)
        ->assertSet('eventId', $this->event->id)
        ->assertSee('Pass vendus')
        ->assertSee('sur 50 places ouvertes')
        ->assertSee('18 000')
        ->assertSee('16 200')
        ->assertSee('60 %')
        ->call('export');

    Excel::assertDownloaded('ventes-'.Str::slug($this->event->name).'.xlsx');
});

it('cloisonne les écrans entre directions', function () {
    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $this->company]))
        ->get('/compagnie/departs')->assertForbidden();

    $this->actingAs(userWithRole(Role::Operations, ['company_id' => $this->company]))
        ->get('/compagnie/ventes')->assertForbidden();
});

it('redirige les anciennes pages vers Départs', function () {
    foreach (['/compagnie/affectations', '/compagnie/plan-de-transport', '/compagnie/convoyeurs'] as $path) {
        $this->get($path)->assertRedirect('/compagnie/departs');
    }

    $this->get('/compagnie/departs?evenement='.$this->event->id)->assertOk()->assertSee('Nouveau départ');
});

it('historise chaque changement d\'affectation dans la journée : le convoyeur change de bus', function () {
    departureForm($this, ['with_return' => false])->call('save');
    $mission = Mission::query()->sole();
    $bus90 = Bus::factory()->create(['company_id' => $this->company, 'number' => '90', 'capacity' => 50, 'category' => 'standard']);
    $awa = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->company, 'first_name' => 'Awa', 'last_name' => 'Koné']);

    $this->travel(3)->hours();
    app(MissionAssignment::class)->assign($mission, ['bus_id' => $bus90->id, 'conveyor_id' => $awa->id]);
    // Même valeur : pas de nouvelle ligne.
    app(MissionAssignment::class)->assign($mission, ['conveyor_id' => $awa->id]);

    $changes = $mission->assignmentChanges()->orderBy('id')->get();

    expect($changes)->toHaveCount(5)
        ->and($changes[3]->only(['field', 'previous_id', 'new_id']))->toBe(['field' => 'bus_id', 'previous_id' => $this->bus->id, 'new_id' => $bus90->id])
        ->and($changes[3]->new_label)->toContain('Bus 90')
        ->and($changes[4]->previous_label)->toContain('Konan Yao')
        ->and($changes[4]->new_label)->toContain('Awa Koné')
        ->and($changes[4]->user_id)->toBe(auth('web')->id());
});

it('place le convoyeur habituel réglé dans la flotte sur les départs à venir du bus', function () {
    departureForm($this, ['with_return' => false])->call('save');
    $mission = Mission::query()->sole();
    $awa = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->company]);

    Livewire::test(BusesTable::class)->call('setCrew', $this->bus->id, 'conveyor_id', (string) $this->conveyor->id);
    // Nouveau convoyeur habituel : il remplace l'ancien sur les départs à venir du bus.
    Livewire::test(BusesTable::class)->call('setCrew', $this->bus->id, 'conveyor_id', (string) $awa->id);

    expect($mission->fresh()->conveyor_id)->toBe($awa->id);
});

it('décale les départs pas encore commencés quand les horaires du point changent (date de l\'événement modifiée)', function () {
    departureForm($this)->call('save')->assertHasNoErrors();
    [$outbound, $return] = Mission::query()->orderBy('direction')->get();
    $outbound->update(['planned_departure_at' => $outbound->planned_departure_at->copy()->addMinutes(30)]);

    $this->point->update([
        'departure_at' => $this->point->departure_at->copy()->subDays(1),
        'return_departure_at' => $this->point->return_departure_at->copy()->subDays(1),
    ]);

    expect($outbound->fresh()->planned_departure_at->format('Y-m-d H:i'))->toBe('2026-11-14 16:15')
        ->and($return->fresh()->planned_departure_at->format('Y-m-d H:i'))->toBe('2026-11-14 23:30');

    // Les arrêts du départ suivent l'heure de ce départ.
    $this->point->stops()->create(['name' => 'Carrefour', 'location' => $this->point->location, 'minutes_after_departure' => 10, 'position' => 1]);
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->conveyor, ['conveyor']);
    $stop = collect($this->getJson('/api/v1/me/missions')->json('data'))->firstWhere('id', $outbound->id)['stops'][0];
    expect($stop['passage_at'])->toStartWith('2026-11-14T16:25');
});
