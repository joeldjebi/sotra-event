<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Clickbar\Magellan\Data\Geometries\Point;
use Database\Factories\BoardingStopFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Point d'arrêt (PA) du bus entre son point d'embarquement et le lieu de l'événement (facultatif).
 *
 * Même prix que le point : le spectateur qui a un Pass pour le point peut monter à l'un de ses arrêts. Au retour,
 * le bus y repasse dans l'ordre inverse (dépose possible).
 *
 * @property int $id
 * @property int $boarding_point_id
 * @property string $name
 * @property Point $location
 * @property int $minutes_after_departure minutes entre le départ du point et le passage à l'arrêt
 * @property int $position
 * @property-read BoardingPoint $boardingPoint
 */
#[Fillable(['boarding_point_id', 'name', 'location', 'minutes_after_departure', 'position'])]
class BoardingStop extends Model
{
    /** @use HasFactory<BoardingStopFactory> */
    use Auditable, HasFactory;

    protected function casts(): array
    {
        return [
            'location' => Point::class,
            'minutes_after_departure' => 'integer',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<BoardingPoint, $this>
     */
    public function boardingPoint(): BelongsTo
    {
        return $this->belongsTo(BoardingPoint::class);
    }

    /**
     * @return HasMany<Pass, $this>
     */
    public function passes(): HasMany
    {
        return $this->hasMany(Pass::class);
    }

    /**
     * Passage prévu du bus aller à l'arrêt.
     */
    public function passageAt(): Carbon
    {
        return $this->boardingPoint->departure_at->copy()->addMinutes($this->minutes_after_departure);
    }

    /**
     * Passage prévu du bus retour (le bus repart du lieu et rencontre l'arrêt avant le point).
     */
    public function returnPassageAt(): Carbon
    {
        $point = $this->boardingPoint;

        return $point->return_departure_at->copy()->addMinutes(max(0, (int) $point->travel_minutes - $this->minutes_after_departure));
    }

    public function label(): string
    {
        return "{$this->name} · passage vers {$this->passageAt()->format('H\hi')}";
    }

    /**
     * Représentation commune aux API (événement, points, Pass, missions).
     *
     * @return array{id: int, name: string, latitude: float, longitude: float, minutes_after_departure: int, passage_at: string, return_passage_at: string}
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'latitude' => $this->location->getLatitude(),
            'longitude' => $this->location->getLongitude(),
            'minutes_after_departure' => $this->minutes_after_departure,
            'passage_at' => $this->passageAt()->toIso8601String(),
            'return_passage_at' => $this->returnPassageAt()->toIso8601String(),
        ];
    }
}
