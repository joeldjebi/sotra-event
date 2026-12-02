<?php

use App\Enums\BusStatus;
use App\Enums\Direction;
use App\Enums\Role;
use App\Enums\StaffRole;
use App\Livewire\Company\Assignments;
use App\Livewire\Company\SalesReport;
use App\Livewire\Company\TransportPlan;
use App\Models\Bus;
use App\Models\Device;
use App\Models\Mission;
use App\Models\Staff;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    $this->event->offers()->update(['bus_count' => 5]);
    paidOrder($this->event, 6);
    $this->actingAs(userWithRole(Role::Operations, ['company_id' => $this->event->company_id]));

    Livewire::test(TransportPlan::class)->call('generate', $this->event->id);
    $this->mission = Mission::query()->where('direction', Direction::Outbound)->sole();
});

it('génère les missions depuis le Plan de transport', function () {
    expect(Mission::query()->count())->toBe(2)
        ->and($this->mission->outboundPasses()->count())->toBe(6);

    Livewire::test(TransportPlan::class)->assertSee('Actualiser les missions')->assertSee('Gare Siporex');
});

it('affecte bus, chauffeur, convoyeur et terminal à une mission', function () {
    $bus = Bus::factory()->create(['company_id' => $this->event->company_id, 'capacity' => 50]);
    $driver = Staff::factory()->role(StaffRole::Driver)->create(['company_id' => $this->event->company_id]);
    $conveyor = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id]);
    $device = Device::factory()->create(['company_id' => $this->event->company_id]);

    Livewire::test(Assignments::class, ['eventId' => $this->event->id])
        ->call('assign', $this->mission->id, 'bus_id', (string) $bus->id)
        ->call('assign', $this->mission->id, 'driver_id', (string) $driver->id)
        ->call('assign', $this->mission->id, 'conveyor_id', (string) $conveyor->id)
        ->call('assign', $this->mission->id, 'device_id', (string) $device->id)
        ->assertHasNoErrors();

    expect($this->mission->fresh()->isFullyStaffed())->toBeTrue()
        ->and($this->mission->fresh()->device_id)->toBe($device->id);
});

it('refuse un mauvais rôle, un bus en panne, un bus trop petit et une autre compagnie', function (Closure $resource, string $field) {
    Livewire::test(Assignments::class, ['eventId' => $this->event->id])
        ->call('assign', $this->mission->id, $field, (string) $resource($this->event)->id)
        ->assertHasErrors("mission.{$this->mission->id}.{$field}");

    expect($this->mission->fresh()->{$field})->toBeNull();
})->with([
    'convoyeur comme chauffeur' => [fn ($event) => Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $event->company_id]), 'driver_id'],
    'bus en panne' => [fn ($event) => Bus::factory()->create(['company_id' => $event->company_id, 'status' => BusStatus::Broken]), 'bus_id'],
    'bus trop petit' => [fn ($event) => Bus::factory()->create(['company_id' => $event->company_id, 'capacity' => 5]), 'bus_id'],
    'bus d\'une autre compagnie' => [fn ($event) => Bus::factory()->create(), 'bus_id'],
]);

it('refuse de mettre le même bus sur deux missions simultanées', function () {
    paidOrder($this->event, 9);
    Livewire::test(TransportPlan::class)->call('generate', $this->event->id);
    [$first, $second] = Mission::query()->where('direction', Direction::Outbound)->orderBy('sequence')->get();
    $bus = Bus::factory()->create(['company_id' => $this->event->company_id]);

    Livewire::test(Assignments::class, ['eventId' => $this->event->id])
        ->call('assign', $first->id, 'bus_id', (string) $bus->id)
        ->call('assign', $second->id, 'bus_id', (string) $bus->id)
        ->assertHasErrors("mission.{$second->id}.bus_id");

    // Le même bus peut faire l'aller et le retour.
    $return = Mission::query()->where('direction', Direction::Return)->first();
    Livewire::test(Assignments::class, ['eventId' => $this->event->id, 'direction' => 'retour'])
        ->call('assign', $return->id, 'bus_id', (string) $bus->id)
        ->assertHasNoErrors();
});

it('gère les bus de réserve de l\'événement', function () {
    $bus = Bus::factory()->create(['company_id' => $this->event->company_id]);

    Livewire::test(Assignments::class, ['eventId' => $this->event->id])
        ->set('reserveBusId', $bus->id)
        ->set('waitingPlace', 'Parking P5 Ebimpé')
        ->call('addReserve')
        ->assertHasNoErrors()
        ->assertSee('Parking P5 Ebimpé');

    expect($this->event->reserveBuses()->sole()->bus_id)->toBe($bus->id);
});

it('affiche les ventes à la direction commerciale et exporte en Excel (CO-01 à CO-06)', function () {
    Excel::fake();
    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $this->event->company_id]));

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
    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $this->event->company_id]))
        ->get('/compagnie/affectations')->assertForbidden();

    $this->actingAs(userWithRole(Role::Operations, ['company_id' => $this->event->company_id]))
        ->get('/compagnie/ventes')->assertForbidden();
});

it('historise chaque changement d\'affectation dans la journée : le convoyeur change de bus', function () {
    $bus40 = Bus::factory()->create(['company_id' => $this->event->company_id, 'number' => '40', 'capacity' => 50]);
    $bus90 = Bus::factory()->create(['company_id' => $this->event->company_id, 'number' => '90', 'capacity' => 50]);
    $konan = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id, 'first_name' => 'Konan', 'last_name' => 'Yao']);
    $awa = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id, 'first_name' => 'Awa', 'last_name' => 'Koné']);

    $component = Livewire::test(Assignments::class, ['eventId' => $this->event->id])
        ->call('assign', $this->mission->id, 'bus_id', (string) $bus40->id)
        ->call('assign', $this->mission->id, 'conveyor_id', (string) $konan->id);

    $this->travel(3)->hours();
    $component->call('assign', $this->mission->id, 'bus_id', (string) $bus90->id)
        ->call('assign', $this->mission->id, 'conveyor_id', (string) $awa->id)
        // Même valeur : pas de nouvelle ligne.
        ->call('assign', $this->mission->id, 'conveyor_id', (string) $awa->id);

    $changes = $this->mission->assignmentChanges()->orderBy('id')->get();

    expect($changes)->toHaveCount(4)
        ->and($changes[2]->only(['field', 'previous_id', 'new_id']))->toBe(['field' => 'bus_id', 'previous_id' => $bus40->id, 'new_id' => $bus90->id])
        ->and($changes[2]->new_label)->toContain('Bus 90')
        ->and($changes[3]->previous_label)->toContain('Konan Yao')
        ->and($changes[3]->new_label)->toContain('Awa Koné')
        ->and($changes[3]->user_id)->toBe(auth('web')->id());

    $component->assertSee('Historique (4)')
        ->call('history', $this->mission->id)
        ->assertSet('showHistory', true)
        ->assertSee('Konan Yao')
        ->assertSee('Awa Koné');
});

it('guide l\'affectation : ce qui manque, et les bus ou convoyeurs déjà pris grisés avec leur mission', function () {
    $other = tap($this->mission->replicate()->fill(['sequence' => 2]))->save();
    $bus = Bus::factory()->create(['company_id' => $this->event->company_id, 'number' => '40', 'capacity' => 50]);
    $konan = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id, 'first_name' => 'Konan', 'last_name' => 'Yao']);

    $component = Livewire::test(Assignments::class, ['eventId' => $this->event->id])
        ->assertSee('Affecter un bus et un équipage à chaque départ')
        ->assertSee('0 / 2 missions aller prêtes')
        ->assertSee('2 bus · 2 chauffeurs · 2 convoyeurs')
        ->call('assign', $other->id, 'bus_id', (string) $bus->id)
        ->call('assign', $other->id, 'conveyor_id', (string) $konan->id)
        ->assertHasNoErrors();

    expect($other->fresh()->only(['bus_id', 'conveyor_id']))->toBe(['bus_id' => $bus->id, 'conveyor_id' => $konan->id]);

    $html = $component->html();
    expect(substr_count($html, '— déjà sur Yopougon · Standard n° 2'))->toBe(2)
        ->and($html)->toMatch('/<option value="'.$bus->id.'"\s+disabled/')
        ->and($html)->toContain('Manque : bus, chauffeur, convoyeur')
        ->and($html)->toContain('Manque : chauffeur');
});

it('n\'affiche que les missions à compléter sur demande', function () {
    $bus = Bus::factory()->create(['company_id' => $this->event->company_id, 'capacity' => 50]);
    $driver = Staff::factory()->role(StaffRole::Driver)->create(['company_id' => $this->event->company_id]);
    $conveyor = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id]);

    Livewire::test(Assignments::class, ['eventId' => $this->event->id])
        ->call('assign', $this->mission->id, 'bus_id', (string) $bus->id)
        ->call('assign', $this->mission->id, 'driver_id', (string) $driver->id)
        ->call('assign', $this->mission->id, 'conveyor_id', (string) $conveyor->id)
        ->assertSee('1 / 1 missions aller prêtes')
        ->set('incompleteOnly', true)
        ->assertSee('Rien à compléter')
        ->assertDontSee('Mission Standard n° 1');
});
