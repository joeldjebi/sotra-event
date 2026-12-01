<?php

namespace App\Services\Operations;

use App\Contracts\PushSender;
use App\Contracts\SmsSender;
use App\Enums\Direction;
use App\Enums\DropZoneUsage;
use App\Enums\MissionStep;
use App\Enums\PassStatus;
use App\Enums\PassType;
use App\Models\Customer;
use App\Models\Mission;
use App\Models\Pass;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prévient les passagers de chaque étape signalée par le convoyeur, avec l'heure d'arrivée estimée.
 *
 * Ciblage par Pass : seuls les Pass de ce bus (ou, s'ils n'ont pas encore de bus, ceux du même point, de la même
 * offre) dont le trajet de ce sens a été acheté et n'est pas annulé. Avant le départ : ceux qui ne sont pas encore
 * montés ; au départ : ceux à bord, et ceux restés à quai (« bus parti sans vous ») ; à l'arrivée : ceux à bord.
 *
 * Destinataires : le détenteur (notification ; SMS aussi pour « bus au point » et « parti sans vous »), la
 * personne avec qui il partage le Pass et l'acheteur d'un Pass offert (notification). Une seule notification
 * par personne et par étape (mission_notifications), même avec plusieurs Pass ou un double appui.
 */
class MissionStepNotifier
{
    public function __construct(
        private readonly PushSender $push,
        private readonly SmsSender $sms,
        private readonly TripTracker $tracker,
    ) {}

    /**
     * @return int personnes prévenues
     */
    public function notify(Mission $mission, MissionStep $step): int
    {
        $mission->loadMissing(['event.venue', 'event.dropZones', 'boardingPoint', 'bus']);

        if ($step === MissionStep::Departed) {
            return $this->send($mission, MissionStep::Departed, $this->passes($mission, aboard: true))
                + $this->send($mission, MissionStep::Missed, $this->passes($mission, aboard: false));
        }

        return $this->send($mission, $step, $this->passes($mission, aboard: $step === MissionStep::Arrived));
    }

    /**
     * @param  Collection<int, Pass>  $passes
     */
    private function send(Mission $mission, MissionStep $step, Collection $passes): int
    {
        $message = $this->message($mission, $step);
        $smsToHolder = in_array($step, [MissionStep::AtStop, MissionStep::Missed], true);
        $notified = 0;

        foreach ($this->recipients($passes) as ['customer' => $customer, 'codes' => $codes, 'holder' => $isHolder]) {
            $inserted = DB::table('mission_notifications')->insertOrIgnore([
                'mission_id' => $mission->id,
                'step' => $step->value,
                'customer_id' => $customer->id,
                'created_at' => now(),
            ]);

            if ($inserted === 0) {
                continue;
            }

            $this->push->send($customer, $step->label($mission->direction), $message['body'], [
                'type' => 'trip_step',
                'step' => $step->value,
                'direction' => $mission->direction->value,
                'mission_id' => $mission->id,
                'codes' => $codes,
                'eta' => $message['eta']?->toIso8601String(),
            ]);

            if ($smsToHolder && $isHolder) {
                $this->sms->send(PhoneNumber::parse($customer->phone), 'ACCES TRANS : '.$message['body']);
            }

            $notified++;
        }

        return $notified;
    }

    /**
     * Pass concernés par ce bus et ce sens.
     *
     * @return Collection<int, Pass>
     */
    private function passes(Mission $mission, bool $aboard): Collection
    {
        $outbound = $mission->direction === Direction::Outbound;
        $column = $outbound ? 'outbound_mission_id' : 'return_mission_id';
        $used = $outbound ? [PassStatus::OutboundUsed, PassStatus::Completed] : [PassStatus::ReturnUsed, PassStatus::Completed];
        $notUsed = $outbound ? [PassStatus::Valid, PassStatus::ReturnUsed] : [PassStatus::Valid, PassStatus::OutboundUsed];

        $query = Pass::query()->withoutGlobalScopes()
            ->with(['holder', 'sharedWith', 'order.customer'])
            ->where('event_id', $mission->event_id)
            ->whereIn('pass_type', $outbound ? [PassType::RoundTrip, PassType::Outbound] : [PassType::RoundTrip, PassType::Return]);

        if ($aboard) {
            // À bord : montés dans ce bus pour ce sens.
            return $query->where($column, $mission->id)->whereIn('status', $used)->get();
        }

        return $query
            ->where(fn ($query) => $query->where($column, $mission->id)->orWhere(fn ($query) => $query
                ->whereNull($column)->where('boarding_point_id', $mission->boarding_point_id)->where('offer', $mission->offer)))
            ->whereIn('status', $notUsed)
            ->get();
    }

    /**
     * Personnes à prévenir, une fois chacune, avec les codes de leurs Pass dans ce bus.
     *
     * @param  Collection<int, Pass>  $passes
     * @return list<array{customer: Customer, codes: list<string>, holder: bool}>
     */
    private function recipients(Collection $passes): array
    {
        $recipients = [];
        $add = function (?Customer $customer, Pass $pass, bool $holder) use (&$recipients): void {
            if ($customer === null) {
                return;
            }

            $recipients[$customer->id] ??= ['customer' => $customer, 'codes' => [], 'holder' => false];
            $recipients[$customer->id]['codes'][] = (string) $pass->code;
            $recipients[$customer->id]['holder'] = $recipients[$customer->id]['holder'] || $holder;
        };

        foreach ($passes as $pass) {
            $add($pass->holder, $pass, true);
            $add($pass->sharedWith, $pass, false);
            $buyer = $pass->order->customer;

            if ($buyer->id !== $pass->holder_id) {
                $add($buyer, $pass, false);
            }
        }

        return array_values(array_map(fn (array $recipient): array => $recipient + ['codes' => array_values(array_unique($recipient['codes']))], $recipients));
    }

    /**
     * Texte de la notification et heure d'arrivée estimée (GPS du bus, sinon horaires prévus).
     *
     * @return array{body: string, eta: Carbon|null}
     */
    private function message(Mission $mission, MissionStep $step): array
    {
        $outbound = $mission->direction === Direction::Outbound;
        $point = $mission->boardingPoint;
        $venue = $mission->event->venue->name;
        $pickup = $mission->event->dropZones->firstWhere('usage', DropZoneUsage::PickUp)->name ?? $venue;
        $bus = $mission->bus ? "n°{$mission->bus->number} " : '';
        $minutes = $this->tracker->etaMinutes($mission);
        $at = fn (?Carbon $planned): ?Carbon => $minutes !== null ? now()->addMinutes($minutes) : $planned;
        $hour = fn (?Carbon $time): string => $time?->format('H\hi') ?? 'bientôt';

        $eta = match ($step) {
            MissionStep::LeftDepot => $at($outbound ? $point->boardingCallAt() : $point->return_departure_at->copy()->subMinutes(10)),
            MissionStep::Departed => $at(now()->addMinutes((int) $point->travel_minutes)),
            default => null,
        };

        $body = match ($step) {
            MissionStep::LeftDepot => $outbound
                ? "Votre bus {$bus}a quitté le dépôt. Arrivée estimée à {$point->place} vers {$hour($eta)}."
                : "Votre bus retour {$bus}est en route vers {$pickup}. Arrivée estimée vers {$hour($eta)}.",
            MissionStep::AtStop => $outbound
                ? "Votre bus {$bus}est arrivé à {$point->place}. Embarquement jusqu'à {$point->departure_at->format('H\hi')}, présentez votre QR."
                : "Votre bus retour {$bus}vous attend à {$pickup}. Départ à {$point->return_departure_at->format('H\hi')}.",
            MissionStep::Departed => $outbound
                ? "Votre bus {$bus}est parti. Arrivée estimée à {$venue} vers {$hour($eta)}."
                : "Votre bus retour {$bus}est parti. Arrivée estimée à {$point->commune} vers {$hour($eta)}.",
            MissionStep::Arrived => $outbound
                ? "Vous êtes arrivé à {$venue}. Bon événement ! Retour à {$point->return_departure_at->format('H\hi')} depuis {$pickup}."
                : "Vous êtes arrivé à {$point->commune} · {$point->place}. Merci d'avoir voyagé avec ACCES TRANS.",
            MissionStep::Missed => $outbound
                ? "Votre bus {$bus}est parti de {$point->place} sans vous. Présentez-vous au prochain bus de votre offre au même point, ou contactez le support."
                : "Votre bus retour {$bus}est parti de {$pickup} sans vous. Présentez-vous au prochain bus retour de votre offre, ou contactez le support.",
        };

        return ['body' => $body, 'eta' => $eta];
    }
}
