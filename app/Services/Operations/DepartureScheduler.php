<?php

namespace App\Services\Operations;

use App\Enums\Direction;
use App\Enums\MissionStatus;
use App\Enums\Offer;
use App\Models\BoardingPoint;
use App\Models\Bus;
use App\Models\Event;
use App\Models\Mission;
use App\Models\Scan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Départs saisis à la main par la compagnie : événement, convoyeur, chauffeur, bus, point de montée et heure.
 *
 * L'offre du départ est la gamme du bus (un bus Premium assure l'offre Premium). Un départ aller peut créer en même
 * temps son départ retour, avec le même équipage. Le convoyeur voit aussitôt ses missions dans l'app pro. Les Pass ne
 * sont pas réservés dans un bus : tout bus du point de montée et de l'offre les accepte.
 */
class DepartureScheduler
{
    public function __construct(private readonly MissionAssignment $assignment) {}

    /**
     * Crée le départ aller (et le retour si $returnAt est donné) avec son bus et son équipage.
     *
     * @return list<Mission>
     */
    public function schedule(Event $event, BoardingPoint $point, int $busId, int $conveyorId, ?int $driverId, Carbon $departureAt, ?Carbon $returnAt): array
    {
        $bus = $this->bus($event, $busId);
        $offer = $this->offerOf($event, $bus);
        $crew = ['bus_id' => $bus->id, 'conveyor_id' => $conveyorId, 'driver_id' => $driverId];

        return DB::transaction(function () use ($event, $point, $offer, $bus, $crew, $departureAt, $returnAt): array {
            $missions = [];

            foreach (array_filter([Direction::Outbound->value => $departureAt, Direction::Return->value => $returnAt]) as $direction => $at) {
                $mission = $this->create($event, $point, $offer, Direction::from($direction), $at, $bus->capacity);
                $missions[] = $this->assignment->assign($mission, $crew);
            }

            return $missions;
        });
    }

    /**
     * Modifie un départ qui n'a pas encore commencé : bus (et donc offre), équipage et heure.
     */
    public function update(Mission $mission, int $busId, int $conveyorId, ?int $driverId, Carbon $departureAt): Mission
    {
        $this->ensureNotStarted($mission);
        $bus = $this->bus($mission->event, $busId);
        $offer = $this->offerOf($mission->event, $bus);

        return DB::transaction(function () use ($mission, $bus, $offer, $conveyorId, $driverId, $departureAt): Mission {
            if ($mission->offer !== $offer) {
                $mission->update(['offer' => $offer, 'sequence' => $this->nextSequence($mission->event, $mission->boarding_point_id, $offer, $mission->direction)]);
            }

            $mission->update(['planned_departure_at' => $departureAt, 'seats' => $bus->capacity]);

            return $this->assignment->assign($mission, ['bus_id' => $bus->id, 'conveyor_id' => $conveyorId, 'driver_id' => $driverId]);
        });
    }

    /**
     * Supprime un départ qui n'a pas encore commencé et où personne n'est monté.
     */
    public function delete(Mission $mission): void
    {
        $this->ensureNotStarted($mission);

        if (Scan::query()->where('mission_id', $mission->id)->exists()) {
            throw ValidationException::withMessages(['mission' => 'Des passagers ont déjà été scannés sur ce départ : il ne peut plus être supprimé.']);
        }

        DB::transaction(function () use ($mission): void {
            $mission->assignmentChanges()->delete();
            $mission->delete();
        });
    }

    /**
     * Crée un départ sans équipage (numéroté à la suite des départs du même point, de la même offre et du même sens).
     */
    public function create(Event $event, BoardingPoint $point, Offer $offer, Direction $direction, Carbon $at, int $seats): Mission
    {
        return Mission::query()->withoutGlobalScopes()->create([
            'event_id' => $event->id,
            'company_id' => $event->company_id,
            'boarding_point_id' => $point->id,
            'offer' => $offer,
            'direction' => $direction,
            'sequence' => $this->nextSequence($event, $point->id, $offer, $direction),
            'seats' => $seats,
            'planned_departure_at' => $at,
            'status' => MissionStatus::Planned,
        ]);
    }

    private function nextSequence(Event $event, int $pointId, Offer $offer, Direction $direction): int
    {
        return (int) Mission::query()->withoutGlobalScopes()
            ->where('event_id', $event->id)->where('boarding_point_id', $pointId)->where('offer', $offer)->where('direction', $direction)
            ->max('sequence') + 1;
    }

    private function bus(Event $event, int $busId): Bus
    {
        $bus = Bus::query()->withoutGlobalScopes()->where('company_id', $event->company_id)->find($busId);

        if ($bus === null) {
            throw ValidationException::withMessages(['bus_id' => 'Bus inconnu pour cette compagnie.']);
        }

        return $bus;
    }

    /**
     * L'offre assurée par le bus : sa gamme, si l'événement la vend.
     */
    private function offerOf(Event $event, Bus $bus): Offer
    {
        $offer = Offer::from($bus->category->value);

        if (! in_array($offer, $event->loadMissing('offers')->activeOffers(), true)) {
            throw ValidationException::withMessages(['bus_id' => "Le bus {$bus->number} est de gamme {$offer->label()} : l'événement ne vend pas cette offre."]);
        }

        return $offer;
    }

    private function ensureNotStarted(Mission $mission): void
    {
        if ($mission->status !== MissionStatus::Planned) {
            throw ValidationException::withMessages(['mission' => 'Ce départ a déjà commencé : il ne peut plus être modifié.']);
        }
    }
}
