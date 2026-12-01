<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\PassType;
use App\Enums\SalesChannel;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EventIndexRequest;
use App\Http\Resources\Api\V1\EventDetailResource;
use App\Models\BoardingPoint;
use App\Models\BoardingStop;
use App\Models\Event;
use App\Services\Sales\EventCatalog;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Catalogue des événements en vente sur l'application (SP-01 à SP-05).
 */
#[Group('Événements', 'App spectateur · événements en vente : points d’embarquement, offres, prix et places. Sans jeton.', weight: 2)]
class EventController extends Controller
{
    /** Relations lues par EventDetailResource. */
    private const DETAIL_RELATIONS = ['category', 'venue', 'promoter', 'company', 'boardingPoints.stops', 'dropZones', 'offers', 'prices'];

    public function __construct(private readonly EventCatalog $catalog) {}

    /**
     * Événements en vente, avec toutes leurs informations (mis en avant en premier, puis par date).
     *
     * Chaque événement a le même contenu que `GET /events/{event}` : l'application peut ouvrir le détail sans
     * nouvel appel. Tous les filtres sont facultatifs et se combinent : recherche par nom d'événement ou de lieu
     * (`q`), catégorie (`category` : identifiant ou slug de `GET /categories`), période (`date_from`, `date_to`),
     * commune d'embarquement (`commune`, ex. `YOP`), lieu (`venue_id`), offre (`offer`), prix « dès » maximal
     * (`max_price`) et événements mis en avant (`featured=1`).
     *
     * @unauthenticated
     */
    public function index(EventIndexRequest $request): AnonymousResourceCollection
    {
        $events = $this->catalog->listing(SalesChannel::App, $request->string('q')->toString(), $request->filters())
            ->load(self::DETAIL_RELATIONS);

        return EventDetailResource::collection($events);
    }

    /**
     * Détail d'un événement : points d'embarquement, offres, prix par zone et places restantes.
     *
     * @unauthenticated
     */
    public function show(int $event): EventDetailResource
    {
        $model = $this->catalog->onSale(SalesChannel::App)
            ->with(self::DETAIL_RELATIONS)
            ->findOrFail($event);

        return new EventDetailResource($model);
    }

    /**
     * Points d'embarquement d'un événement, pour la liste de choix.
     *
     * Points actifs, dans l'ordre d'affichage. L'`id` est la valeur à envoyer dans `boarding_point_id`
     * (`POST /orders/quote`, `POST /orders`), `label` le texte à afficher dans la liste. `stops` : arrêts du bus entre
     * ce point et le lieu (facultatifs, même prix), avec l'heure de passage ; le spectateur peut y monter.
     *
     * @unauthenticated
     */
    public function boardingPoints(int $event): JsonResponse
    {
        $model = $this->findOnSale($event);

        return response()->json([
            'data' => $model->boardingPoints->whereNull('cancelled_at')->values()->map(fn (BoardingPoint $point) => [
                'id' => $point->id,
                /** Texte à afficher dans la liste : commune, lieu et zone. */
                'label' => "{$point->commune} · {$point->place} (zone {$point->zone})",
                'commune' => $point->commune,
                'commune_code' => $point->commune_code,
                'place' => $point->place,
                'zone' => $point->zone,
                'latitude' => $point->location->getLatitude(),
                'longitude' => $point->location->getLongitude(),
                'boarding_call_at' => $point->boardingCallAt()->toIso8601String(),
                'departure_at' => $point->departure_at->toIso8601String(),
                'return_departure_at' => $point->return_departure_at->toIso8601String(),
                /** Arrêts du bus sur le trajet vers le lieu (facultatifs, même prix) : `id` à envoyer dans `boarding_stop_id`. */
                'stops' => $point->stops->map(fn (BoardingStop $stop) => $stop->toApiArray())->values()->all(),
            ]),
        ]);
    }

    /**
     * Offres et types de Pass d'un événement, pour les listes de choix.
     *
     * Pour chaque offre en vente (valeur à envoyer dans `offer`), les types de Pass (valeur à envoyer dans
     * `pass_type`) avec leur prix et leurs places restantes. Avec `boarding_point_id`, les prix sont ceux de la zone
     * de ce point et `available` indique si ce type de Pass est vendu pour ce point ; sans lui, `price` est le plus
     * bas prix toutes zones (« dès »). `remaining` à `null` : pas de limite de places.
     *
     * @unauthenticated
     */
    public function offers(Request $request, int $event): JsonResponse
    {
        $model = $this->findOnSale($event);
        $request->validate(['boarding_point_id' => ['nullable', 'integer']]);
        $point = $request->filled('boarding_point_id')
            ? $model->boardingPoints->whereNull('cancelled_at')->firstWhere('id', $request->integer('boarding_point_id')) ?? abort(404, 'Point d\'embarquement introuvable pour cet événement.')
            : null;

        return response()->json([
            'data' => array_map(fn (array $offer) => [
                'offer' => $offer['offer']->value,
                'label' => $offer['offer']->label(),
                'tagline' => $offer['offer']->tagline(),
                'pass_types' => array_map(function (PassType $type) use ($offer, $point): array {
                    $prices = $offer['prices'][$type->value];
                    $price = $point !== null ? ($prices[$point->zone] ?? null) : ($prices === [] ? null : min($prices));
                    $remaining = $offer['remaining'][$type->value];

                    return [
                        'pass_type' => $type->value,
                        'label' => $type->label(),
                        /** Prix d'un Pass en FCFA hors frais : zone du point choisi, ou plus bas prix sans point. */
                        'price' => $price,
                        /** Places restantes ; `null` : pas de limite. */
                        'remaining' => $remaining,
                        /** Vendu et encore disponible : à proposer dans la liste. */
                        'available' => $price !== null && ($remaining === null || $remaining > 0),
                    ];
                }, PassType::cases()),
            ], $this->catalog->offers($model)),
        ]);
    }

    private function findOnSale(int $event): Event
    {
        return $this->catalog->onSale(SalesChannel::App)->with(['boardingPoints.stops', 'offers', 'prices'])->findOrFail($event);
    }
}
