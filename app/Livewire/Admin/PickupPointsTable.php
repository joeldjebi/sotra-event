<?php

namespace App\Livewire\Admin;

use App\Enums\Permission;
use App\Livewire\Concerns\ManagesRecords;
use App\Models\PickupPoint;
use App\Models\PickupPointStop;
use App\Models\Venue;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Console ACCES EVENT · Points de ramassage : catalogue par commune (plusieurs par commune, un principal), avec
 * leurs arrêts. À l'étape 2 d'un événement, choisir une commune reprend ces points : position, trajet et arrêts.
 */
class PickupPointsTable extends Component
{
    use ManagesRecords;

    #[Url(as: 'commune', except: '')]
    public string $communeFilter = '';

    public string $commune_code = '';

    public string $name = '';

    public string $latitude = '';

    public string $longitude = '';

    public string $venue_id = '';

    public string $travel_minutes = '';

    public bool $is_main = false;

    /** Feuille « Arrêts » du point choisi. */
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

    public function create(): void
    {
        $this->reset(['editingId', 'commune_code', 'name', 'latitude', 'longitude', 'venue_id', 'travel_minutes', 'is_main']);
        $this->commune_code = $this->communeFilter;
        $this->resetValidation();
        $this->showForm = true;
    }

    public function edit(int $pointId): void
    {
        $point = PickupPoint::query()->findOrFail($pointId);
        $this->resetValidation();
        $this->editingId = $point->id;
        $this->commune_code = $point->commune_code;
        $this->name = $point->name;
        $this->latitude = (string) $point->location->getLatitude();
        $this->longitude = (string) $point->location->getLongitude();
        $this->venue_id = (string) $point->venue_id;
        $this->travel_minutes = (string) $point->travel_minutes;
        $this->is_main = $point->is_main;
        $this->showForm = true;
    }

    public function save(): void
    {
        $this->validate([
            'commune_code' => ['required', Rule::in(array_keys((array) config('eventtrans.communes')))],
            'name' => ['required', 'string', 'max:120'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'venue_id' => ['nullable', 'exists:venues,id'],
            'travel_minutes' => ['nullable', 'integer', 'between:5,300'],
            'is_main' => ['boolean'],
        ], attributes: ['commune_code' => 'commune', 'name' => 'nom du point', 'venue_id' => 'lieu desservi', 'travel_minutes' => 'durée de trajet']);

        $point = DB::transaction(function (): PickupPoint {
            // Un seul point principal par commune.
            if ($this->is_main) {
                PickupPoint::query()->where('commune_code', $this->commune_code)->whereKeyNot($this->editingId)->update(['is_main' => false]);
            }

            return PickupPoint::query()->updateOrCreate(['id' => $this->editingId], [
                'commune_code' => $this->commune_code,
                'name' => $this->name,
                'location' => Point::makeGeodetic((float) $this->latitude, (float) $this->longitude),
                'venue_id' => $this->venue_id !== '' ? (int) $this->venue_id : null,
                'travel_minutes' => $this->travel_minutes !== '' ? (int) $this->travel_minutes : null,
                'is_main' => $this->is_main,
                'needs_review' => false,
            ]);
        });

        $this->showForm = false;
        $this->notify("{$point->communeName()} · {$point->name} enregistré.");
    }

    public function delete(int $pointId): void
    {
        $point = PickupPoint::query()->findOrFail($pointId);
        $point->delete();
        $this->notify("{$point->name} retiré du catalogue. Les événements qui l'ont déjà repris le gardent.");
    }

    public function manageStops(int $pointId): void
    {
        $this->stopsPointId = PickupPoint::query()->findOrFail($pointId)->id;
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
            'stop_minutes' => ['required', 'integer', 'min:1', 'max:300'],
        ], attributes: [
            'stop_name' => 'nom de l\'arrêt', 'stop_latitude' => 'latitude', 'stop_longitude' => 'longitude', 'stop_minutes' => 'passage après le départ',
        ]);

        $stop = PickupPointStop::query()->updateOrCreate(['id' => $this->editingStopId, 'pickup_point_id' => $point->id], [
            'name' => $this->stop_name,
            'location' => Point::makeGeodetic((float) $this->stop_latitude, (float) $this->stop_longitude),
            'minutes_after_departure' => (int) $this->stop_minutes,
            'needs_review' => false,
        ] + ($this->editingStopId === null ? ['position' => (int) $point->stops()->max('position') + 1] : []));

        $this->newStop();
        $this->notify("Arrêt {$stop->name} enregistré (+{$stop->minutes_after_departure} min).");
    }

    public function deleteStop(int $stopId): void
    {
        $stop = $this->stopsPoint()->stops()->findOrFail($stopId);
        $stop->delete();

        if ($this->editingStopId === $stopId) {
            $this->newStop();
        }

        $this->notify("Arrêt {$stop->name} supprimé.");
    }

    private function stopsPoint(): PickupPoint
    {
        return PickupPoint::query()->findOrFail($this->stopsPointId);
    }

    public function render(): View
    {
        $communes = (array) config('eventtrans.communes');

        return view('livewire.admin.pickup-points-table', [
            'points' => PickupPoint::query()
                ->with('venue')->withCount(['stops', 'stops as stops_to_review_count' => fn ($query) => $query->where('needs_review', true)])
                ->when($this->communeFilter !== '', fn ($query) => $query->where('commune_code', $this->communeFilter))
                ->when($this->search !== '', fn ($query) => $query->whereRaw('lower(name) like ?', [$this->searchTerm()]))
                ->orderBy('commune_code')->orderByDesc('is_main')->orderBy('name')
                ->paginate(20),
            'communes' => collect($communes)->mapWithKeys(fn ($name, $code) => [$code => "{$name} ({$code})"])->all(),
            'venueOptions' => Venue::query()->orderBy('name')->pluck('name', 'id')->all(),
            'toReview' => PickupPoint::query()->where('needs_review', true)->count() + PickupPointStop::query()->where('needs_review', true)->count(),
            'stopsPoint' => $this->stopsPointId !== null ? PickupPoint::query()->with('stops')->find($this->stopsPointId) : null,
        ]);
    }
}
