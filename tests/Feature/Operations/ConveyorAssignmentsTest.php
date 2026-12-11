<?php

use App\Enums\Direction;
use App\Enums\Role;
use App\Enums\StaffRole;
use App\Livewire\Company\ConveyorAssignments;
use App\Livewire\Company\TransportPlan;
use App\Models\Mission;
use App\Models\Staff;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    $this->event->offers()->update(['bus_count' => 5]);
    paidOrder($this->event, 8);
    paidOrder($this->event, 7);
    $this->operator = userWithRole(Role::Operations, ['company_id' => $this->event->company_id]);
    $this->actingAs($this->operator);
    Livewire::test(TransportPlan::class)->call('generate', $this->event->id);

    [$this->out1, $this->out2] = Mission::query()->where('direction', Direction::Outbound)->orderBy('sequence')->get()->all();
    $this->back = Mission::query()->where('direction', Direction::Return)->orderBy('sequence')->first();
    $this->konan = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id, 'first_name' => 'Konan', 'last_name' => 'Yao']);
    $this->awa = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id, 'first_name' => 'Awa', 'last_name' => 'Koné']);
});

it('affiche une ligne par convoyeur avec les départs aller et retour à choisir', function () {
    $this->get('/compagnie/convoyeurs?evenement='.$this->event->id)
        ->assertOk()
        ->assertSee(['Affecter les convoyeurs', 'Konan Yao', 'Awa Koné', 'Départs aller sans convoyeur', 'Convoyeurs libres', 'Gare Siporex']);
});

it('affecte, déplace, remplace et retire un convoyeur ; il voit aussitôt sa mission', function () {
    $component = Livewire::test(ConveyorAssignments::class, ['eventId' => $this->event->id])
        ->call('assign', $this->konan->id, 'aller', (string) $this->out1->id)
        ->call('assign', $this->konan->id, 'retour', (string) $this->back->id);

    expect($this->out1->fresh()->conveyor_id)->toBe($this->konan->id)
        ->and($this->back->fresh()->conveyor_id)->toBe($this->konan->id);

    Sanctum::actingAs($this->konan, ['conveyor']);
    $this->travelTo($this->out1->planned_departure_at->copy()->subDays(2));
    $this->getJson('/api/v1/me/missions')->assertOk()->assertJsonCount(2, 'data');
    app('auth')->forgetGuards();
    $this->actingAs($this->operator);

    // Déplacé sur un autre départ aller : le premier redevient libre.
    $component->call('assign', $this->konan->id, 'aller', (string) $this->out2->id);
    expect($this->out1->fresh()->conveyor_id)->toBeNull()->and($this->out2->fresh()->conveyor_id)->toBe($this->konan->id);

    // Awa prend ce départ : Konan est libéré à l'aller (il garde son retour).
    $component->call('assign', $this->awa->id, 'aller', (string) $this->out2->id);
    expect($this->out2->fresh()->conveyor_id)->toBe($this->awa->id)
        ->and(Mission::query()->where('direction', Direction::Outbound)->where('conveyor_id', $this->konan->id)->exists())->toBeFalse()
        ->and($this->back->fresh()->conveyor_id)->toBe($this->konan->id);

    // Retrait.
    $component->call('assign', $this->konan->id, 'retour', '');
    expect($this->back->fresh()->conveyor_id)->toBeNull()
        ->and($this->out2->assignmentChanges()->where('field', 'conveyor_id')->count())->toBe(2);
});

it('filtre les convoyeurs à qui il manque un départ', function () {
    Livewire::test(ConveyorAssignments::class, ['eventId' => $this->event->id])
        ->call('assign', $this->konan->id, 'aller', (string) $this->out1->id)
        ->call('assign', $this->konan->id, 'retour', (string) $this->back->id)
        ->set('freeOnly', true)
        ->assertSee('wire:key="conveyor-'.$this->awa->id.'"', false)
        ->assertDontSee('wire:key="conveyor-'.$this->konan->id.'"', false);
});

it('laisse la consultation sans droit de modifier', function () {
    $this->actingAs(userWithRole(Role::GeneralManagement, ['company_id' => $this->event->company_id]));

    Livewire::test(ConveyorAssignments::class, ['eventId' => $this->event->id])
        ->assertSee('Konan Yao')
        ->call('assign', $this->konan->id, 'aller', (string) $this->out1->id)
        ->assertForbidden();
});
