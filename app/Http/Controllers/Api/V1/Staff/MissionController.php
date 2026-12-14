<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Enums\Direction;
use App\Enums\MissionStatus;
use App\Enums\MissionStep;
use App\Enums\PassStatus;
use App\Enums\PassType;
use App\Events\MissionUpdated;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\MissionResource;
use App\Jobs\SendMissionStepNotifications;
use App\Models\Mission;
use App\Models\Pass;
use App\Models\Scan;
use App\Models\Staff;
use App\Services\Operations\DelayMonitor;
use App\Services\Operations\ScanValidator;
use App\Services\Operations\TripTracker;
use App\Services\Sales\PassTokenService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

/**
 * App convoyeur : missions du jour, manifeste hors ligne, étapes de la mission, positions GPS (CV-01 à CV-05, CV-11 à CV-14).
 */
#[Group('Convoyeur', 'App convoyeur · missions du jour, manifeste hors ligne, contrôle des Pass, départ, positions, arrivée, panne.', weight: 6)]
class MissionController extends Controller
{
    /**
     * Missions du convoyeur : toutes par défaut, à venir, passées ou d'une journée.
     *
     * Sans paramètre : **toutes** les missions affectées au convoyeur, celles d'aujourd'hui et à venir d'abord (de la
     * plus proche à la plus lointaine), puis les passées (de la plus récente à la plus ancienne). `period=upcoming` :
     * seulement aujourd'hui et à venir ; `period=past` : seulement les jours passés. `date` (`AAAA-MM-JJ`) : missions
     * de ce jour (jusqu'à 6 h le lendemain).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'date' => ['nullable', 'date'],
            /** `all` (défaut), `upcoming` (aujourd'hui et à venir) ou `past` (jours passés). */
            'period' => ['nullable', 'in:all,upcoming,past'],
        ]);
        $today = now()->startOfDay();
        $day = $request->filled('date') ? Carbon::parse($request->string('date')->toString()) : null;
        $period = $request->string('period', 'all')->toString();

        $missions = Mission::query()
            ->with(['event.venue', 'boardingPoint.stops', 'bus.depot', 'driver'])
            ->where('conveyor_id', $this->staff($request)->id)
            ->when($day !== null, fn ($query) => $query->whereBetween('planned_departure_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()->addHours(6)]))
            ->when($day === null && $period === 'upcoming', fn ($query) => $query->where('planned_departure_at', '>=', $today))
            ->when($day === null && $period === 'past', fn ($query) => $query->where('planned_departure_at', '<', $today))
            ->orderBy('planned_departure_at')
            ->get();

        [$upcoming, $past] = $missions->partition(fn (Mission $mission): bool => $mission->planned_departure_at->gte($today));

        return MissionResource::collection($upcoming->concat($past->reverse())->values());
    }

    /**
     * Manifeste pour le contrôle hors ligne : Pass de l'événement pour l'offre du bus (avec la version du QR et
     * le secret de son code tournant), Pass attendus dans ce bus, Pass refusés (annulés, remboursés), clé publique
     * de vérification des QR et règles du QR tournant.
     */
    public function manifest(Request $request, Mission $mission, PassTokenService $tokens): JsonResponse
    {
        $this->ensureConveyor($request, $mission);
        $outbound = $mission->direction === Direction::Outbound;

        $passes = Pass::query()
            ->with('holder')
            ->where('event_id', $mission->event_id)
            ->where('offer', $mission->offer)
            ->whereIn('pass_type', $outbound ? [PassType::RoundTrip, PassType::Outbound] : [PassType::RoundTrip, PassType::Return])
            ->whereIn('status', [...PassStatus::sold(), PassStatus::Cancelled, PassStatus::Refunded])
            ->orderBy('id')
            ->get();

        $usedSegment = $outbound ? [PassStatus::OutboundUsed, PassStatus::Completed] : [PassStatus::ReturnUsed, PassStatus::Completed];

        $rows = $passes->map(fn (Pass $pass) => [
            'id' => $pass->id,
            'code' => $pass->code,
            'token_version' => $pass->token_version,
            'qr_secret_hex' => $pass->qr_secret,
            'pass_type' => $pass->pass_type->value,
            'boarding_point_id' => $pass->boarding_point_id,
            'passenger' => ScanValidator::passengerName($pass),
            'status' => $pass->status->value,
            'revoked' => in_array($pass->status, [PassStatus::Cancelled, PassStatus::Refunded], true),
            'segment_used' => in_array($pass->status, $usedSegment, true),
            // Attendu dans ce bus : même point de montée (tout bus du point et de l'offre accepte le Pass).
            'expected' => $pass->boarding_point_id === $mission->boarding_point_id,
            // Bus réellement pris à l'aller (null : pas encore monté).
            'outbound_mission_id' => $pass->outbound_mission_id,
        ])->values();

        return response()->json(['data' => [
            'mission' => new MissionResource($mission->load(['event.venue', 'boardingPoint.stops', 'bus.depot', 'driver'])),
            'public_key' => $tokens->publicKeyBase64(),
            // QR tournant : TOTP (RFC 6238) du secret du Pass, accepté à `tolerance_periods` périodes près.
            'qr' => [
                'algorithm' => 'SHA1',
                'digits' => (int) config('eventtrans.qr.digits'),
                'period' => PassTokenService::period(),
                'tolerance_periods' => (int) config('eventtrans.qr.tolerance_periods'),
                'rotation_required' => (bool) config('eventtrans.qr.rotation_required'),
            ],
            'generated_at' => now()->toIso8601String(),
            'version' => sha1((string) json_encode($rows)),
            'passes' => $rows,
        ]]);
    }

    /**
     * Liste d'embarquement : passagers embarqués et attendus (CV-12, CV-13).
     */
    public function boarding(Request $request, Mission $mission): JsonResponse
    {
        $this->ensureConveyor($request, $mission);

        $boarded = Scan::query()->with('pass.holder')->where('mission_id', $mission->id)
            ->whereIn('result', ['vert', 'orange'])->where('conflict', false)->orderBy('scanned_at')->get();
        $boardedIds = $boarded->pluck('pass_id')->filter()->all();

        // Attendus à l'aller : Pass du point de montée et de l'offre pas encore montés (dans aucun bus).
        $expected = $mission->direction === Direction::Outbound
            ? Pass::query()->with('holder')
                ->where('event_id', $mission->event_id)->where('boarding_point_id', $mission->boarding_point_id)->where('offer', $mission->offer)
                ->whereIn('pass_type', [PassType::RoundTrip, PassType::Outbound])
                ->whereIn('status', [PassStatus::Valid, PassStatus::ReturnUsed])
                ->whereNull('outbound_mission_id')->whereNotIn('id', $boardedIds)->get()
            : collect();

        return response()->json(['data' => [
            'capacity' => $mission->capacity(),
            'on_board' => $boarded->count(),
            'boarded' => $boarded->map(fn (Scan $scan) => [
                'passenger' => $scan->pass ? ScanValidator::passengerName($scan->pass) : null,
                'offer' => $scan->pass?->offer->value,
                'scanned_at' => $scan->scanned_at->toIso8601String(),
                'result' => $scan->result->value,
            ])->values(),
            'expected' => $expected->map(fn (Pass $pass) => [
                'passenger' => ScanValidator::passengerName($pass),
                'offer' => $pass->offer->value,
                'code' => $pass->code,
            ])->values(),
        ]]);
    }

    /**
     * Étape 0 · Le bus quitte le dépôt, en route vers le point d'embarquement (ou la zone de reprise au retour).
     *
     * Les passagers concernés sont prévenus avec l'heure d'arrivée estimée au point. Le GPS doit être envoyé dès
     * cette étape (`POST /missions/{mission}/positions`).
     */
    public function leaveDepot(Request $request, Mission $mission): MissionResource
    {
        return $this->transition($request, $mission, [MissionStatus::Planned], MissionStatus::Approaching, ['left_depot_at' => now()], MissionStep::LeftDepot);
    }

    /**
     * Étape 1 · Le bus est au point d'embarquement (ou à la zone de reprise) : l'embarquement commence.
     *
     * Les passagers concernés sont prévenus (notification et SMS). Le premier scan d'un Pass vaut aussi cette étape.
     */
    public function atStop(Request $request, Mission $mission): MissionResource
    {
        return $this->transition($request, $mission, [MissionStatus::Planned, MissionStatus::Approaching], MissionStatus::Boarding, ['at_stop_at' => now()], MissionStep::AtStop);
    }

    /**
     * Passer à l'embarquement (ancien nom de l'étape 1, conservé : préférer `POST /missions/{mission}/at-stop`).
     */
    public function boardingStarted(Request $request, Mission $mission): MissionResource
    {
        return $this->atStop($request, $mission);
    }

    /**
     * Étape 2 · Confirmer le départ du bus (CV-14) : heure réelle enregistrée pour la ponctualité, mission « En route ».
     *
     * Les passagers à bord reçoivent l'heure d'arrivée estimée ; ceux restés à quai sont prévenus (« bus parti sans vous »).
     */
    public function depart(Request $request, Mission $mission, DelayMonitor $delays): MissionResource
    {
        $resource = $this->transition($request, $mission, [MissionStatus::Planned, MissionStatus::Approaching, MissionStatus::Boarding], MissionStatus::OnRoute, ['actual_departure_at' => now()], MissionStep::Departed);
        $delays->check($mission);

        return $resource;
    }

    /**
     * Étape 3 · Confirmer l'arrivée (si la détection GPS n'a pas suffi). Les passagers à bord sont prévenus.
     */
    public function arrive(Request $request, Mission $mission): MissionResource
    {
        return $this->transition($request, $mission, [MissionStatus::OnRoute], MissionStatus::Arrived, ['arrived_at' => now()], MissionStep::Arrived);
    }

    /**
     * Envoyer des positions GPS par lot (toutes les 15 s pendant le trajet, mises en file hors connexion).
     */
    public function positions(Request $request, Mission $mission, TripTracker $tracker): JsonResponse
    {
        $this->ensureConveyor($request, $mission);

        $validated = $request->validate([
            'positions' => ['required', 'array', 'min:1', 'max:500'],
            'positions.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'positions.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'positions.*.recorded_at' => ['required', 'date'],
            'positions.*.accuracy_m' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'positions.*.speed_kmh' => ['nullable', 'numeric', 'min:0', 'max:200'],
        ]);

        $stored = $tracker->record($mission, $validated['positions']);

        return response()->json(['data' => ['stored' => $stored, 'status' => $mission->fresh()?->status->value]]);
    }

    /**
     * @param  list<MissionStatus>  $from
     * @param  array<string, mixed>  $extra
     */
    private function transition(Request $request, Mission $mission, array $from, MissionStatus $to, array $extra = [], ?MissionStep $step = null): MissionResource
    {
        $this->ensureConveyor($request, $mission);

        if (! in_array($mission->status, $from, true)) {
            throw new ApiException("Action impossible : la mission est « {$mission->status->label()} ».", 'MISSION_STATUS_INVALID', 409);
        }

        $mission->update(['status' => $to] + $extra);
        MissionUpdated::dispatch($mission);

        if ($step !== null) {
            SendMissionStepNotifications::dispatch($mission->id, $step);
        }

        return new MissionResource($mission->load(['event.venue', 'boardingPoint.stops', 'bus.depot', 'driver']));
    }

    private function staff(Request $request): Staff
    {
        $staff = $request->user('sanctum');
        abort_unless($staff instanceof Staff, 403);

        return $staff;
    }

    private function ensureConveyor(Request $request, Mission $mission): void
    {
        if ($mission->conveyor_id !== $this->staff($request)->id) {
            throw new ApiException('Cette mission ne vous est pas affectée.', 'MISSION_NOT_ASSIGNED', 403);
        }
    }
}
