<?php

namespace App\Livewire\Company;

use App\Enums\Direction;
use App\Enums\EventStatus;
use App\Enums\NegotiationSubject;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Enums\Permission;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\BoardingPoint;
use App\Models\Event;
use App\Models\EventOffer;
use App\Models\Mission;
use App\Models\User;
use App\Services\EventWorkflow;
use App\Services\FleetCheck;
use App\Services\Reporting\EventSalesReport;
use App\Services\Sales\CapacityService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Espace compagnie · Détail d'un événement, en pleine page : informations, contacts, carte des points et des zones,
 * offres et capacité (bus × places, flotte), points d'embarquement avec ventes, grille tarifaire, conditions
 * financières, ventes et transport (missions, affectations), échanges avec ACCES TRANS ; accepter ou négocier
 * une proposition. Le scope compagnie limite aux événements de la compagnie ; un brouillon reste invisible.
 */
class EventDetail extends Component
{
    use AuthorizesPermission;

    #[Locked]
    public int $eventId;

    public string $subject = 'tarifs';

    public string $message = '';

    protected function permission(): Permission
    {
        return Permission::ProposedEventsView;
    }

    protected function managePermission(): Permission
    {
        return Permission::ProposedEventsRespond;
    }

    public function mount(int $eventId): void
    {
        $this->eventId = $this->findEvent($eventId)->id;
    }

    public function accept(EventWorkflow $workflow): void
    {
        $this->authorizeManage();
        $event = $this->findEvent($this->eventId);
        $workflow->accept($event, $this->actor(), $this->message ?: null);
        $this->message = '';
        $this->notify("{$event->name} accepté.");
    }

    public function negotiate(EventWorkflow $workflow): void
    {
        $this->authorizeManage();
        $this->validate([
            'subject' => ['required', Rule::in(array_keys(NegotiationSubject::negotiable()))],
            'message' => ['required', 'string', 'max:2000'],
        ], attributes: ['subject' => 'objet', 'message' => 'message']);

        $workflow->negotiate($this->findEvent($this->eventId), $this->actor(), NegotiationSubject::from($this->subject), $this->message);
        $this->message = '';
        $this->notify('Votre demande a été transmise à ACCES TRANS.');
    }

    private function findEvent(int $eventId): Event
    {
        return Event::query()->whereIn('status', EventStatus::visibleToCompany())->findOrFail($eventId);
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    public function render(CapacityService $capacityService, FleetCheck $fleetCheck, EventSalesReport $salesReport): View
    {
        $event = Event::query()
            ->whereIn('status', EventStatus::visibleToCompany())
            ->with(['venue', 'promoter', 'company', 'category', 'boardingPoints', 'prices', 'offers', 'dropZones', 'negotiations.user', 'transportLead'])
            ->findOrFail($this->eventId);

        $offers = $event->offers->sortBy(fn (EventOffer $offer) => array_search($offer->offer, Offer::ordered(), true))->values();
        $canSeeSales = Gate::allows(Permission::SalesView->value);
        $sales = $canSeeSales ? $salesReport->build($event) : null;

        return view('livewire.company.event-detail', [
            'event' => $event,
            'offers' => $offers->map(fn (EventOffer $offer): array => [
                'model' => $offer,
                'sold' => $capacityService->occupiedSeats($event, $offer->offer),
                'warnings' => $fleetCheck->warnings($event->company, $offer->offer, $offer->bus_count, $offer->seats_per_bus),
            ])->all(),
            'grid' => $this->priceGrid($event),
            'sales' => $sales,
            'soldByPoint' => collect($sales['by_point'] ?? [])->mapWithKeys(fn (array $row): array => [$row['point']->id => $row['passes']])->all(),
            'transport' => $this->transport($event),
            'map' => $this->map($event),
            'subjects' => NegotiationSubject::negotiable(),
            'canRespond' => $this->canManage() && in_array($event->status, [EventStatus::Proposed, EventStatus::Negotiating], true),
            'canSeeSales' => $canSeeSales,
        ]);
    }

    /**
     * Missions générées et affectations complètes (bus, chauffeur, convoyeur), par sens.
     *
     * @return array<string, array{label: string, missions: int, assigned: int}>
     */
    private function transport(Event $event): array
    {
        $rows = [];

        foreach (Direction::cases() as $direction) {
            $missions = Mission::query()->where('event_id', $event->id)->where('direction', $direction);
            $rows[$direction->value] = [
                'label' => $direction->label(),
                'missions' => (clone $missions)->count(),
                'assigned' => (clone $missions)->whereNotNull('bus_id')->whereNotNull('driver_id')->whereNotNull('conveyor_id')->count(),
            ];
        }

        return $rows;
    }

    /**
     * Carte : le lieu, les points d'embarquement et les zones de dépose et de reprise.
     *
     * @return array<string, mixed>
     */
    private function map(Event $event): array
    {
        $markers = $event->boardingPoints->whereNull('cancelled_at')->map(fn (BoardingPoint $point): array => [
            'id' => 'point-'.$point->id,
            'lat' => $point->location->getLatitude(),
            'lng' => $point->location->getLongitude(),
            'label' => "{$point->commune} · {$point->place} (zone {$point->zone})",
            'tone' => 'neutral',
        ])->values()->push([
            'id' => 'venue',
            'lat' => $event->venue->location->getLatitude(),
            'lng' => $event->venue->location->getLongitude(),
            'label' => $event->venue->name,
            'tone' => 'success',
        ]);

        return [
            'center' => [$event->venue->location->getLatitude(), $event->venue->location->getLongitude()],
            'zoom' => 11,
            'fit' => true,
            'markers' => $markers->all(),
            'zones' => $event->dropZones->map(fn ($zone): array => [
                'lat' => $zone->location->getLatitude(),
                'lng' => $zone->location->getLongitude(),
                'radius' => $zone->radius_m,
                'label' => $zone->name.' · '.$zone->usage->label(),
            ])->values()->all(),
        ];
    }

    /**
     * Grille complète, par type de Pass vendu : prix[type][zone][offre]. Un type sans aucun prix n'est pas vendu.
     *
     * @return array<string, array{label: string, rows: array<int, array<string, int|null>>}>
     */
    private function priceGrid(Event $event): array
    {
        $grid = [];

        foreach (PassType::cases() as $passType) {
            $rows = [];

            foreach ($event->usedZones() as $zone) {
                foreach ($event->activeOffers() as $offer) {
                    $price = $event->prices->first(fn ($price) => $price->zone === $zone && $price->offer === $offer && $price->pass_type === $passType);
                    $rows[$zone][$offer->value] = $price?->price;
                }
            }

            if (collect($rows)->flatten()->filter()->isNotEmpty()) {
                $grid[$passType->value] = ['label' => $passType->label(), 'rows' => $rows];
            }
        }

        return $grid;
    }
}
