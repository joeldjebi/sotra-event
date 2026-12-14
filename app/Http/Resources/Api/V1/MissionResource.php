<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\Direction;
use App\Enums\MissionStatus;
use App\Enums\MissionStep;
use App\Enums\PassStatus;
use App\Enums\PassType;
use App\Models\BoardingStop;
use App\Models\Mission;
use App\Models\Pass;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Mission du convoyeur (CV-01 à CV-03).
 *
 * @mixin Mission
 */
class MissionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $point = $this->boardingPoint;
        $outbound = $this->direction === Direction::Outbound;

        return [
            'id' => $this->id,
            'direction' => $this->direction->value,
            'offer' => $this->offer->value,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'event' => ['id' => $this->event_id, 'name' => $this->event->name, 'venue' => $this->event->venue->name],
            'boarding_point' => ['id' => $point->id, 'commune' => $point->commune, 'place' => $point->place],
            /** Arrêts du trajet (facultatifs) ; `waiting` : passagers qui ont prévu d'y monter (aller). */
            'stops' => $this->stops(),
            'origin' => $outbound ? $point->place : $this->event->venue->name,
            'destination' => $outbound ? $this->event->venue->name : $point->commune.' · '.$point->place,
            'bus' => $this->bus ? ['id' => $this->bus->id, 'number' => $this->bus->number, 'plate' => $this->bus->plate] : null,
            'driver' => $this->driver ? ['name' => $this->driver->shortName(), 'phone' => $this->driver->phone] : null,
            'planned_departure_at' => $this->planned_departure_at->toIso8601String(),
            'left_depot_at' => $this->left_depot_at?->toIso8601String(),
            'at_stop_at' => $this->at_stop_at?->toIso8601String(),
            /** Étapes du trajet signalées par le convoyeur, dans l'ordre ; `done` : étape passée. */
            'steps' => $this->steps(),
            /** Prochaine action à proposer en bouton (`null` : trajet terminé ou en panne). */
            'next_action' => $this->nextAction(),
            'actual_departure_at' => $this->actual_departure_at?->toIso8601String(),
            'arrived_at' => $this->arrived_at?->toIso8601String(),
            'capacity' => $this->capacity(),
            'on_board' => $this->onBoardCount(),
            'depot_phone' => $this->bus?->depot?->phone,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stops(): array
    {
        $stops = $this->boardingPoint->stops;

        if ($stops->isEmpty()) {
            return [];
        }

        $waiting = $this->direction === Direction::Outbound
            ? Pass::query()->withoutGlobalScopes()
                ->whereIn('boarding_stop_id', $stops->pluck('id'))
                ->where('offer', $this->offer)
                ->whereIn('pass_type', [PassType::RoundTrip, PassType::Outbound])
                ->whereIn('status', [PassStatus::Valid, PassStatus::ReturnUsed])
                ->where(fn ($query) => $query->where('outbound_mission_id', $this->id)->orWhereNull('outbound_mission_id'))
                ->selectRaw('boarding_stop_id, count(*) as total')
                ->groupBy('boarding_stop_id')
                ->pluck('total', 'boarding_stop_id')
            : collect();

        // Passage calculé depuis l'heure de ce départ (la compagnie peut la choisir différente de celle du point).
        $passage = fn (BoardingStop $stop): array => $this->direction === Direction::Outbound
            ? ['passage_at' => $this->planned_departure_at->copy()->addMinutes($stop->minutes_after_departure)->toIso8601String()]
            : ['return_passage_at' => $this->planned_departure_at->copy()->addMinutes(max(0, (int) $this->boardingPoint->travel_minutes - $stop->minutes_after_departure))->toIso8601String()];

        return $stops->map(fn (BoardingStop $stop): array => array_merge($stop->toApiArray(), $passage($stop), ['waiting' => (int) ($waiting[$stop->id] ?? 0)]))->values()->all();
    }

    /**
     * @return list<array{step: string, label: string, at: string|null, done: bool}>
     */
    private function steps(): array
    {
        $steps = [
            [MissionStep::LeftDepot, $this->left_depot_at],
            [MissionStep::AtStop, $this->at_stop_at],
            [MissionStep::Departed, $this->actual_departure_at],
            [MissionStep::Arrived, $this->arrived_at],
        ];

        return array_map(fn (array $step): array => [
            'step' => $step[0]->value,
            'label' => $step[0]->label($this->direction),
            'at' => $step[1]?->toIso8601String(),
            'done' => $step[1] !== null,
        ], $steps);
    }

    /**
     * @return array{step: string, label: string, method: string, path: string}|null
     */
    private function nextAction(): ?array
    {
        $outbound = $this->direction === Direction::Outbound;

        [$step, $label, $path] = match ($this->status) {
            MissionStatus::Planned => [MissionStep::LeftDepot, $outbound ? 'Je quitte le dépôt' : 'Je pars vers la zone de reprise', 'leave-depot'],
            MissionStatus::Approaching => [MissionStep::AtStop, $outbound ? 'Je suis au point d\'embarquement' : 'Je suis à la zone de reprise', 'at-stop'],
            MissionStatus::Boarding => [MissionStep::Departed, 'Départ du bus', 'depart'],
            MissionStatus::OnRoute => [MissionStep::Arrived, $outbound ? 'Arrivé au lieu de l\'événement' : 'Arrivé dans la commune', 'arrive'],
            default => [null, null, null],
        };

        return $step === null ? null : ['step' => $step->value, 'label' => $label, 'method' => 'POST', 'path' => "/missions/{$this->id}/{$path}"];
    }
}
