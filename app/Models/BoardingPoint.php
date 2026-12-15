<?php

namespace App\Models;

use App\Enums\Direction;
use App\Enums\MissionStatus;
use App\Models\Concerns\Auditable;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Point d'embarquement d'un événement (AD-02).
 *
 * @property int $id
 * @property int $event_id
 * @property int|null $company_line_id ligne par défaut de la compagnie dont le point est issu
 * @property int|null $pickup_point_id point du catalogue de l'admin dont le point est issu
 * @property string $commune
 * @property string $commune_code
 * @property string $place
 * @property Point $location
 * @property string $distance_km
 * @property int $zone
 * @property bool $zone_forced
 * @property string|null $zone_justification
 * @property Carbon $departure_at
 * @property Carbon $return_departure_at
 * @property int|null $travel_minutes
 * @property int $position
 * @property Carbon|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property-read Collection<int, BoardingStop> $stops
 */
#[Fillable([
    'event_id', 'company_line_id', 'pickup_point_id', 'commune', 'commune_code', 'place', 'location', 'distance_km', 'zone', 'zone_forced',
    'zone_justification', 'departure_at', 'return_departure_at', 'travel_minutes', 'position', 'cancelled_at', 'cancellation_reason',
])]
class BoardingPoint extends Model
{
    use Auditable;

    /**
     * Les départs pas encore commencés suivent les horaires du point (par exemple quand l'événement change de date) :
     * ils sont décalés du même écart, en gardant l'heure choisie par la compagnie relativement au point.
     */
    protected static function booted(): void
    {
        static::updated(function (BoardingPoint $point): void {
            foreach (['departure_at' => Direction::Outbound, 'return_departure_at' => Direction::Return] as $attribute => $direction) {
                $previous = $point->getOriginal($attribute);

                if (! $point->wasChanged($attribute) || $previous === null) {
                    continue;
                }

                $shift = (int) Carbon::parse($previous)->diffInSeconds($point->{$attribute}, false);

                Mission::query()->withoutGlobalScopes()
                    ->where('boarding_point_id', $point->id)->where('direction', $direction)->where('status', MissionStatus::Planned)
                    ->get()
                    ->each(fn (Mission $mission) => $mission->update(['planned_departure_at' => $mission->planned_departure_at->copy()->addSeconds($shift)]));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'cancelled_at' => 'datetime',
            'location' => Point::class,
            'distance_km' => 'decimal:2',
            'zone' => 'integer',
            'zone_forced' => 'boolean',
            'departure_at' => 'datetime',
            'return_departure_at' => 'datetime',
            'travel_minutes' => 'integer',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Heure de convocation du spectateur : quelques minutes avant le départ du bus.
     */
    public function boardingCallAt(): Carbon
    {
        return $this->departure_at->copy()->subMinutes((int) config('eventtrans.events.boarding_lead_minutes'));
    }

    /**
     * Points d'arrêt du bus entre ce point et le lieu, dans l'ordre de passage (facultatifs).
     *
     * @return HasMany<BoardingStop, $this>
     */
    public function stops(): HasMany
    {
        return $this->hasMany(BoardingStop::class)->chaperone()->orderBy('minutes_after_departure')->orderBy('position');
    }

    /**
     * @return HasMany<Pass, $this>
     */
    public function passes(): HasMany
    {
        return $this->hasMany(Pass::class);
    }
}
