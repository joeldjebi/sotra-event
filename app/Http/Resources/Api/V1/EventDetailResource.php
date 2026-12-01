<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\DropZoneUsage;
use App\Models\BoardingPoint;
use App\Models\BoardingStop;
use App\Models\DropZone;
use App\Models\Event;
use App\Services\Sales\EventCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Événement complet : informations, lieu, organisateur, transporteur, points d'embarquement, zones de dépose et de
 * reprise, offres avec prix et places restantes. Utilisé par la liste (`GET /events`) et le détail (SP-02 à SP-07).
 *
 * @mixin Event
 */
class EventDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $catalog = app(EventCatalog::class);

        $activePoints = $this->boardingPoints->whereNull('cancelled_at');

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'category' => ['id' => $this->category->id, 'name' => $this->category->name, 'slug' => $this->category->slug],
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'featured' => $this->featured,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'doors_open_at' => $this->doors_open_at?->toIso8601String(),
            'original_starts_at' => $this->original_starts_at?->toIso8601String(),
            'postponed' => $this->postponed_at !== null,
            'venue' => [
                'id' => $this->venue->id,
                'name' => $this->venue->name,
                'address' => $this->venue->address,
                'city' => $this->venue->city,
                'latitude' => $this->venue->location->getLatitude(),
                'longitude' => $this->venue->location->getLongitude(),
            ],
            'organizer' => ['name' => $this->promoter->name],
            'transport_company' => ['name' => $this->company->name],
            'visual_url' => $this->visualUrl(),
            'from_price' => $this->prices->min('price'),
            'communes_count' => $activePoints->pluck('commune_code')->unique()->count(),
            'fee_rate' => (float) $this->fee_rate,
            'max_passes_per_order' => (int) config('eventtrans.sales.max_passes_per_order'),
            // NF-14 : à faire accepter avant l'achat (champ accept_terms de POST /orders).
            'terms' => [
                'version' => (string) config('eventtrans.legal.terms_version'),
                'terms_url' => route('legal.terms'),
                'privacy_url' => route('legal.privacy'),
            ],
            'boarding_points' => $activePoints->map(fn (BoardingPoint $point) => [
                'id' => $point->id,
                'commune' => $point->commune,
                'commune_code' => $point->commune_code,
                'place' => $point->place,
                'zone' => $point->zone,
                'latitude' => $point->location->getLatitude(),
                'longitude' => $point->location->getLongitude(),
                'distance_km' => (float) $point->distance_km,
                'travel_minutes' => $point->travel_minutes,
                'boarding_call_at' => $point->boardingCallAt()->toIso8601String(),
                'departure_at' => $point->departure_at->toIso8601String(),
                'return_departure_at' => $point->return_departure_at->toIso8601String(),
                /** Arrêts du bus entre ce point et le lieu (facultatifs, même prix que le point). */
                'stops' => $point->stops->map(fn (BoardingStop $stop) => $stop->toApiArray())->values()->all(),
            ])->values()->all(),
            'dropoff_zones' => $this->zonesFor(DropZoneUsage::DropOff),
            'pickup_zones' => $this->zonesFor(DropZoneUsage::PickUp),
            'offers' => array_map(fn (array $offer) => [
                'offer' => $offer['offer']->value,
                'label' => $offer['offer']->label(),
                'tagline' => $offer['offer']->tagline(),
                // Liste explicite : un tableau indexé par zone serait réindexé par la sérialisation JSON.
                'prices' => collect($offer['prices'])->flatMap(fn (array $byZone, string $type) => collect($byZone)
                    ->map(fn (int $price, int $zone) => ['zone' => $zone, 'pass_type' => $type, 'price' => $price])->values())->values()->all(),
                'remaining' => $offer['remaining'],
            ], $catalog->offers($this->resource)),
        ];
    }

    /**
     * @return list<array{name: string, scheduled_at: string|null, latitude: float, longitude: float, radius_m: int}>
     */
    private function zonesFor(DropZoneUsage $usage): array
    {
        return $this->dropZones->where('usage', $usage)->map(fn (DropZone $zone) => [
            'name' => $zone->name,
            'scheduled_at' => $zone->scheduled_at?->toIso8601String(),
            'latitude' => $zone->location->getLatitude(),
            'longitude' => $zone->location->getLongitude(),
            'radius_m' => $zone->radius_m,
        ])->values()->all();
    }
}
