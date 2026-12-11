<?php

namespace App\Livewire\Company;

use App\Enums\Direction;
use App\Enums\EventStatus;
use App\Enums\Permission;
use App\Enums\StaffRole;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\Bus;
use App\Models\Event;
use App\Models\Mission;
use App\Models\Staff;
use App\Services\Operations\MissionAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Espace compagnie · Affecter les convoyeurs : une ligne par convoyeur, avec son départ aller et son départ retour
 * pour l'événement choisi. Choisir un départ y place le convoyeur (et le retire de son départ précédent du même
 * sens) ; si le départ avait déjà un convoyeur, celui-ci redevient libre. Chaque changement est historisé et le
 * convoyeur voit aussitôt sa mission dans l'app pro.
 */
class ConveyorAssignments extends Component
{
    use AuthorizesPermission;

    #[Url(as: 'evenement')]
    public ?int $eventId = null;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** Afficher seulement les convoyeurs sans départ (dans au moins un sens). */
    #[Url(as: 'libres', except: false)]
    public bool $freeOnly = false;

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
     * Place un convoyeur sur un départ (ou le retire de son départ si $missionId est vide), pour un sens.
     */
    public function assign(int $conveyorId, string $direction, ?string $missionId, MissionAssignment $assignment): void
    {
        $this->authorizeManage();
        $direction = Direction::from($direction);
        $event = $this->events()->findOrFail($this->eventId);
        $conveyor = Staff::query()->where('role', StaffRole::Conveyor)->where('is_active', true)->findOrFail($conveyorId);
        $target = $missionId === null || $missionId === '' ? null
            : Mission::query()->where('event_id', $event->id)->where('direction', $direction)->findOrFail((int) $missionId);

        $current = Mission::query()->where('event_id', $event->id)->where('direction', $direction)->where('conveyor_id', $conveyor->id)->first();

        if ($current !== null && $target !== null && $current->is($target)) {
            return;
        }

        $replaced = $target?->conveyor_id !== null ? Staff::query()->find($target->conveyor_id) : null;

        try {
            DB::transaction(function () use ($assignment, $current, $target, $conveyor): void {
                if ($current !== null) {
                    $assignment->assign($current, ['conveyor_id' => null]);
                }

                if ($target !== null) {
                    $assignment->assign($target, ['conveyor_id' => $conveyor->id]);
                }
            });
        } catch (ValidationException $exception) {
            $this->notify((string) collect($exception->errors())->flatten()->first(), 'danger');

            return;
        }

        $this->notify(match (true) {
            $target === null => "{$conveyor->fullName()} n'a plus de départ {$direction->label()}.",
            $replaced !== null => "{$conveyor->fullName()} est sur ce départ {$direction->label()} ; {$replaced->fullName()} est libre.",
            default => "{$conveyor->fullName()} est affecté au départ {$direction->label()} de {$target->planned_departure_at->format('H\hi')}.",
        });
    }

    /**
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
     * Libellé d'un départ dans les listes : « 17h30 · Yopougon · Gare Siporex · Standard n° 1 · Bus 40 ».
     */
    private function missionLabel(Mission $mission): string
    {
        return implode(' · ', [
            $mission->planned_departure_at->format('H\hi'),
            $mission->boardingPoint->commune.' · '.$mission->boardingPoint->place,
            $mission->offer->label().' n° '.$mission->sequence,
            $mission->bus ? 'Bus '.$mission->bus->number : 'bus à choisir',
        ]);
    }

    public function render(): View
    {
        $event = $this->eventId ? $this->events()->with('venue')->find($this->eventId) : null;

        $missions = $event === null ? collect() : Mission::query()
            ->with(['boardingPoint', 'bus', 'conveyor'])
            ->where('event_id', $event->id)
            ->orderBy('planned_departure_at')->orderBy('boarding_point_id')->orderBy('offer')->orderBy('sequence')
            ->get();

        /** @var array<string, Collection<int, Mission>> $byDirection */
        $byDirection = [
            Direction::Outbound->value => $missions->where('direction', Direction::Outbound)->values(),
            Direction::Return->value => $missions->where('direction', Direction::Return)->values(),
        ];

        $term = mb_strtolower(trim($this->search));
        $conveyors = Staff::query()->where('role', StaffRole::Conveyor)->where('is_active', true)->orderBy('last_name')->orderBy('first_name')->get()
            ->filter(fn (Staff $staff): bool => $term === '' || str_contains(mb_strtolower($staff->fullName().' '.$staff->phone), $term));

        $rows = $conveyors->map(function (Staff $staff) use ($byDirection): array {
            $outbound = $byDirection[Direction::Outbound->value]->firstWhere('conveyor_id', $staff->id);
            $return = $byDirection[Direction::Return->value]->firstWhere('conveyor_id', $staff->id);

            return ['staff' => $staff, 'outbound' => $outbound, 'return' => $return];
        })
            ->filter(fn (array $row): bool => ! $this->freeOnly || $row['outbound'] === null || $row['return'] === null)
            ->values();

        $usualBuses = Bus::query()->whereNotNull('conveyor_id')->pluck('number', 'conveyor_id');

        return view('livewire.company.conveyor-assignments', [
            'event' => $event,
            'eventOptions' => $this->events()->pluck('name', 'id')->all(),
            'rows' => $rows,
            'usualBuses' => $usualBuses,
            'options' => collect($byDirection)->map(fn (Collection $list) => $list->mapWithKeys(fn (Mission $mission) => [$mission->id => [
                'label' => $this->missionLabel($mission),
                'conveyor' => $mission->conveyor?->fullName(),
                'conveyor_id' => $mission->conveyor_id,
            ]])->all())->all(),
            'summary' => [
                'outbound_total' => $byDirection[Direction::Outbound->value]->count(),
                'outbound_missing' => $byDirection[Direction::Outbound->value]->whereNull('conveyor_id')->count(),
                'return_total' => $byDirection[Direction::Return->value]->count(),
                'return_missing' => $byDirection[Direction::Return->value]->whereNull('conveyor_id')->count(),
                'conveyors' => Staff::query()->where('role', StaffRole::Conveyor)->where('is_active', true)->count(),
                'free' => Staff::query()->where('role', StaffRole::Conveyor)->where('is_active', true)->whereNotIn('id', $missions->pluck('conveyor_id')->filter())->count(),
            ],
            'unstaffed' => collect($byDirection)->map(fn (Collection $list) => $list->whereNull('conveyor_id')->map(fn (Mission $mission): string => $this->missionLabel($mission))->values()->all())->all(),
        ]);
    }
}
