<?php

namespace App\Services\Sales;

use App\Enums\EventStatus;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Enums\SalesChannel;
use App\Models\Event;
use App\Models\EventPrice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Catalogue des événements en vente pour un canal (SP-01 à SP-05) : liste, prix « dès », communes desservies,
 * et pour un événement, ses points et ses offres avec prix et places restantes.
 */
class EventCatalog
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly CapacityService $capacity,
    ) {}

    /**
     * @return Builder<Event>
     */
    public function onSale(SalesChannel $channel): Builder
    {
        return Event::query()
            ->withoutGlobalScopes()
            ->where('status', EventStatus::OnSale)
            ->where('ends_at', '>', now())
            ->whereJsonContains('channels', $channel->value);
    }

    /**
     * Événements en vente, mis en avant d'abord puis par date, avec filtres facultatifs :
     * - category : identifiant ou slug de la catégorie ;
     * - date_from, date_to : jour de l'événement (AAAA-MM-JJ), bornes incluses ;
     * - commune : code commune d'un point d'embarquement actif (ex. YOP) ;
     * - venue_id : lieu de l'événement ;
     * - offer : offre en vente (standard, premium, gold) ;
     * - max_price : prix « dès » maximal en FCFA ;
     * - featured : seulement les événements mis en avant.
     *
     * @param  array{category?: string|int|null, date_from?: string|null, date_to?: string|null, commune?: string|null, venue_id?: int|null, offer?: string|null, max_price?: int|null, featured?: bool|null}  $filters
     * @return Collection<int, Event>
     */
    public function listing(SalesChannel $channel, ?string $search = null, array $filters = []): Collection
    {
        $search = trim((string) $search);
        $category = $filters['category'] ?? null;

        return $this->onSale($channel)
            ->with(['venue'])
            ->withCount(['boardingPoints as communes_count' => fn (Builder $query) => $query->reorder()->select(DB::raw('count(distinct commune_code)'))])
            ->withMin('prices as from_price', 'price')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw('lower(events.name) like ?', ['%'.mb_strtolower($search).'%'])
                ->orWhereHas('venue', fn (Builder $venue) => $venue->whereRaw('lower(name) like ?', ['%'.mb_strtolower($search).'%']))))
            ->when(filled($category), fn (Builder $query) => $query->whereHas('category', fn (Builder $categories) => ctype_digit((string) $category)
                ? $categories->whereKey((int) $category)
                : $categories->where('slug', (string) $category)))
            ->when(filled($filters['date_from'] ?? null), fn (Builder $query) => $query->whereDate('starts_at', '>=', (string) $filters['date_from']))
            ->when(filled($filters['date_to'] ?? null), fn (Builder $query) => $query->whereDate('starts_at', '<=', (string) $filters['date_to']))
            ->when(filled($filters['commune'] ?? null), fn (Builder $query) => $query->whereHas('boardingPoints', fn (Builder $points) => $points
                ->whereNull('cancelled_at')->where('commune_code', mb_strtoupper((string) $filters['commune']))))
            ->when(filled($filters['venue_id'] ?? null), fn (Builder $query) => $query->where('venue_id', (int) $filters['venue_id']))
            ->when(filled($filters['offer'] ?? null), fn (Builder $query) => $query->whereHas('offers', fn (Builder $offers) => $offers->where('offer', (string) $filters['offer'])))
            ->when(filled($filters['max_price'] ?? null), fn (Builder $query) => $query->whereHas('prices', fn (Builder $prices) => $prices->where('price', '<=', (int) $filters['max_price'])))
            ->when(($filters['featured'] ?? false) === true, fn (Builder $query) => $query->where('featured', true))
            ->orderByDesc('featured')
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * Offres d'un événement : prix par type et par zone, places restantes par type.
     *
     * @return list<array{offer: Offer, prices: array<string, array<int, int>>, remaining: array<string, int|null>}>
     */
    public function offers(Event $event): array
    {
        $event->loadMissing(['offers', 'prices']);
        $result = [];

        foreach ($event->activeOffers() as $offer) {
            $prices = [];

            foreach (PassType::cases() as $type) {
                $prices[$type->value] = $event->prices
                    ->filter(fn (EventPrice $price) => $price->offer === $offer && $price->pass_type === $type)
                    ->mapWithKeys(fn (EventPrice $price) => [$price->zone => $price->price])
                    ->all();
            }

            $result[] = [
                'offer' => $offer,
                'prices' => $prices,
                'remaining' => collect(PassType::cases())->mapWithKeys(fn (PassType $type) => [$type->value => $this->capacity->remaining($event, $offer, $type)])->all(),
            ];
        }

        return $result;
    }

    public function fromPrice(Event $event): ?int
    {
        return $this->pricing->lowestPrice($event);
    }
}
