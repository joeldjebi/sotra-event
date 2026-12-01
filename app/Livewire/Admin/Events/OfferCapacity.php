<?php

namespace App\Livewire\Admin\Events;

use App\Enums\Offer;
use App\Enums\Permission;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\Event;
use App\Models\EventOffer;
use App\Services\CompanyDefaultLines;
use App\Services\FleetCheck;
use App\Services\Sales\CapacityService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Onglet 5 · Bus et places par offre, facultatif (RG-08) : l'admin fixe ou corrige, à tout moment, la capacité de chaque offre
 * active (bus × places par bus). Vide : la capacité vient des lignes par défaut de la compagnie, ou c'est la
 * compagnie qui la saisit (Plan de transport). Elle ne descend jamais sous les places déjà vendues.
 */
class OfferCapacity extends Component
{
    use AuthorizesPermission;

    public Event $event;

    /** @var array<int|string, array{bus_count: string, seats_per_bus: string}> indexé par id d'EventOffer */
    public array $capacity = [];

    protected function permission(): Permission
    {
        return Permission::EventsManage;
    }

    public function mount(Event $event): void
    {
        $this->event = $event;
        $this->fillFromOffers();
    }

    /**
     * Les offres actives changent avec la grille tarifaire : nouvelles lignes ajoutées, saisies en cours conservées.
     */
    #[On('event-updated')]
    public function refreshOffers(): void
    {
        $this->event->unsetRelation('offers');
        $this->fillFromOffers(keepInput: true);
    }

    public function save(CapacityService $capacityService): void
    {
        $this->authorizeManage();
        $offers = $this->offers();
        $rules = [];

        foreach ($offers as $offer) {
            $rules["capacity.{$offer->id}.bus_count"] = ["required_with:capacity.{$offer->id}.seats_per_bus", 'nullable', 'integer', 'between:1,1000'];
            $rules["capacity.{$offer->id}.seats_per_bus"] = ["required_with:capacity.{$offer->id}.bus_count", 'nullable', 'integer', 'between:10,200'];
        }

        $this->validate($rules, [
            'capacity.*.bus_count.required_with' => 'Indiquez aussi le nombre de bus.',
            'capacity.*.bus_count.between' => 'Entre 1 et 1 000 bus.',
            'capacity.*.seats_per_bus.required_with' => 'Indiquez aussi les places par bus.',
            'capacity.*.seats_per_bus.between' => 'Entre 10 et 200 places.',
        ]);

        $errors = [];

        foreach ($offers as $offer) {
            $occupied = $capacityService->occupiedSeats($this->event, $offer->offer);
            $busCount = $this->capacity[$offer->id]['bus_count'];
            $seatsPerBus = $this->capacity[$offer->id]['seats_per_bus'];
            $capacity = $busCount !== '' && $seatsPerBus !== '' ? (int) $busCount * (int) $seatsPerBus : null;

            if ($occupied > 0 && ($capacity === null || $capacity < $occupied)) {
                $errors["capacity.{$offer->id}.bus_count"] = "{$offer->offer->label()} : {$occupied} places déjà vendues, la capacité ne peut pas descendre en dessous"
                    .($capacity === null ? '.' : " ({$busCount} × {$seatsPerBus} = {$capacity}).");
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($offers as $offer) {
            $busCount = $this->capacity[$offer->id]['bus_count'];
            $seatsPerBus = $this->capacity[$offer->id]['seats_per_bus'];

            $offer->update([
                'bus_count' => $busCount !== '' ? (int) $busCount : null,
                'seats_per_bus' => $seatsPerBus !== '' ? (int) $seatsPerBus : null,
            ]);
        }

        $this->dispatch('event-updated');
        $this->notify('Bus et places par offre enregistrés.');
    }

    /**
     * Reprend la capacité proposée par les lignes par défaut de la compagnie pour une offre.
     */
    public function applySuggestion(int $offerId, CompanyDefaultLines $defaultLines): void
    {
        $this->authorizeManage();
        $offer = $this->offers()->firstWhere('id', $offerId) ?? abort(404);
        $suggestion = $defaultLines->capacityFor($this->event, $offer->offer);

        if ($suggestion !== null) {
            $this->capacity[$offer->id] = ['bus_count' => (string) $suggestion['bus_count'], 'seats_per_bus' => (string) $suggestion['seats_per_bus']];
        }
    }

    private function fillFromOffers(bool $keepInput = false): void
    {
        $capacity = [];

        foreach ($this->offers() as $offer) {
            $capacity[$offer->id] = $keepInput && isset($this->capacity[$offer->id])
                ? $this->capacity[$offer->id]
                : ['bus_count' => (string) $offer->bus_count, 'seats_per_bus' => (string) $offer->seats_per_bus];
        }

        $this->capacity = $capacity;
    }

    /**
     * @return Collection<int, EventOffer>
     */
    private function offers(): Collection
    {
        return $this->event->offers()->get()->sortBy(fn (EventOffer $offer) => array_search($offer->offer, Offer::ordered(), true))->values();
    }

    public function render(CapacityService $capacityService, CompanyDefaultLines $defaultLines, FleetCheck $fleetCheck): View
    {
        $this->event->load(['company', 'boardingPoints']);
        $offers = $this->offers();

        return view('livewire.admin.events.offer-capacity', [
            'offers' => $offers,
            'occupied' => $offers->mapWithKeys(fn (EventOffer $offer) => [$offer->id => $capacityService->occupiedSeats($this->event, $offer->offer)])->all(),
            'fleetWarnings' => $offers->mapWithKeys(fn (EventOffer $offer) => [$offer->id => $fleetCheck->warnings(
                $this->event->company,
                $offer->offer,
                ctype_digit($this->capacity[$offer->id]['bus_count'] ?? '') ? (int) $this->capacity[$offer->id]['bus_count'] : null,
                ctype_digit($this->capacity[$offer->id]['seats_per_bus'] ?? '') ? (int) $this->capacity[$offer->id]['seats_per_bus'] : null,
            )])->all(),
            'suggestions' => $offers->mapWithKeys(fn (EventOffer $offer) => [$offer->id => $defaultLines->capacityFor($this->event, $offer->offer)])->all(),
        ]);
    }
}
