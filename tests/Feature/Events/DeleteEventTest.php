<?php

use App\Enums\RefundReason;
use App\Enums\Role;
use App\Livewire\Admin\EventsTable;
use App\Models\AuditLog;
use App\Models\BoardingStop;
use App\Models\Customer;
use App\Models\Event;
use App\Services\Finance\RefundService;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    BoardingStop::factory()->create(['boarding_point_id' => $this->event->boardingPoints->first()->id]);
    $this->orders = [paidOrder($this->event, 2), paidOrder($this->event, 1)];
    app(RefundService::class)->cancel(paidOrder($this->event, 1)->passes->first(), RefundReason::Customer);

    $missions = staffedMissions($this->event);
    $this->travelTo($missions[0]->planned_departure_at->copy()->subMinutes(20));
    boardMission($missions[0], $this->orders[0]->passes);
    $this->postJson("/api/v1/missions/{$missions[0]->id}/positions", ['positions' => [['latitude' => 5.40, 'longitude' => -4.08, 'recorded_at' => now()->toIso8601String()]]]);
    $this->event->dropZones()->create(['name' => 'Parking', 'usage' => 'depose', 'location' => Point::makeGeodetic(5.49, -4.07)]);

    $this->other = eventOnSale(seats: 10);
    $this->otherOrder = paidOrder($this->other, 1);
});

/**
 * Lignes encore liées à l'événement, table par table.
 *
 * @return array<string, int>
 */
function remainingRows(int $eventId): array
{
    $orderIds = DB::table('orders')->where('event_id', $eventId)->pluck('id');
    $missionIds = DB::table('missions')->where('event_id', $eventId)->pluck('id');
    $pointIds = DB::table('boarding_points')->where('event_id', $eventId)->pluck('id');

    return [
        'events' => DB::table('events')->where('id', $eventId)->count(),
        'orders' => $orderIds->count(),
        'passes' => DB::table('passes')->where('event_id', $eventId)->count(),
        'payments' => DB::table('payments')->whereIn('order_id', $orderIds)->count(),
        'refunds' => DB::table('refunds')->where('event_id', $eventId)->count(),
        'missions' => $missionIds->count(),
        'scans' => DB::table('scans')->whereIn('mission_id', $missionIds)->count(),
        'positions' => DB::table('positions')->whereIn('mission_id', $missionIds)->count(),
        'boarding_points' => $pointIds->count(),
        'boarding_stops' => DB::table('boarding_stops')->whereIn('boarding_point_id', $pointIds)->count(),
        'event_offers' => DB::table('event_offers')->where('event_id', $eventId)->count(),
        'event_prices' => DB::table('event_prices')->where('event_id', $eventId)->count(),
        'drop_zones' => DB::table('drop_zones')->where('event_id', $eventId)->count(),
    ];
}

it('permet au super administrateur de supprimer un événement et tout ce qui lui est lié', function () {
    $this->actingAs(userWithRole(Role::SuperAdmin));
    $before = remainingRows($this->event->id);
    expect($before['passes'])->toBe(4)->and($before['scans'])->toBe(2)->and($before['refunds'])->toBe(1)->and($before['boarding_stops'])->toBe(1);

    Livewire::test(EventsTable::class)
        ->call('confirmDelete', $this->event->id)
        ->assertSee('Supprimer définitivement')
        ->assertSee('Pass payés')
        ->set('confirmName', 'mauvais nom')
        ->call('delete')
        ->assertHasErrors('confirmName')
        ->set('confirmName', $this->event->name)
        ->call('delete')
        ->assertHasNoErrors()
        ->assertSet('showDelete', false);

    expect(array_filter(remainingRows($this->event->id)))->toBe([])
        // Les comptes des spectateurs et les autres événements restent.
        ->and(Customer::query()->whereKey($this->orders[0]->customer_id)->exists())->toBeTrue()
        ->and(remainingRows($this->other->id)['passes'])->toBe(1)
        ->and(Event::query()->withoutGlobalScopes()->whereKey($this->other->id)->exists())->toBeTrue();

    $audit = AuditLog::query()->where('action', 'event_deleted')->sole();
    expect($audit->old_values)->toMatchArray(['event_id' => $this->event->id, 'name' => $this->event->name, 'paid_passes' => 3, 'orders' => 3, 'refunds' => 1]);
});

it('réserve la suppression au super administrateur', function () {
    $this->actingAs(userWithRole(Role::Operator));

    Livewire::test(EventsTable::class)->assertDontSee('Supprimer')->call('confirmDelete', $this->event->id)->assertForbidden();
    expect(Event::query()->withoutGlobalScopes()->whereKey($this->event->id)->exists())->toBeTrue();
});
