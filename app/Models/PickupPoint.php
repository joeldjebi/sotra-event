<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Clickbar\Magellan\Data\Geometries\Point;
use Database\Factories\PickupPointFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Point de ramassage du catalogue de l'admin : repris à l'étape 2 d'un événement (position, trajet, arrêts).
 *
 * @property int $id
 * @property string $commune_code
 * @property string $name
 * @property Point $location
 * @property int|null $venue_id lieu desservi ; null : tous les lieux
 * @property int|null $travel_minutes durée de trajet indicative ; null : estimée depuis la distance
 * @property bool $is_main point proposé en premier pour sa commune
 * @property bool $needs_review position importée non trouvée sur OpenStreetMap : à placer sur la carte
 */
#[Fillable(['commune_code', 'name', 'location', 'venue_id', 'travel_minutes', 'is_main', 'needs_review'])]
class PickupPoint extends Model
{
    /** @use HasFactory<PickupPointFactory> */
    use Auditable, HasFactory;

    protected function casts(): array
    {
        return [
            'location' => Point::class,
            'travel_minutes' => 'integer',
            'is_main' => 'boolean',
            'needs_review' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Venue, $this>
     */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    /**
     * @return HasMany<PickupPointStop, $this>
     */
    public function stops(): HasMany
    {
        return $this->hasMany(PickupPointStop::class)->orderBy('minutes_after_departure')->orderBy('position');
    }

    /**
     * Points qui desservent ce lieu (ou tous les lieux), le point principal de chaque commune en premier.
     *
     * @param  Builder<PickupPoint>  $query
     */
    public function scopeServing(Builder $query, int $venueId): void
    {
        $query->where(fn (Builder $inner) => $inner->whereNull('venue_id')->orWhere('venue_id', $venueId))
            ->orderByDesc('is_main')->orderBy('name');
    }

    public function communeName(): string
    {
        return (string) (config('eventtrans.communes')[$this->commune_code] ?? $this->commune_code);
    }
}
