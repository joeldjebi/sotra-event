<?php

namespace App\Services;

use App\Enums\Offer;
use App\Models\BoardingPoint;
use App\Models\CompanyLine;
use App\Models\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lignes par défaut d'une compagnie appliquées à un événement :
 * - lignes applicables : celles qui vont au lieu de l'événement et celles sans destination précise ;
 * - acceptation d'office quand la compagnie a au moins une ligne applicable ;
 * - capacité par offre = somme des bus des lignes reprises comme points d'embarquement × places par bus (RG-08) ;
 * - points d'embarquement repris des lignes (un point par ligne).
 */
class CompanyDefaultLines
{
    /** Marge avant le début de l'événement, en plus de la durée de trajet, pour fixer le départ aller. */
    public const ARRIVAL_MARGIN_MINUTES = 30;

    /** Départ retour après la fin prévue de l'événement. */
    public const RETURN_DELAY_MINUTES = 30;

    /** Un point saisi librement est rattaché à la ligne de sa commune la plus proche, dans ce rayon. */
    public const MATCH_RADIUS_METERS = 500;

    public function __construct(private readonly ZoneResolver $zones) {}

    /**
     * @return Collection<int, CompanyLine>
     */
    public function linesFor(Event $event): Collection
    {
        return $event->company->lines()->serving($event->venue_id)->orderBy('commune_code')->orderBy('place')->get();
    }

    public function acceptsAutomatically(Event $event): bool
    {
        return $event->company->lines()->serving($event->venue_id)->exists();
    }

    /**
     * Capacité par défaut d'une offre : bus des lignes dont sont issus les points d'embarquement actifs de
     * l'événement (rattachement enregistré, ou à défaut ligne de la même commune à moins de 500 m).
     *
     * @return array{bus_count: int, seats_per_bus: int}|null
     */
    public function capacityFor(Event $event, Offer $offer): ?array
    {
        $busCount = $this->linesOfBoardingPoints($event)->sum(fn (CompanyLine $line) => $line->busesFor($offer));

        return $busCount > 0 ? ['bus_count' => $busCount, 'seats_per_bus' => $event->company->seatsPerBus($offer)] : null;
    }

    /**
     * Ligne de la compagnie correspondant à un point : celle qui lui est rattachée, sinon la plus proche de la
     * même commune desservant le lieu de l'événement, à moins de MATCH_RADIUS_METERS.
     *
     * @param  Collection<int, CompanyLine>|null  $lines  lignes applicables, déjà chargées
     */
    public function lineFor(Event $event, BoardingPoint $point, ?Collection $lines = null): ?CompanyLine
    {
        $lines ??= $this->linesFor($event);

        if ($point->company_line_id !== null) {
            return $lines->firstWhere('id', $point->company_line_id)
                ?? $event->company->lines()->find($point->company_line_id);
        }

        return $lines
            ->filter(fn (CompanyLine $line) => $line->commune_code === $point->commune_code)
            ->map(fn (CompanyLine $line) => ['line' => $line, 'meters' => $this->zones->distanceKm($line->location, $point->location) * 1000])
            ->filter(fn (array $candidate) => $candidate['meters'] <= self::MATCH_RADIUS_METERS)
            ->sortBy('meters')
            ->first()['line'] ?? null;
    }

    /**
     * Enregistre le rattachement des points saisis librement qui correspondent à une ligne de la compagnie.
     *
     * @return int nombre de points rattachés
     */
    public function linkBoardingPoints(Event $event): int
    {
        $lines = $this->linesFor($event);
        $linked = 0;

        foreach ($event->boardingPoints()->whereNull('company_line_id')->get() as $point) {
            $line = $this->lineFor($event, $point, $lines);

            if ($line !== null) {
                $point->update(['company_line_id' => $line->id]);
                $linked++;
            }
        }

        return $linked;
    }

    /**
     * Lignes distinctes correspondant aux points actifs de l'événement.
     *
     * @return Collection<int, CompanyLine>
     */
    private function linesOfBoardingPoints(Event $event): Collection
    {
        $lines = $this->linesFor($event);

        return $event->boardingPoints
            ->whereNull('cancelled_at')
            ->map(fn (BoardingPoint $point) => $this->lineFor($event, $point, $lines))
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * Renseigne la capacité des offres encore vides ; celle déjà saisie par la compagnie est conservée.
     */
    public function applyCapacity(Event $event): void
    {
        $this->linkBoardingPoints($event);
        $event->load(['offers', 'boardingPoints']);

        foreach ($event->offers as $eventOffer) {
            if ($eventOffer->capacity() !== null) {
                continue;
            }

            $capacity = $this->capacityFor($event, $eventOffer->offer);

            if ($capacity !== null) {
                $eventOffer->update($capacity);
            }
        }
    }

    /**
     * Crée un point d'embarquement pour chaque ligne applicable pas encore reprise. Horaires proposés :
     * aller = début − trajet − marge (au quart d'heure), retour = fin prévue + délai ; modifiables ensuite.
     *
     * @return int nombre de points créés
     */
    public function importBoardingPoints(Event $event): int
    {
        $existing = $event->boardingPoints()->pluck('company_line_id');
        $position = (int) $event->boardingPoints()->max('position');
        $created = 0;

        foreach ($this->linesFor($event) as $line) {
            if ($existing->contains($line->id)) {
                continue;
            }

            $distance = $this->zones->distanceKm($event->venue->location, $line->location);
            $travelMinutes = $this->zones->estimatedTravelMinutes($distance);
            [$departureAt, $returnAt] = $this->suggestedSchedule($event, $travelMinutes);

            BoardingPoint::query()->create([
                'event_id' => $event->id,
                'company_line_id' => $line->id,
                'commune' => $line->communeName(),
                'commune_code' => $line->commune_code,
                'place' => $line->place,
                'location' => $line->location,
                'distance_km' => $distance,
                'zone' => $this->zones->zoneFor($distance),
                'zone_forced' => false,
                'departure_at' => $departureAt,
                'return_departure_at' => $returnAt,
                'travel_minutes' => $travelMinutes,
                'position' => ++$position,
            ]);
            $created++;
        }

        return $created;
    }

    /**
     * Horaires proposés pour un point à $travelMinutes du lieu : départ aller pour arriver 30 min avant le début
     * (arrondi au quart d'heure inférieur), départ retour 30 min après la fin prévue.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function suggestedSchedule(Event $event, int $travelMinutes): array
    {
        return [
            $this->roundDownToQuarter($event->starts_at->copy()->subMinutes($travelMinutes + self::ARRIVAL_MARGIN_MINUTES)),
            $event->ends_at->copy()->addMinutes(self::RETURN_DELAY_MINUTES),
        ];
    }

    private function roundDownToQuarter(Carbon $time): Carbon
    {
        return $time->setTime($time->hour, intdiv($time->minute, 15) * 15);
    }
}
