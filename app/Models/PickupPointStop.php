<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Arrêt d'un point de ramassage du catalogue, recopié dans les points d'arrêt des événements.
 *
 * @property int $id
 * @property int $pickup_point_id
 * @property string $name
 * @property Point $location
 * @property int $minutes_after_departure
 * @property int $position
 * @property bool $needs_review position importée non trouvée sur OpenStreetMap : à placer sur la carte
 */
#[Fillable(['pickup_point_id', 'name', 'location', 'minutes_after_departure', 'position', 'needs_review'])]
class PickupPointStop extends Model
{
    use Auditable;

    protected function casts(): array
    {
        return [
            'location' => Point::class,
            'minutes_after_departure' => 'integer',
            'position' => 'integer',
            'needs_review' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<PickupPoint, $this>
     */
    public function pickupPoint(): BelongsTo
    {
        return $this->belongsTo(PickupPoint::class);
    }
}
