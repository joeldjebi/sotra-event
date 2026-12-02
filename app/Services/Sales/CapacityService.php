<?php

namespace App\Services\Sales;

use App\Enums\Offer;
use App\Enums\OrderStatus;
use App\Enums\PassStatus;
use App\Enums\PassType;
use App\Models\Event;
use App\Models\EventOffer;
use Illuminate\Support\Facades\DB;

/**
 * Capacité restante par offre et par segment (RG-08, RG-05) :
 * capacité de l'offre = bus × places ; un aller-retour occupe une place à l'aller ET au retour ;
 * un Pass « en attente de paiement » occupe sa place tant que sa commande n'a pas expiré.
 *
 * Les réservations concurrentes sont sérialisées par un verrou sur la ligne event_offers (lockOffer).
 */
class CapacityService
{
    /**
     * Places encore disponibles pour un type de Pass (null si la capacité n'est pas définie).
     */
    /**
     * @param  EventOffer|null  $lockedOffer  ligne déjà verrouillée par lockOffer (évite de la relire)
     */
    public function remaining(Event $event, Offer $offer, PassType $type, ?EventOffer $lockedOffer = null): ?int
    {
        return $this->remainingByType($event, $offer, $lockedOffer)[$type->value];
    }

    /**
     * Places disponibles pour les trois types de Pass d'une offre, en deux requêtes (capacité, places prises) :
     * le catalogue en affiche des dizaines à chaque ouverture des ventes.
     *
     * @param  EventOffer|null  $lockedOffer  ligne déjà verrouillée par lockOffer (évite de la relire)
     * @return array<string, int|null>
     */
    public function remainingByType(Event $event, Offer $offer, ?EventOffer $lockedOffer = null): array
    {
        $capacity = $lockedOffer !== null ? $lockedOffer->capacity() : $this->capacity($event, $offer);

        if ($capacity === null) {
            return array_fill_keys(array_map(fn (PassType $type): string => $type->value, PassType::cases()), null);
        }

        ['outbound' => $outboundTaken, 'return' => $returnTaken] = $this->occupied($event, $offer);
        $outbound = $capacity - $outboundTaken;
        $return = $capacity - $returnTaken;

        return [
            PassType::RoundTrip->value => max(0, min($outbound, $return)),
            PassType::Outbound->value => max(0, $outbound),
            PassType::Return->value => max(0, $return),
        ];
    }

    /**
     * Places demandées sur une offre, à l'aller et au retour (plusieurs lignes d'une même commande) : null si
     * elles tiennent (ou si la capacité n'est pas fixée), sinon les places encore libres dans le sens le plus juste.
     *
     * @param  EventOffer|null  $lockedOffer  ligne déjà verrouillée par lockOffer
     */
    public function shortfall(Event $event, Offer $offer, int $outboundSeats, int $returnSeats, ?EventOffer $lockedOffer = null): ?int
    {
        $remaining = $this->remainingByType($event, $offer, $lockedOffer);
        $outbound = $remaining[PassType::Outbound->value];
        $return = $remaining[PassType::Return->value];

        if ($outbound === null || $return === null || ($outboundSeats <= $outbound && $returnSeats <= $return)) {
            return null;
        }

        return min($outboundSeats > 0 ? $outbound : PHP_INT_MAX, $returnSeats > 0 ? $return : PHP_INT_MAX);
    }

    /**
     * Places occupées par des Pass d'un type : un aller-retour prend une place dans chaque sens.
     *
     * @return array{0: int, 1: int} [aller, retour]
     */
    public static function seatsOf(PassType $type, int $quantity): array
    {
        return [
            in_array($type, [PassType::RoundTrip, PassType::Outbound], true) ? $quantity : 0,
            in_array($type, [PassType::RoundTrip, PassType::Return], true) ? $quantity : 0,
        ];
    }

    /**
     * Verrouille la ligne de capacité de l'offre jusqu'à la fin de la transaction en cours.
     */
    public function lockOffer(Event $event, Offer $offer): ?EventOffer
    {
        return EventOffer::query()->where('event_id', $event->id)->where('offer', $offer)->lockForUpdate()->first();
    }

    public function capacity(Event $event, Offer $offer): ?int
    {
        return EventOffer::query()->where('event_id', $event->id)->where('offer', $offer)->first()?->capacity();
    }

    /**
     * Places déjà prises sur l'offre : le plus chargé des deux sens. La capacité ne peut pas descendre en dessous.
     */
    public function occupiedSeats(Event $event, Offer $offer): int
    {
        return max($this->occupied($event, $offer));
    }

    /**
     * Places prises à l'aller et au retour, en une requête : Pass payés ou en cours de paiement (commande non expirée).
     *
     * @return array{outbound: int, return: int}
     */
    private function occupied(Event $event, Offer $offer): array
    {
        $row = DB::table('passes')
            ->leftJoin('orders', 'orders.id', '=', 'passes.order_id')
            ->where('passes.event_id', $event->id)
            ->where('passes.offer', $offer->value)
            ->whereIn('passes.status', array_map(fn (PassStatus $status): string => $status->value, PassStatus::holdingSeat()))
            ->where(fn ($query) => $query
                ->where('passes.status', '!=', PassStatus::PendingPayment->value)
                ->orWhere(fn ($query) => $query
                    ->where('orders.status', OrderStatus::PendingPayment->value)
                    ->where('orders.expires_at', '>', now())))
            ->selectRaw('count(*) filter (where passes.pass_type in (?, ?)) as outbound_seats', [PassType::RoundTrip->value, PassType::Outbound->value])
            ->selectRaw('count(*) filter (where passes.pass_type in (?, ?)) as return_seats', [PassType::RoundTrip->value, PassType::Return->value])
            ->first();

        return ['outbound' => (int) ($row->outbound_seats ?? 0), 'return' => (int) ($row->return_seats ?? 0)];
    }
}
