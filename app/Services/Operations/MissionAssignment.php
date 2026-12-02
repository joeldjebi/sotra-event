<?php

namespace App\Services\Operations;

use App\Enums\BusStatus;
use App\Enums\DeviceStatus;
use App\Enums\Direction;
use App\Enums\StaffRole;
use App\Models\Bus;
use App\Models\Device;
use App\Models\Event;
use App\Models\Mission;
use App\Models\MissionAssignmentChange;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Affectation d'un bus, d'un chauffeur, d'un convoyeur et d'un terminal à une mission.
 *
 * Contrôles : ressources de la même compagnie, bon rôle, bus utilisable et assez grand pour les passagers
 * affectés, et pas de double affectation sur deux missions simultanées (même événement, même sens). Un bus, un
 * convoyeur : l'affectation peut changer au cours de la journée, chaque changement est historisé
 * (mission_assignment_changes : avant, après, par qui, quand).
 *
 * L'équipage habituel du bus (chauffeur et convoyeur, réglés dans la flotte) suit le bus : choisir le bus suffit.
 */
class MissionAssignment
{
    /**
     * @param  array{bus_id?: int|null, driver_id?: int|null, conveyor_id?: int|null, device_id?: int|null}  $assignment
     */
    public function assign(Mission $mission, array $assignment): Mission
    {
        $errors = [];

        if (($assignment['bus_id'] ?? null) !== null) {
            $assignment += $this->usualCrew($mission, (int) $assignment['bus_id']);
        }

        if (array_key_exists('bus_id', $assignment) && $assignment['bus_id'] !== null) {
            $bus = Bus::query()->withoutGlobalScopes()->where('company_id', $mission->company_id)->find($assignment['bus_id']);

            if ($bus === null) {
                $errors['bus_id'] = 'Bus inconnu pour cette compagnie.';
            } elseif (in_array($bus->status, [BusStatus::Broken, BusStatus::OutOfService], true)) {
                $errors['bus_id'] = "Le bus {$bus->number} est {$bus->status->label()}.";
            } elseif ($bus->capacity < $mission->outboundPasses()->count()) {
                $errors['bus_id'] = "Le bus {$bus->number} ({$bus->capacity} places) est trop petit pour les passagers affectés.";
            } elseif ($this->taken($mission, 'bus_id', $bus->id)) {
                $errors['bus_id'] = "Le bus {$bus->number} est déjà affecté à une autre mission {$mission->direction->label()}.";
            }
        }

        foreach (['driver_id' => StaffRole::Driver, 'conveyor_id' => StaffRole::Conveyor] as $field => $role) {
            if (! array_key_exists($field, $assignment) || $assignment[$field] === null) {
                continue;
            }

            $staff = Staff::query()->withoutGlobalScopes()->where('company_id', $mission->company_id)->find($assignment[$field]);

            if ($staff === null || $staff->role !== $role || ! $staff->is_active) {
                $errors[$field] = "Choisissez un {$role->label()} actif de la compagnie.";
            } elseif ($this->taken($mission, $field, $staff->id)) {
                $errors[$field] = "{$staff->fullName()} est déjà affecté à une autre mission {$mission->direction->label()}.";
            }
        }

        if (array_key_exists('device_id', $assignment) && $assignment['device_id'] !== null) {
            $device = Device::query()->withoutGlobalScopes()->where('company_id', $mission->company_id)->find($assignment['device_id']);

            if ($device === null || $device->status === DeviceStatus::Blocked) {
                $errors['device_id'] = 'Terminal inconnu ou bloqué.';
            } elseif ($this->taken($mission, 'device_id', $device->id)) {
                $errors['device_id'] = "{$device->label} est déjà utilisé sur une autre mission {$mission->direction->label()}.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $changes = array_intersect_key($assignment, array_flip(['bus_id', 'driver_id', 'conveyor_id', 'device_id']));
        $previous = $mission->only(array_keys($changes));

        DB::transaction(function () use ($mission, $changes, $previous): void {
            $mission->update($changes);

            foreach ($changes as $field => $newId) {
                if ($previous[$field] === $newId) {
                    continue;
                }

                MissionAssignmentChange::query()->create([
                    'mission_id' => $mission->id,
                    'field' => $field,
                    'previous_id' => $previous[$field],
                    'new_id' => $newId,
                    'previous_label' => $this->label($field, $previous[$field]),
                    'new_label' => $this->label($field, $newId),
                    'user_id' => auth('web')->id(),
                    'created_at' => now(),
                ]);
            }
        });

        return $mission;
    }

    /**
     * Affecte automatiquement un bus libre à chaque mission sans bus d'un événement, pour un sens : bus en service
     * de la gamme de l'offre, assez grand pour les places prévues (le plus petit qui convient, sinon le plus grand
     * pour les passagers déjà affectés), en préférant les bus dont le convoyeur habituel est libre.
     * L'équipage habituel suit le bus. Renvoie le nombre de missions affectées.
     */
    public function autoAssign(Event $event, Direction $direction): int
    {
        $missions = Mission::query()->withoutGlobalScopes()->withCount('outboundPasses')
            ->where('event_id', $event->id)->where('direction', $direction)->whereNull('bus_id')
            ->orderBy('boarding_point_id')->orderBy('offer')->orderBy('sequence')->get();

        if ($missions->isEmpty()) {
            return 0;
        }

        $busy = Mission::query()->withoutGlobalScopes()->where('event_id', $event->id)->where('direction', $direction);
        $usedBuses = (clone $busy)->whereNotNull('bus_id')->pluck('bus_id')->merge($event->reserveBuses()->pluck('bus_id'))->all();
        $usedConveyors = (clone $busy)->whereNotNull('conveyor_id')->pluck('conveyor_id')->all();

        $buses = Bus::query()->withoutGlobalScopes()->where('company_id', $event->company_id)
            ->whereNotIn('status', [BusStatus::Broken, BusStatus::OutOfService])
            ->whereNotIn('id', $usedBuses)
            ->orderBy('capacity')->orderByRaw('length(number), number')
            ->get();

        $assigned = 0;

        foreach ($missions as $mission) {
            $candidates = $buses->filter(fn (Bus $bus): bool => $bus->category->value === $mission->offer->value && $bus->capacity >= $mission->outbound_passes_count);
            $crewFree = $candidates->filter(fn (Bus $bus): bool => $bus->conveyor_id !== null && ! in_array($bus->conveyor_id, $usedConveyors, true));
            $pool = $crewFree->isNotEmpty() ? $crewFree : $candidates;
            $bus = $pool->first(fn (Bus $bus): bool => $bus->capacity >= $mission->seats) ?? $pool->sortByDesc('capacity')->first();

            if ($bus === null) {
                continue;
            }

            try {
                $this->assign($mission, ['bus_id' => $bus->id]);
            } catch (ValidationException) {
                continue;
            }

            $buses = $buses->reject(fn (Bus $candidate): bool => $candidate->id === $bus->id);
            $usedConveyors[] = $mission->conveyor_id;
            $assigned++;
        }

        return $assigned;
    }

    /**
     * Chauffeur et convoyeur habituels du bus, s'ils ne sont pas déjà sur une autre mission du même sens.
     *
     * @return array{driver_id?: int, conveyor_id?: int}
     */
    private function usualCrew(Mission $mission, int $busId): array
    {
        $bus = Bus::query()->withoutGlobalScopes()->where('company_id', $mission->company_id)->find($busId);
        $crew = [];

        foreach (['driver_id', 'conveyor_id'] as $field) {
            $staffId = $bus?->{$field};

            if ($staffId !== null && ! $this->taken($mission, $field, $staffId)) {
                $crew[$field] = $staffId;
            }
        }

        return $crew;
    }

    /**
     * Libellé figé pour l'historique : « Bus 40 · AB-123-CD », « Konan Yao · 07… », « PDA-3 ».
     */
    private function label(string $field, ?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return match ($field) {
            'bus_id' => ($bus = Bus::query()->withoutGlobalScopes()->find($id)) ? trim("Bus {$bus->number} · {$bus->plate}", ' ·') : null,
            'device_id' => Device::query()->withoutGlobalScopes()->find($id)?->label,
            default => ($staff = Staff::query()->withoutGlobalScopes()->find($id)) ? "{$staff->fullName()} · {$staff->phone}" : null,
        };
    }

    private function taken(Mission $mission, string $field, int $id): bool
    {
        return Mission::query()->withoutGlobalScopes()
            ->where('event_id', $mission->event_id)
            ->where('direction', $mission->direction)
            ->whereKeyNot($mission->id)
            ->where($field, $id)
            ->exists();
    }
}
