<?php

namespace App\Services\Operations;

use App\Enums\Direction;
use App\Enums\DropZoneUsage;
use App\Enums\MissionStatus;
use App\Enums\PassStatus;
use App\Models\Mission;
use App\Models\Pass;

/**
 * « Mon trajet » d'un Pass (SP-18) : chronologie de l'aller et du retour, bus suivi en direct, arrivée estimée.
 */
class PassTrip
{
    public function __construct(private readonly TripTracker $tracker) {}

    /**
     * @return array{steps: list<array{label: string, at: string|null, done: bool, current: bool}>, live: array<string, mixed>|null}
     */
    public function forPass(Pass $pass): array
    {
        $pass->loadMissing(['boardingPoint', 'boardingStop.boardingPoint', 'event.dropZones', 'event.venue', 'outboundMission.bus']);
        $point = $pass->boardingPoint;
        $stop = $pass->boardingStop;
        $event = $pass->event;
        $outbound = $pass->outboundMission ?? $this->candidate($pass, Direction::Outbound);
        $return = $pass->return_mission_id !== null
            ? Mission::query()->withoutGlobalScopes()->find($pass->return_mission_id)
            : $this->candidate($pass, Direction::Return);
        $steps = [];

        if ($pass->includesOutbound()) {
            $boarding = in_array($outbound?->status, [MissionStatus::Boarding, MissionStatus::OnRoute, MissionStatus::Arrived, MissionStatus::Finished], true)
                || in_array($pass->status, [PassStatus::OutboundUsed, PassStatus::Completed], true);
            $departed = $outbound?->actual_departure_at !== null;
            $arrived = $outbound?->arrived_at !== null;

            $steps[] = ['label' => 'Votre bus a quitté le dépôt', 'at' => $outbound?->left_depot_at?->toIso8601String(), 'done' => $outbound?->left_depot_at !== null || $boarding];
            $steps[] = ['label' => "Bus à {$point->place} · embarquement", 'at' => ($outbound->at_stop_at ?? $point->boardingCallAt())->toIso8601String(), 'done' => $boarding];
            $steps[] = ['label' => 'Départ du bus', 'at' => ($outbound->actual_departure_at ?? $point->departure_at)->toIso8601String(), 'done' => $departed];

            // Montée à un arrêt du trajet : passage du bus à cet arrêt.
            if ($stop !== null) {
                $steps[] = [
                    'label' => "Passage à votre arrêt · {$stop->name}",
                    'at' => ($outbound?->actual_departure_at?->copy()->addMinutes($stop->minutes_after_departure) ?? $stop->passageAt())->toIso8601String(),
                    'done' => in_array($pass->status, [PassStatus::OutboundUsed, PassStatus::Completed], true) || $arrived,
                ];
            }
            $steps[] = [
                'label' => 'Arrivée au '.$event->venue->name,
                'at' => ($outbound->arrived_at ?? $point->departure_at->copy()->addMinutes((int) $point->travel_minutes))->toIso8601String(),
                'done' => $arrived,
            ];
        }

        if ($pass->includesReturn()) {
            $pickup = $event->dropZones->firstWhere('usage', DropZoneUsage::PickUp);
            $returned = in_array($pass->status, [PassStatus::ReturnUsed, PassStatus::Completed], true) && $pass->return_mission_id !== null;

            $returnAtStop = $return?->at_stop_at !== null || $returned;
            $steps[] = [
                'label' => 'Bus retour en route'.($pickup ? ' vers '.$pickup->name : ''),
                'at' => $return?->left_depot_at?->toIso8601String(),
                'done' => $return?->left_depot_at !== null || $returnAtStop,
            ];
            $steps[] = [
                'label' => 'Votre bus retour vous attend'.($pickup ? ' · '.$pickup->name : ''),
                'at' => ($return->at_stop_at ?? $point->return_departure_at)->toIso8601String(),
                'done' => $returnAtStop,
            ];
            if ($stop !== null) {
                $steps[] = [
                    'label' => "Passage à {$stop->name} · dépose possible",
                    'at' => $stop->returnPassageAt()->toIso8601String(),
                    'done' => $returned && Mission::query()->withoutGlobalScopes()->whereKey($pass->return_mission_id)->whereNotNull('arrived_at')->exists(),
                ];
            }

            $steps[] = [
                'label' => "Dépose à {$point->commune}",
                'at' => $point->return_departure_at->copy()->addMinutes((int) $point->travel_minutes)->toIso8601String(),
                'done' => $returned && Mission::query()->withoutGlobalScopes()->whereKey($pass->return_mission_id)->whereNotNull('arrived_at')->exists(),
            ];
        }

        $currentIndex = collect($steps)->search(fn (array $step) => ! $step['done']);
        $steps = array_map(fn (array $step, int $index) => $step + ['current' => $index === $currentIndex], $steps, array_keys($steps));

        return ['steps' => $steps, 'live' => $this->live($pass)];
    }

    /**
     * Bus à suivre : celui du retour si le Pass y est monté, sinon celui de l'aller.
     *
     * @return array<string, mixed>|null
     */
    private function live(Pass $pass): ?array
    {
        // Aller pas encore terminé : le bus de l'aller ; ensuite celui du retour (le sien, sinon celui de son point).
        $outboundDone = ! $pass->includesOutbound() || in_array($pass->status, [PassStatus::OutboundUsed, PassStatus::Completed], true)
            && ($pass->outboundMission?->arrived_at !== null);
        $mission = $outboundDone && $pass->includesReturn()
            ? ($pass->return_mission_id !== null
                ? Mission::query()->withoutGlobalScopes()->with(['bus', 'boardingPoint', 'event'])->find($pass->return_mission_id)
                : $this->candidate($pass, Direction::Return))
            : ($pass->outboundMission ?? $this->candidate($pass, Direction::Outbound));

        if ($mission === null) {
            return null;
        }

        $position = $mission->lastPosition();

        return [
            'mission_id' => $mission->id,
            'direction' => $mission->direction->value,
            'status' => $mission->status->value,
            'status_label' => $mission->status->label(),
            'bus' => $mission->bus?->number,
            'latitude' => $position?->location->getLatitude(),
            'longitude' => $position?->location->getLongitude(),
            'recorded_at' => $position?->recorded_at->toIso8601String(),
            'eta_minutes' => $this->tracker->etaMinutes($mission),
            'destination' => match (true) {
                $mission->status === MissionStatus::Approaching && $mission->direction === Direction::Outbound => $mission->boardingPoint->place,
                $mission->status === MissionStatus::Approaching => $mission->event->dropZones()->where('usage', DropZoneUsage::PickUp)->value('name') ?? $mission->event->venue->name,
                $mission->direction === Direction::Outbound => $mission->event->venue->name,
                default => $mission->boardingPoint->commune,
            },
        ];
    }

    /**
     * Bus de ce point, de cette offre et de ce sens, quand le Pass n'y est pas encore rattaché : celui qui est en
     * cours (en route, au point, parti), sinon le premier prévu.
     */
    private function candidate(Pass $pass, Direction $direction): ?Mission
    {
        return Mission::query()->withoutGlobalScopes()
            ->with(['bus', 'boardingPoint', 'event'])
            ->where('event_id', $pass->event_id)
            ->where('boarding_point_id', $pass->boarding_point_id)
            ->where('offer', $pass->offer)
            ->where('direction', $direction)
            ->whereNull('replaced_by_mission_id')
            ->orderByRaw("case status when 'embarquement' then 0 when 'vers_point' then 1 when 'en_route' then 2 when 'planifiee' then 3 else 4 end")
            ->orderBy('sequence')
            ->first();
    }
}
