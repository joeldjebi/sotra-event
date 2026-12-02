<?php

namespace App\Livewire\Company;

use App\Enums\BusStatus;
use App\Enums\DeviceStatus;
use App\Enums\Direction;
use App\Enums\EventStatus;
use App\Enums\Permission;
use App\Enums\StaffRole;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\Bus;
use App\Models\Device;
use App\Models\Event;
use App\Models\EventReserveBus;
use App\Models\EventTechTeam;
use App\Models\Mission;
use App\Models\Staff;
use App\Models\TechTeam;
use App\Services\Operations\MissionAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Espace compagnie · Exploitation · Plan de transport et affectations, tout au même endroit pour un événement :
 * 1. capacité et 2. départs (composant TransportPlan intégré), 3. bus, convoyeur, chauffeur et terminal par
 * départ, bus de réserve et équipes techniques (§ 2 CDC, profil Exploitation).
 */
class Assignments extends Component
{
    use AuthorizesPermission;

    #[Url(as: 'evenement')]
    public ?int $eventId = null;

    /** Onglet : `aller`, `retour` (départs de ce sens) ou `reserve` (bus de réserve et équipes techniques). */
    #[Url(as: 'sens')]
    public string $direction = 'aller';

    /** Afficher seulement les missions à compléter. */
    #[Url(as: 'a-completer')]
    public bool $incompleteOnly = false;

    public ?int $reserveBusId = null;

    public string $waitingPlace = '';

    public ?int $techTeamId = null;

    public string $sector = '';

    /** Historique des affectations ouvert pour cette mission. */
    public ?int $historyMissionId = null;

    public bool $showHistory = false;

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

    /**
     * Enregistre immédiatement une affectation (bus, chauffeur, convoyeur ou terminal).
     */
    public function assign(int $missionId, string $field, ?string $value, MissionAssignment $assignment): void
    {
        $this->authorizeManage();
        abort_unless(in_array($field, ['bus_id', 'driver_id', 'conveyor_id', 'device_id'], true), 400);
        $mission = Mission::query()->where('event_id', $this->eventId)->findOrFail($missionId);

        try {
            $assignment->assign($mission, [$field => $value === null || $value === '' ? null : (int) $value]);
            $this->notify('Affectation enregistrée.');
        } catch (ValidationException $exception) {
            $this->notify((string) collect($exception->errors())->flatten()->first(), 'danger');
            $this->addError("mission.{$missionId}.{$field}", (string) collect($exception->errors())->flatten()->first());
        }
    }

    /**
     * Départs générés ou capacité modifiée dans le plan intégré : la liste des départs se redessine.
     */
    #[On('transport-plan-updated')]
    public function planUpdated(): void {}

    /**
     * Affecte un bus libre (avec son équipage habituel) à chaque départ sans bus du sens affiché.
     */
    public function autoAssign(MissionAssignment $assignment): void
    {
        $this->authorizeManage();
        $event = $this->events()->findOrFail($this->eventId);
        $direction = Direction::tryFrom($this->direction) ?? Direction::Outbound;
        $assigned = $assignment->autoAssign($event, $direction);
        $left = Mission::query()->where('event_id', $event->id)->where('direction', $direction)->whereNull('bus_id')->count();

        $this->notify(match (true) {
            $assigned === 0 && $left > 0 => 'Aucun bus libre de la bonne gamme et assez grand : ajoutez des bus dans Flotte ou libérez-en.',
            $left > 0 => "{$assigned} départ(s) affecté(s). Il reste {$left} départ(s) sans bus : pas assez de bus libres de la bonne gamme.",
            default => "{$assigned} départ(s) affecté(s), avec l'équipage habituel de chaque bus.",
        }, $assigned === 0 && $left > 0 ? 'danger' : 'success');
    }

    /**
     * Historique d'une mission : chaque changement de bus, chauffeur, convoyeur ou terminal, par qui et quand.
     */
    public function history(int $missionId): void
    {
        $this->historyMissionId = Mission::query()->where('event_id', $this->eventId)->findOrFail($missionId)->id;
        $this->showHistory = true;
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
            $this->addError('reserveBusId', 'Ce bus est déjà affecté à une mission.');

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
     * Mobilise une équipe technique sur l'événement : elle recevra les alertes de panne (ST-01).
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

    /**
     * Événements à préparer : dès la proposition (capacité), jusqu'au lendemain de l'événement.
     *
     * @return Builder<Event>
     */
    private function events()
    {
        return Event::query()
            ->whereIn('status', [EventStatus::Proposed, EventStatus::Negotiating, EventStatus::Accepted, EventStatus::OnSale])
            ->where('ends_at', '>', now()->subDay())
            ->orderBy('starts_at');
    }

    public function render(): View
    {
        $event = $this->eventId ? $this->events()->with('venue')->find($this->eventId) : null;
        $direction = Direction::tryFrom($this->direction) ?? Direction::Outbound;

        $missions = $event === null ? collect() : Mission::query()
            ->with(['boardingPoint', 'bus', 'driver', 'conveyor', 'device'])
            ->withCount(['outboundPasses', 'assignmentChanges'])
            ->where('event_id', $event->id)
            ->where('direction', $direction)
            ->orderBy('boarding_point_id')
            ->orderBy('offer')
            ->orderBy('sequence')
            ->get();

        $reserves = $event?->reserveBuses()->with('bus')->get() ?? collect();
        $usedBusIds = $event ? Mission::query()->where('event_id', $event->id)->whereNotNull('bus_id')->pluck('bus_id')->merge($reserves->pluck('bus_id')) : collect();

        $buses = Bus::query()->with(['conveyor', 'driver'])->whereNotIn('status', [BusStatus::Broken, BusStatus::OutOfService])->orderByRaw('length(number), number')->get();
        $drivers = Staff::query()->where('role', StaffRole::Driver)->where('is_active', true)->orderBy('last_name')->get();
        $conveyors = Staff::query()->where('role', StaffRole::Conveyor)->where('is_active', true)->orderBy('last_name')->get();
        $devices = Device::query()->where('status', DeviceStatus::Active)->orderBy('label')->get();

        $allMissions = $event === null ? collect() : Mission::query()->where('event_id', $event->id)->get(['id', 'direction', 'bus_id', 'conveyor_id']);
        $progress = [];

        foreach (Direction::cases() as $case) {
            $ofDirection = $allMissions->filter(fn (Mission $mission) => $mission->direction === $case);
            $progress[$case->value] = [
                'label' => $case->label(),
                'ready' => $ofDirection->filter(fn (Mission $mission) => $mission->isFullyStaffed())->count(),
                'total' => $ofDirection->count(),
            ];
        }

        return view('livewire.company.assignments', [
            'event' => $event,
            'tab' => in_array($this->direction, ['aller', 'retour', 'reserve'], true) ? $this->direction : 'aller',
            'progress' => $progress,
            'directionLabel' => $direction->label(),
            'eventOptions' => $this->events()->pluck('name', 'id')->all(),
            'missionsByPoint' => $missions
                ->when($this->incompleteOnly, fn ($missions) => $missions->reject(fn (Mission $mission) => $mission->isFullyStaffed()))
                ->groupBy(fn (Mission $mission) => $direction === Direction::Outbound
                    ? $mission->boardingPoint->commune.' · '.$mission->boardingPoint->place.' → '.$event?->venue->name
                    : $event?->venue->name.' → '.$mission->boardingPoint->commune.' · '.$mission->boardingPoint->place),
            'staffed' => $missions->filter(fn (Mission $mission) => $mission->isFullyStaffed())->count(),
            'total' => $missions->count(),
            'withoutBus' => $missions->whereNull('bus_id')->count(),
            'busesWithCrew' => $buses->whereNotNull('conveyor_id')->count(),
            'buses' => $buses,
            'drivers' => $drivers,
            'conveyors' => $conveyors,
            'devices' => $devices,
            'takenBy' => $this->takenBy($missions),
            'reserves' => $reserves,
            'historyMission' => $this->historyMissionId !== null
                ? Mission::query()->with(['boardingPoint', 'assignmentChanges' => fn ($query) => $query->with('user')->latest('created_at')->latest('id')])->find($this->historyMissionId)
                : null,
            'techAssignments' => $event?->techTeams()->with('techTeam.members')->get() ?? collect(),
            'teamOptions' => TechTeam::query()->orderBy('code')->get()->mapWithKeys(fn (TechTeam $team) => [$team->id => "Équipe {$team->code} · {$team->type->label()}"])->all(),
            'reserveOptions' => Bus::query()->whereNotIn('id', $usedBusIds)->whereNotIn('status', [BusStatus::Broken, BusStatus::OutOfService])
                ->orderByRaw('length(number), number')->get()->mapWithKeys(fn (Bus $bus) => [$bus->id => "Bus {$bus->number} · {$bus->capacity} places"])->all(),
        ]);
    }

    /**
     * Pour chaque champ, qui occupe déjà chaque bus, membre d'équipage ou terminal dans ce sens (un seul par mission).
     *
     * @param  Collection<int, Mission>  $missions
     * @return array<string, array<int, array{mission: int, label: string}>>
     */
    private function takenBy(Collection $missions): array
    {
        $taken = [];

        foreach (['bus_id', 'driver_id', 'conveyor_id', 'device_id'] as $field) {
            foreach ($missions as $mission) {
                if ($mission->{$field} !== null) {
                    $taken[$field][$mission->{$field}] = ['mission' => $mission->id, 'label' => $mission->boardingPoint->commune.' · '.$mission->offer->label().' n° '.$mission->sequence];
                }
            }
        }

        return $taken;
    }
}
