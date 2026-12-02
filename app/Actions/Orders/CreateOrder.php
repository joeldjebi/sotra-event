<?php

namespace App\Actions\Orders;

use App\Data\OrderLine;
use App\Enums\EventStatus;
use App\Enums\Offer;
use App\Enums\OrderStatus;
use App\Enums\PassStatus;
use App\Enums\PassType;
use App\Enums\SalesChannel;
use App\Exceptions\ApiException;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Order;
use App\Services\Sales\CapacityService;
use App\Services\Sales\PricingService;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Crée une commande et bloque les places pendant le paiement (SP-04 à SP-08, RG-08). Une commande peut réunir
 * plusieurs lignes : points de montée, offres et types de Pass différents, pour un même événement.
 *
 * Les réservations concurrentes d'une même offre sont sérialisées par un verrou de ligne :
 * jamais de vente au-delà de la capacité, même sous forte charge (NF-05).
 */
class CreateOrder
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly CapacityService $capacity,
    ) {}

    /**
     * Commande à une seule ligne (ancien format, conservé pour l'API et les tests).
     */
    public function handle(
        Customer $buyer,
        Event $event,
        int $boardingPointId,
        Offer $offer,
        PassType $type,
        int $quantity,
        SalesChannel $channel,
        ?string $beneficiaryPhone = null,
        ?int $boardingStopId = null,
    ): Order {
        return $this->handleLines($buyer, $event, [new OrderLine($boardingPointId, $offer, $type, $quantity, $boardingStopId)], $channel, $beneficiaryPhone);
    }

    /**
     * Commande à une ou plusieurs lignes (points, offres et types de Pass différents) pour un même événement.
     * Tout ou rien : si une ligne n'a plus de place, aucune n'est réservée.
     *
     * @param  list<OrderLine>  $lines
     */
    public function handleLines(Customer $buyer, Event $event, array $lines, SalesChannel $channel, ?string $beneficiaryPhone = null): Order
    {
        $this->ensureOnSale($event, $channel);

        $lines = OrderLine::merge($lines);
        $max = (int) config('eventtrans.sales.max_passes_per_order');
        $count = array_sum(array_map(fn (OrderLine $line): int => $line->quantity, $lines));

        if ($lines === [] || $count < 1 || $count > $max || collect($lines)->contains(fn (OrderLine $line): bool => $line->quantity < 1)) {
            throw new ApiException("Vous pouvez commander de 1 à {$max} Pass.", 'QUANTITY_OUT_OF_RANGE');
        }

        $holder = $buyer;

        if ($beneficiaryPhone !== null && $beneficiaryPhone !== '') {
            $phone = PhoneNumber::parse($beneficiaryPhone);
            $holder = Customer::query()->firstOrCreate(['phone' => $phone->e164]);
        }

        $quote = $this->pricing->quoteLines($event, $lines);
        // Préparé hors du verrou : sous le verrou des offres, le moins de requêtes possible (tenue de charge, NF-05).
        $reference = $this->reference();

        // Places demandées par offre, à l'aller et au retour (plusieurs lignes peuvent viser la même offre).
        $seats = [];

        foreach ($quote->lines as ['line' => $line]) {
            [$outbound, $return] = CapacityService::seatsOf($line->type, $line->quantity);
            $seats[$line->offer->value] = [($seats[$line->offer->value][0] ?? 0) + $outbound, ($seats[$line->offer->value][1] ?? 0) + $return];
        }

        // Toujours dans le même ordre : deux commandes sur les mêmes offres ne s'attendent jamais l'une l'autre.
        ksort($seats);

        return DB::transaction(function () use ($buyer, $holder, $event, $channel, $quote, $seats, $reference): Order {
            foreach ($seats as $offerValue => [$outbound, $return]) {
                $offer = Offer::from($offerValue);
                $lockedOffer = $this->capacity->lockOffer($event, $offer);

                if ($lockedOffer === null) {
                    throw new ApiException("L'offre {$offer->label()} n'est pas proposée pour cet événement.", 'OFFER_UNAVAILABLE');
                }

                // Capacité pas encore fixée (bus et places se décident vers J-2) : pas de limite de places.
                $left = $this->capacity->shortfall($event, $offer, $outbound, $return, $lockedOffer);

                if ($left !== null) {
                    throw new ApiException(
                        $left === 0 ? "Plus de place en {$offer->label()} pour cet événement." : "Il ne reste que {$left} place(s) en {$offer->label()}.",
                        'CAPACITY_REACHED',
                        409,
                    );
                }
            }

            $first = $quote->lines[0];

            $order = Order::query()->create([
                'reference' => $reference,
                // L'acceptation des CGV est vérifiée avant l'appel (case du site, champ accept_terms de l'API).
                'terms_accepted_at' => now(),
                'terms_version' => (string) config('eventtrans.legal.terms_version'),
                'customer_id' => $buyer->id,
                'event_id' => $event->id,
                // Première ligne (ancien format) ; toutes les lignes sont dans order_items.
                'boarding_point_id' => $first['point']->id,
                'offer' => $first['line']->offer,
                'pass_type' => $first['line']->type,
                'quantity' => $quote->quantity(),
                'beneficiary_phone' => $holder->is($buyer) ? null : $holder->phone,
                'unit_price' => $first['quote']->unitPrice,
                'subtotal' => $quote->subtotal(),
                'fee_rate' => $quote->feeRate,
                'fee_amount' => $quote->fee(),
                'commission_rate' => $quote->commissionRate,
                'commission_amount' => $quote->commission(),
                'company_amount' => $quote->companyAmount(),
                'total' => $quote->total(),
                'channel' => $channel,
                'status' => OrderStatus::PendingPayment,
                'expires_at' => now()->addMinutes((int) config('eventtrans.sales.hold_minutes')),
            ]);

            foreach ($quote->lines as ['line' => $line, 'point' => $point, 'quote' => $lineQuote]) {
                $order->items()->create([
                    'boarding_point_id' => $point->id,
                    'boarding_stop_id' => $line->boardingStopId,
                    'offer' => $line->offer,
                    'pass_type' => $line->type,
                    'quantity' => $line->quantity,
                    'unit_price' => $lineQuote->unitPrice,
                    'unit_fee' => $lineQuote->unitFee,
                    'unit_commission' => $lineQuote->unitCommission,
                    'unit_company_amount' => $lineQuote->unitCompanyAmount,
                    'subtotal' => $lineQuote->subtotal(),
                ]);

                for ($i = 0; $i < $line->quantity; $i++) {
                    $order->passes()->create([
                        'event_id' => $event->id,
                        'boarding_point_id' => $point->id,
                        'boarding_stop_id' => $line->boardingStopId,
                        'holder_id' => $holder->id,
                        'offer' => $line->offer,
                        'pass_type' => $line->type,
                        'status' => PassStatus::PendingPayment,
                        'price' => $lineQuote->unitPrice,
                        'fee_amount' => $lineQuote->unitFee,
                        'commission_amount' => $lineQuote->unitCommission,
                        'company_amount' => $lineQuote->unitCompanyAmount,
                    ]);
                }
            }

            return $order;
        });
    }

    private function ensureOnSale(Event $event, SalesChannel $channel): void
    {
        if ($event->status !== EventStatus::OnSale || $event->ends_at->isPast()) {
            throw new ApiException('Cet événement n\'est pas en vente.', 'EVENT_NOT_ON_SALE');
        }

        if (! $event->hasChannel($channel)) {
            throw new ApiException('La vente n\'est pas ouverte sur ce canal.', 'CHANNEL_CLOSED');
        }
    }

    private function reference(): string
    {
        do {
            $reference = 'CMD-'.Str::upper(Str::random(8));
        } while (Order::query()->where('reference', $reference)->exists());

        return $reference;
    }
}
