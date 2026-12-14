<?php

namespace App\Livewire\Company;

use App\Enums\BusStatus;
use App\Enums\EventStatus;
use App\Enums\Permission;
use App\Enums\StaffRole;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\BoardingPoint;
use App\Models\Bus;
use App\Models\Event;
use App\Models\EventReserveBus;
use App\Models\EventTechTeam;
use App\Models\Mission;
use App\Models\Staff;
use App\Models\TechTeam;
use App\Services\Operations\DepartureScheduler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Espace compagnie · Départs : la compagnie crée chaque départ à la main, dans l'ordre événement, convoyeur,
 * chauffeur, bus, point de montée et heure (avec ou sans retour). Le convoyeur voit aussitôt ses missions dans
 * l'app pro. Choisir le convoyeur propose son bus habituel et le chauffeur de ce bus (réglés dans la flotte).
 */
class Departures extends Component
{
    use AuthorizesPermission;

    #[Url(as: 'evenement')]
    public ?int $eventId = null;

    public bool $showForm = false;

    public ?int $editingId = null;

    public string $conveyor_id = '';

    public string $driver_id = '';

    public string $bus_id = '';

    public string $boarding_point_id = '';

    public string $departure_at = '';

    public bool $with_return = true;

    public string $return_at = '';

    public ?int $reserveBusId = null;

    public string $waitingPlace = '';

    public ?int $techTeamId = null;

    public string $sector = '';

    protected function permission(): Permission
    {
        return Permission::FleetView;
    }

    protected function managePermission(): Permission
    {
        return Permission::FleetManage;
    }

    public function mount(): void
    {
        $this->eventId ??= $this->events()->first()?->id;
    }

    public function create(): void
    {
        $this->authorizeManage();
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $missionId): void
    {
        $this->authorizeManage();
        $mission = $this->missions()->findOrFail($missionId);
        $this->resetForm();
        $this->editingId = $mission->id;
        $this->conveyor_id = (string) $mission->conveyor_id;
        $this->driver_id = (string) $mission->driver_id;
        $this->bus_id = (string) $mission->bus_id;
        $this->boarding_point_id = (string) $mission->boarding_point_id;
        $this->departure_at = $mission->planned_departure_at->format('Y-m-d\TH:i');
        $this->with_return = false;
        $this->showForm = true;
    }

    /**
     * Choisir le convoyeur propose son bus habituel et le chauffeur habituel de ce bus.
     */
    public function updatedConveyorId(string $value): void
    {
        $bus = $value === '' ? null : Bus::query()->where('conveyor_id', (int) $value)->first();

        if ($bus !== null) {
            $this->bus_id = (string) $bus->id;
            $this->driver_id = $bus->driver_id !== null ? (string) $bus->driver_id : $this->driver_id;
        }
    }

    /**
     * Choisir le point de montée propose ses heures de départ aller et retour.
     */
    public function updatedBoardingPointId(string $value): void
    {
        $point = $value === '' ? null : BoardingPoint::query()->where('event_id', $this->eventId)->find((int) $value);

        if ($point !== null) {
            $this->departure_at = $point->departure_at->format('Y-m-d\TH:i');
            $this->return_at = $point->return_departure_at->format('Y-m-d\TH:i');
        }
    }

    public function save(DepartureScheduler $scheduler): void
    {
        $this->authorizeManage();
        $event = $this->events()->findOrFail($this->eventId);

        $this->validate([
            'conveyor_id' => ['required', Rule::exists('staff', 'id')->where('company_id', $event->company_id)->where('role', StaffRole::Conveyor->value)],
            'driver_id' => ['nullable', Rule::exists('staff', 'id')->where('company_id', $event->company_id)->where('role', StaffRole::Driver->value)],
            'bus_id' => ['required', Rule::exists('buses', 'id')->where('company_id', $event->company_id)],
            'boarding_point_id' => ['required', Rule::exists('boarding_points', 'id')->where('event_id', $event->id)],
            'departure_at' => ['required', 'date'],
            'return_at' => [Rule::requiredIf($this->editingId === null && $this->with_return), 'nullable', 'date', 'after:departure_at'],
        ], attributes: [
            'conveyor_id' => 'convoyeur', 'driver_id' => 'chauffeur', 'bus_id' => 'bus', 'boarding_point_id' => 'point de montée',
            'departure_at' => 'heure de départ', 'return_at' => 'heure du retour',
        ]);

        $driverId = $this->driver_id === '' ? null : (int) $this->driver_id;

        try {
            if ($this->editingId !== null) {
                $scheduler->update($this->missions()->findOrFail($this->editingId), (int) $this->bus_id, (int) $this->conveyor_id, $driverId, Carbon::parse($this->departure_at));
                $message = 'Départ modifié.';
            } else {
                $missions = $scheduler->schedule(
                    $event,
                    BoardingPoint::query()->where('event_id', $event->id)->findOrFail((int) $this->boarding_point_id),
                    (int) $this->bus_id,
                    (int) $this->conveyor_id,
                    $driverId,
                    Carbon::parse($this->departure_at),
                    $this->with_return ? Carbon::parse($this->return_at) : null,
                );
                $message = count($missions) > 1 ? 'Départ aller et retour créés.' : 'Départ créé.';
            }
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError(in_array($field, ['bus_id', 'conveyor_id', 'driver_id'], true) ? $field : 'departure_at', $messages[0]);
            }

            return;
        }

        $this->showForm = false;
        $conveyor = Staff::query()->find((int) $this->conveyor_id);
        $this->notify($message.($conveyor ? " {$conveyor->fullName()} le voit dans l'app pro." : ''));
        $this->resetForm();
    }

    public function delete(int $missionId, DepartureScheduler $scheduler): void
    {
        $this->authorizeManage();

        try {
            $scheduler->delete($this->missions()->findOrFail($missionId));
        } catch (ValidationException $exception) {
            $this->notify((string) collect($exception->errors())->flatten()->first(), 'danger');

            return;
        }

        $this->notify('Départ supprimé.');
    }

    public function addReserve(): void
    {
        $this->authorizeManage();
        $event = $this->events()->findOrFail($this->eventId);

        $this->validate([
            'reserveBusId' => ['required', Rule::exists('buses', 'id')->where('company_id', $event->company_id)],
            'waitingPlace' => ['required', 'string', 'max:120'],
        ], attributes: ['reserveBusId' => 'bus', 'waitingPlace' => 'position d\'attente']);

        if (Mission::query()->where('event_id', $event->id)->where('bus_id', $this->reserveBusId)->exists()) {
            $this->addError('reserveBusId', 'Ce bus est déjà sur un départ.');

            return;
        }

        EventReserveBus::query()->updateOrCreate(['event_id' => $event->id, 'bus_id' => $this->reserveBusId], ['waiting_place' => $this->waitingPlace]);
        $this->reset(['reserveBusId', 'waitingPlace']);
        $this->notify('Bus de réserve ajouté.');
    }

    public function removeReserve(int $reserveId): void
    {
        $this->authorizeManage();
        EventReserveBus::query()->where('event_id', $this->eventId)->findOrFail($reserveId)->delete();
        $this->notify('Bus retiré de la réserve.');
    }

    /**
     * Mobilise une équipe technique sur l'événement : elle recevra les alertes de panne.
     */
    public function addTechTeam(): void
    {
        $this->authorizeManage();
        $event = $this->events()->findOrFail($this->eventId);

        $this->validate([
            'techTeamId' => ['required', Rule::exists('tech_teams', 'id')->where('company_id', $event->company_id)],
            'sector' => ['required', 'string', 'max:120'],
        ], attributes: ['techTeamId' => 'équipe', 'sector' => 'secteur']);

        EventTechTeam::query()->updateOrCreate(['event_id' => $event->id, 'tech_team_id' => $this->techTeamId], ['sector' => $this->sector]);
        $this->reset(['techTeamId', 'sector']);
        $this->notify('Équipe mobilisée.');
    }

    public function removeTechTeam(int $assignmentId): void
    {
        $this->authorizeManage();
        EventTechTeam::query()->where('event_id', $this->eventId)->findOrFail($assignmentId)->delete();
        $this->notify('Équipe retirée de l\'événement.');
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'conveyor_id', 'driver_id', 'bus_id', 'boarding_point_id', 'departure_at', 'return_at']);
        $this->with_return = true;
        $this->resetValidation();
    }

    /**
     * Événements à préparer : acceptés ou en vente, jusqu'au lendemain de leur fin.
     *
     * @return Builder<Event>
     */
    private function events(): Builder
    {
        return Event::query()
            ->whereIn('status', [EventStatus::Accepted, EventStatus::OnSale])
            ->where('ends_at', '>', now()->subDay())
            ->orderBy('starts_at');
    }

    /**
     * @return Builder<Mission>
     */
    private function missions(): Builder
    {
        return Mission::query()->where('event_id', $this->eventId);
    }

    public function render(): View
    {
        $event = $this->eventId ? $this->events()->with(['venue', 'boardingPoints'])->find($this->eventId) : null;
        $missions = $event === null ? collect() : $this->missions()
            ->with(['boardingPoint', 'bus', 'driver', 'conveyor'])
            ->orderBy('planned_departure_at')->orderBy('direction')->orderBy('id')
            ->get();
        $reserves = $event?->reserveBuses()->with('bus')->get() ?? collect();
        $usedBusIds = $missions->pluck('bus_id')->filter()->merge($reserves->pluck('bus_id'));
        $staffName = fn (Staff $staff): string => $staff->fullName();

        return view('livewire.company.departures', [
            'event' => $event,
            'eventOptions' => $this->events()->get()->mapWithKeys(fn (Event $event) => [$event->id => $event->name.' · '.$event->starts_at->translatedFormat('j M Y')])->all(),
            'missions' => $missions,
            'conveyorOptions' => Staff::query()->where('role', StaffRole::Conveyor)->where('is_active', true)->orderBy('first_name')->get()->mapWithKeys(fn (Staff $staff) => [$staff->id => $staffName($staff)])->all(),
            'driverOptions' => Staff::query()->where('role', StaffRole::Driver)->where('is_active', true)->orderBy('first_name')->get()->mapWithKeys(fn (Staff $staff) => [$staff->id => $staffName($staff)])->all(),
            'busOptions' => Bus::query()->whereNotIn('status', [BusStatus::Broken, BusStatus::OutOfService])->orderByRaw('length(number), number')->get()
                ->mapWithKeys(fn (Bus $bus) => [$bus->id => "Bus {$bus->number} · {$bus->capacity} places · {$bus->category->label()}"])->all(),
            'pointOptions' => $event?->boardingPoints->whereNull('cancelled_at')->mapWithKeys(fn (BoardingPoint $point) => [$point->id => "{$point->commune} · {$point->place}"])->all() ?? [],
            'reserves' => $reserves,
            'reserveOptions' => Bus::query()->whereNotIn('id', $usedBusIds)->whereNotIn('status', [BusStatus::Broken, BusStatus::OutOfService])
                ->orderByRaw('length(number), number')->get()->mapWithKeys(fn (Bus $bus) => [$bus->id => "Bus {$bus->number} · {$bus->capacity} places"])->all(),
            'techAssignments' => $event?->techTeams()->with('techTeam.members')->get() ?? collect(),
            'teamOptions' => TechTeam::query()->orderBy('code')->get()->mapWithKeys(fn (TechTeam $team) => [$team->id => "Équipe {$team->code} · {$team->type->label()}"])->all(),
        ]);
    }
}
