<?php

namespace App\Livewire\Admin\Events;

use App\Enums\Permission;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\BoardingPoint;
use App\Models\BoardingStop;
use App\Models\CompanyLine;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PickupPoint;
use App\Models\PickupPointStop;
use App\Services\CompanyDefaultLines;
use App\Services\ZoneResolver;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Étape 2 · Points d'embarquement (AD-02, RG-06) : commune, lieu de montée, horaires aller et retour,
 * zone calculée depuis la distance au lieu (forçage justifié possible). Pas de quota par point (RG-08).
 * Points d'arrêt (facultatifs) : arrêts du bus entre le point et le lieu, au même prix que le point.
 */
class BoardingPointsStep extends Component
{
    use AuthorizesPermission;

    public Event $event;

    public bool $showForm = false;

    public ?int $editingId = null;

    /** Ligne par défaut de la compagnie dont le point est issu ('' : point saisi librement). */
    public string $company_line_id = '';

    /** Point du catalogue de l'admin dont le point est issu ('' : aucun). */
    public string $pickup_point_id = '';

    public string $commune_code = '';

    public string $place = '';

    public string $latitude = '';

    public string $longitude = '';

    public string $departure_time = '15:30';

    public string $return_time = '23:30';

    public string $travel_minutes = '';

    public bool $zone_forced = false;

    public string $forced_zone = '1';

    public string $zone_justification = '';

    /** Feuille « Points d'arrêt » du point choisi. */
    public bool $showStops = false;

    public ?int $stopsPointId = null;

    public ?int $editingStopId = null;

    public string $stop_name = '';

    public string $stop_latitude = '';

    public string $stop_longitude = '';

    public string $stop_minutes = '';

    protected function permission(): Permission
    {
        return Permission::EventsManage;
    }

    public function mount(Event $event): void
    {
        $this->event = $event;
    }

    public function create(): void
    {
        $this->reset(['editingId', 'company_line_id', 'pickup_point_id', 'commune_code', 'place', 'latitude', 'longitude', 'departure_time', 'return_time', 'travel_minutes', 'zone_forced', 'forced_zone', 'zone_justification']);
        $this->resetValidation();
        $this->showForm = true;
    }

    public function edit(int $pointId): void
    {
        $point = $this->event->boardingPoints()->findOrFail($pointId);
        $this->resetValidation();
        $this->editingId = $point->id;
        $this->company_line_id = (string) $point->company_line_id;
        $this->pickup_point_id = (string) $point->pickup_point_id;
        $this->commune_code = $point->commune_code;
        $this->place = $point->place;
        $this->latitude = (string) $point->location->getLatitude();
        $this->longitude = (string) $point->location->getLongitude();
        $this->departure_time = $point->departure_at->format('H:i');
        $this->return_time = $point->return_departure_at->format('H:i');
        $this->travel_minutes = (string) $point->travel_minutes;
        $this->zone_forced = $point->zone_forced;
        $this->forced_zone = (string) $point->zone;
        $this->zone_justification = (string) $point->zone_justification;
        $this->showForm = true;
    }

    /**
     * Lieu habituel choisi : commune, nom et position repris de la ligne de la compagnie (modifiables ensuite).
     */
    public function updatedCompanyLineId(string $lineId): void
    {
        $line = $lineId === '' ? null : $this->servingLines()->firstWhere('id', (int) $lineId);

        if ($line === null) {
            $this->company_line_id = '';

            return;
        }

        $this->commune_code = $line->commune_code;
        $this->place = $line->place;
        $this->latitude = (string) $line->location->getLatitude();
        $this->longitude = (string) $line->location->getLongitude();
    }

    /**
     * Commune choisie pour un nouveau point : son point de ramassage principal du catalogue est repris d'office
     * (sauf si un lieu habituel de la compagnie est déjà choisi).
     */
    public function updatedCommuneCode(string $code): void
    {
        $this->pickup_point_id = '';

        if ($this->editingId !== null || $this->company_line_id !== '') {
            return;
        }

        $point = $this->pickupPoints($code)->first();

        if ($point !== null) {
            $this->applyPickupPoint($point);
        }
    }

    /**
     * Point du catalogue choisi : nom, position, durée de trajet et horaires proposés (modifiables ensuite).
     */
    public function updatedPickupPointId(string $pointId): void
    {
        $point = $pointId === '' ? null : $this->pickupPoints($this->commune_code)->firstWhere('id', (int) $pointId);

        if ($point === null) {
            $this->pickup_point_id = '';

            return;
        }

        $this->applyPickupPoint($point);
    }

    private function applyPickupPoint(PickupPoint $point): void
    {
        $zones = app(ZoneResolver::class);
        $travelMinutes = $point->travel_minutes ?? $zones->estimatedTravelMinutes($zones->distanceKm($this->event->venue->location, $point->location));
        [$departureAt, $returnAt] = app(CompanyDefaultLines::class)->suggestedSchedule($this->event, $travelMinutes);

        $this->pickup_point_id = (string) $point->id;
        $this->commune_code = $point->commune_code;
        $this->place = $point->name;
        $this->latitude = (string) $point->location->getLatitude();
        $this->longitude = (string) $point->location->getLongitude();
        $this->travel_minutes = (string) $travelMinutes;
        $this->departure_time = $departureAt->format('H:i');
        $this->return_time = $returnAt->format('H:i');
    }

    /**
     * Points du catalogue d'une commune qui desservent le lieu de l'événement, le principal en premier.
     *
     * @return Collection<int, PickupPoint>
     */
    private function pickupPoints(string $communeCode): Collection
    {
        return $communeCode === '' ? new Collection
            : PickupPoint::query()->withCount('stops')->where('commune_code', $communeCode)->serving($this->event->venue_id)->get();
    }

    /**
     * Crée les points des communes où la compagnie a une ligne par défaut et qui n'en ont pas encore.
     */
    public function importDefaultLines(CompanyDefaultLines $defaultLines): void
    {
        $created = $defaultLines->importBoardingPoints($this->event);
        $this->dispatch('event-updated');
        $this->notify($created > 0
            ? "{$created} point(s) repris des lignes de {$this->event->company->name}. Vérifiez les horaires."
            : 'Toutes les lignes de la compagnie pour ce lieu sont déjà reprises.', $created > 0 ? 'success' : 'info');
    }

    public function save(ZoneResolver $zones, CompanyDefaultLines $defaultLines): void
    {

        $this->validate([
            'company_line_id' => ['nullable', Rule::in($this->servingLines()->pluck('id')->map(fn (int $id) => (string) $id)->all())],
            'pickup_point_id' => ['nullable', 'exists:pickup_points,id'],
            'commune_code' => ['required', Rule::in(array_keys((array) config('eventtrans.communes')))],
            'place' => ['required', 'string', 'max:120'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'departure_time' => ['required', 'date_format:H:i'],
            'return_time' => ['required', 'date_format:H:i'],
            'travel_minutes' => ['nullable', 'integer', 'between:5,300'],
            'zone_forced' => ['boolean'],
            'forced_zone' => [Rule::requiredIf($this->zone_forced), Rule::in(array_map('strval', ZoneResolver::zones()))],
            'zone_justification' => [Rule::requiredIf($this->zone_forced), 'nullable', 'string', 'max:255'],
        ], attributes: [
            'company_line_id' => 'lieu habituel', 'commune_code' => 'commune', 'place' => 'lieu de montée', 'departure_time' => 'départ aller',
            'return_time' => 'départ retour', 'travel_minutes' => 'durée de trajet', 'zone_justification' => 'justification',
        ]);

        [$departureAt, $returnAt] = $this->schedule();

        $location = Point::makeGeodetic((float) $this->latitude, (float) $this->longitude);
        $distance = $zones->distanceKm($this->event->venue->location, $location);

        $point = BoardingPoint::query()->updateOrCreate(['id' => $this->editingId, 'event_id' => $this->event->id], [
            'company_line_id' => $this->company_line_id !== '' ? (int) $this->company_line_id : null,
            'pickup_point_id' => $this->pickup_point_id !== '' ? (int) $this->pickup_point_id : null,
            'commune' => config('eventtrans.communes')[$this->commune_code],
            'commune_code' => $this->commune_code,
            'place' => $this->place,
            'location' => $location,
            'distance_km' => $distance,
            'zone' => $this->zone_forced ? (int) $this->forced_zone : $zones->zoneFor($distance),
            'zone_forced' => $this->zone_forced,
            'zone_justification' => $this->zone_forced ? $this->zone_justification : null,
            'departure_at' => $departureAt,
            'return_departure_at' => $returnAt,
            'travel_minutes' => $this->travel_minutes !== '' ? (int) $this->travel_minutes : $zones->estimatedTravelMinutes($distance),
        ] + ($this->editingId === null ? ['position' => (int) $this->event->boardingPoints()->max('position') + 1] : []));

        // Point saisi librement près d'un lieu habituel de la compagnie : rattaché à cette ligne (bus repris).
        $defaultLines->linkBoardingPoints($this->event);
        $copiedStops = $this->copyCatalogStops($point);

        $this->showForm = false;
        $this->dispatch('event-updated');
        $this->notify("{$point->commune} · {$point->place} : zone {$point->zone} ({$point->distance_km} km)."
            .($copiedStops > 0 ? " {$copiedStops} arrêt(s) repris du catalogue." : ''));
    }

    /**
     * Point repris du catalogue et encore sans arrêt : ses arrêts y sont recopiés (ceux qui tiennent dans le trajet,
     * sauf ceux dont la position importée reste à vérifier).
     */
    private function copyCatalogStops(BoardingPoint $point): int
    {
        if ($point->pickup_point_id === null || $point->stops()->exists()) {
            return 0;
        }

        $copied = 0;

        $catalogStops = PickupPointStop::query()->where('pickup_point_id', $point->pickup_point_id)->where('needs_review', false)
            ->orderBy('minutes_after_departure')->orderBy('position')->get();

        foreach ($catalogStops as $stop) {
            if ($stop->minutes_after_departure > (int) $point->travel_minutes) {
                continue;
            }

            $point->stops()->create([
                'name' => $stop->name,
                'location' => $stop->location,
                'minutes_after_departure' => $stop->minutes_after_departure,
                'position' => ++$copied,
            ]);
        }

        return $copied;
    }

    public function delete(int $pointId): void
    {
        $point = $this->event->boardingPoints()->findOrFail($pointId);

        if (OrderItem::query()->where('boarding_point_id', $point->id)->exists() || Order::query()->where('boarding_point_id', $point->id)->exists()) {
            $this->notify("{$point->commune} · {$point->place} a déjà des commandes : il ne peut pas être supprimé. Pour le fermer en prévenant les spectateurs, utilisez « Annuler ou reporter ».", 'danger');

            return;
        }

        $point->delete();
        $this->dispatch('event-updated');
        $this->notify("Point {$point->commune} supprimé.");
    }

    /**
     * Ouvre les points d'arrêt (PA) d'un point d'embarquement : arrêts facultatifs du bus jusqu'au lieu.
     */
    public function manageStops(int $pointId): void
    {
        $this->stopsPointId = $this->event->boardingPoints()->findOrFail($pointId)->id;
        $this->newStop();
        $this->showStops = true;
    }

    public function newStop(): void
    {
        $this->reset(['editingStopId', 'stop_name', 'stop_latitude', 'stop_longitude', 'stop_minutes']);
        $this->resetValidation();
    }

    public function editStop(int $stopId): void
    {
        $stop = $this->stopsPoint()->stops()->findOrFail($stopId);
        $this->resetValidation();
        $this->editingStopId = $stop->id;
        $this->stop_name = $stop->name;
        $this->stop_latitude = (string) $stop->location->getLatitude();
        $this->stop_longitude = (string) $stop->location->getLongitude();
        $this->stop_minutes = (string) $stop->minutes_after_departure;
    }

    public function saveStop(): void
    {
        $point = $this->stopsPoint();

        $this->validate([
            'stop_name' => ['required', 'string', 'max:120'],
            'stop_latitude' => ['required', 'numeric', 'between:-90,90'],
            'stop_longitude' => ['required', 'numeric', 'between:-180,180'],
            'stop_minutes' => ['required', 'integer', 'min:1', 'max:'.max(1, (int) $point->travel_minutes)],
        ], [
            'stop_minutes.max' => "L'arrêt doit être sur le trajet : au plus {$point->travel_minutes} min après le départ (durée du trajet jusqu'au lieu).",
        ], [
            'stop_name' => 'nom de l\'arrêt', 'stop_latitude' => 'latitude', 'stop_longitude' => 'longitude', 'stop_minutes' => 'passage après le départ',
        ]);

        $stop = BoardingStop::query()->updateOrCreate(['id' => $this->editingStopId, 'boarding_point_id' => $point->id], [
            'name' => $this->stop_name,
            'location' => Point::makeGeodetic((float) $this->stop_latitude, (float) $this->stop_longitude),
            'minutes_after_departure' => (int) $this->stop_minutes,
        ] + ($this->editingStopId === null ? ['position' => (int) $point->stops()->max('position') + 1] : []));

        $this->newStop();
        $this->dispatch('event-updated');
        $this->notify("Arrêt {$stop->name} : passage vers {$stop->fresh()?->passageAt()->format('H\hi')}.");
    }

    public function deleteStop(int $stopId): void
    {
        $stop = $this->stopsPoint()->stops()->findOrFail($stopId);
        $stop->delete();

        if ($this->editingStopId === $stopId) {
            $this->newStop();
        }

        $this->dispatch('event-updated');
        $this->notify("Arrêt {$stop->name} supprimé. Les spectateurs qui l'avaient choisi monteront au point d'embarquement.");
    }

    private function stopsPoint(): BoardingPoint
    {
        return $this->event->boardingPoints()->findOrFail($this->stopsPointId);
    }

    /**
     * Compose les horaires avec la date de l'événement. Le retour passe au lendemain s'il est plus tôt
     * que l'aller (ex. 00 h 30). Contrôles AD-06 : aller avant le début, retour après la fin prévue.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function schedule(): array
    {
        $day = $this->event->starts_at->toDateString();
        $departureAt = Carbon::parse("{$day} {$this->departure_time}");
        $returnAt = Carbon::parse("{$day} {$this->return_time}");

        if ($returnAt->lte($departureAt)) {
            $returnAt->addDay();
        }

        $errors = [];

        if ($departureAt->gte($this->event->starts_at)) {
            $errors['departure_time'] = 'Le départ aller doit précéder le début de l\'événement ('.$this->event->starts_at->format('H\hi').').';
        }

        if ($returnAt->lt($this->event->ends_at)) {
            $errors['return_time'] = 'Le départ retour doit être après la fin prévue ('.$this->event->ends_at->format('H\hi').') (AD-06).';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$departureAt, $returnAt];
    }

    /**
     * Lignes de la compagnie qui desservent le lieu de l'événement.
     *
     * @return Collection<int, CompanyLine>
     */
    private function servingLines(): Collection
    {
        return once(fn () => $this->event->company->lines()->serving($this->event->venue_id)->orderBy('commune_code')->orderBy('place')->get());
    }

    public function render(): View
    {
        return view('livewire.admin.events.boarding-points-step', [
            'points' => $this->event->boardingPoints()->withCount('stops')->get(),
            'stopsPoint' => $this->stopsPointId !== null ? $this->event->boardingPoints()->with('stops')->find($this->stopsPointId) : null,
            'communes' => collect((array) config('eventtrans.communes'))->mapWithKeys(fn ($name, $code) => [$code => "{$name} ({$code})"])->all(),
            'zoneOptions' => collect(ZoneResolver::zones())->mapWithKeys(fn (int $zone) => [(string) $zone => "Zone {$zone} · ".ZoneResolver::zoneLabel($zone)])->all(),
            'hasOrders' => $this->event->hasOrders(),
            'pickupOptions' => $this->pickupPoints($this->commune_code)->mapWithKeys(fn (PickupPoint $point) => [(string) $point->id => $point->name.($point->is_main ? ' (principal)' : '').($point->needs_review ? ' · position à vérifier' : '').($point->stops_count > 0 ? " · {$point->stops_count} arrêt(s)" : '')])->all(),
            'servingLines' => $this->servingLines()->mapWithKeys(fn (CompanyLine $line) => [(string) $line->id => $line->label()])->all(),
            'leadMinutes' => (int) config('eventtrans.events.boarding_lead_minutes'),
        ]);
    }
}
