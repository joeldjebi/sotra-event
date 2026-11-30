<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\SalesChannel;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\EventDetailResource;
use App\Services\Sales\EventCatalog;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Catalogue des événements en vente sur l'application (SP-01 à SP-05).
 */
#[Group('Événements', 'App spectateur · événements en vente : points d’embarquement, offres, prix et places. Sans jeton.', weight: 2)]
class EventController extends Controller
{
    /** Relations lues par EventDetailResource. */
    private const DETAIL_RELATIONS = ['venue', 'promoter', 'company', 'boardingPoints', 'dropZones', 'offers', 'prices'];

    public function __construct(private readonly EventCatalog $catalog) {}

    /**
     * Événements en vente, avec toutes leurs informations (mis en avant en premier, puis par date).
     *
     * Chaque événement a le même contenu que `GET /events/{event}` : l'application peut ouvrir le détail sans
     * nouvel appel. Recherche facultative par nom d'événement ou de lieu (`q`).
     *
     * @unauthenticated
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $events = $this->catalog->listing(SalesChannel::App, $request->string('q')->toString())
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
}
