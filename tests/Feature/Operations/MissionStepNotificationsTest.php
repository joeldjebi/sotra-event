<?php

use App\Enums\Direction;
use App\Enums\MissionStatus;
use App\Enums\PassStatus;
use App\Enums\StaffRole;
use App\Models\Customer;
use App\Models\Mission;
use App\Models\OutboundMessage;
use App\Models\SmsMessage;
use App\Models\Staff;
use App\Services\Operations\MissionPlanner;
use App\Services\Sales\PassTokenService;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    $this->event->offers()->update(['bus_count' => 5]);
    $this->event->dropZones()->create(['name' => 'Parking P3 · porte Nord', 'usage' => 'depose', 'location' => Point::makeGeodetic(5.4950, -4.0780), 'radius_m' => 200]);
    $this->first = paidOrder($this->event, 2);
    $this->second = paidOrder($this->event, 1);
    app(MissionPlanner::class)->plan($this->event);

    $this->mission = Mission::query()->where('direction', Direction::Outbound)->sole();
    $this->conveyor = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id]);
    $this->mission->update(['conveyor_id' => $this->conveyor->id]);
    Sanctum::actingAs($this->conveyor, ['conveyor']);
});

function pushesTo(Customer $customer): Collection
{
    return OutboundMessage::query()->where('channel', 'push')->where('recipient', 'customer:'.$customer->id)->get()
        ->filter(fn (OutboundMessage $message) => ($message->meta['type'] ?? null) === 'trip_step')->values();
}

it('prévient chaque passager une seule fois quand le bus quitte le dépôt, avec l\'heure estimée', function () {
    $this->postJson("/api/v1/missions/{$this->mission->id}/leave-depot")
        ->assertOk()
        ->assertJsonPath('data.status', 'vers_point')
        ->assertJsonPath('data.steps.0.done', true)
        ->assertJsonPath('data.next_action.path', "/missions/{$this->mission->id}/at-stop");

    $holder = $this->first->customer;
    $push = pushesTo($holder);

    expect($push)->toHaveCount(1)
        ->and($push->first()->body)->toContain('a quitté le dépôt')->toContain('Arrivée estimée à Gare Siporex vers')
        ->and($push->first()->meta['codes'])->toHaveCount(2)
        ->and($push->first()->meta['step'])->toBe('depart_depot')
        ->and(pushesTo($this->second->customer))->toHaveCount(1);

    // Double appui : refusé, pas de nouvelle notification.
    $this->postJson("/api/v1/missions/{$this->mission->id}/leave-depot")->assertStatus(409);
    expect(pushesTo($holder))->toHaveCount(1);
});

it('envoie aussi un SMS au détenteur quand le bus est au point d\'embarquement', function () {
    $this->postJson("/api/v1/missions/{$this->mission->id}/leave-depot")->assertOk();
    $this->postJson("/api/v1/missions/{$this->mission->id}/at-stop")->assertOk()->assertJsonPath('data.status', 'embarquement');

    expect(SmsMessage::query()->where('to', $this->first->customer->phone)->latest('id')->value('body'))->toContain('est arrivé à Gare Siporex');
});

it('au départ, prévient les passagers à bord et ceux restés à quai', function () {
    $aboard = $this->first->passes->first();
    $this->postJson('/api/v1/scans', ['mission_id' => $this->mission->id, 'input' => app(PassTokenService::class)->rotating($aboard->fresh()), 'client_uuid' => (string) Str::uuid()])->assertOk();
    $this->postJson("/api/v1/missions/{$this->mission->id}/depart")->assertOk();

    expect(pushesTo($this->first->customer)->pluck('body')->implode(' | '))->toContain('est parti. Arrivée estimée')
        ->and(pushesTo($this->second->customer)->last()->body)->toContain('sans vous')
        ->and(SmsMessage::query()->where('to', $this->second->customer->phone)->latest('id')->value('body'))->toContain('sans vous');

    // Le premier scan a valu « bus au point » : tout le monde l'a reçu.
    expect(pushesTo($this->second->customer)->pluck('meta')->pluck('step')->all())->toContain('au_point');
});

it('ne prévient ni les Pass annulés, ni les autres offres, et prévient la personne qui partage le Pass', function () {
    $cancelled = $this->second->passes->first();
    $cancelled->update(['status' => PassStatus::Cancelled]);
    $friend = Customer::factory()->create(['phone' => '+2250555555555']);
    $this->first->passes->first()->update(['shared_with_id' => $friend->id, 'shared_at' => now()]);

    $this->postJson("/api/v1/missions/{$this->mission->id}/leave-depot")->assertOk();

    expect(pushesTo($this->second->customer))->toHaveCount(0)
        ->and(pushesTo($friend))->toHaveCount(1)
        ->and(SmsMessage::query()->where('to', '+2250555555555')->exists())->toBeFalse();
});

it('affiche les nouvelles étapes et la prochaine action dans la mission du convoyeur', function () {
    $this->travelTo($this->mission->planned_departure_at->copy()->subHours(2));
    $this->getJson('/api/v1/me/missions')
        ->assertOk()
        ->assertJsonPath('data.0.next_action.label', 'Je quitte le dépôt')
        ->assertJsonPath('data.0.steps.0.step', 'depart_depot')
        ->assertJsonPath('data.0.steps.3.step', 'arrivee');

    expect(Mission::query()->find($this->mission->id)->status)->toBe(MissionStatus::Planned);
});
