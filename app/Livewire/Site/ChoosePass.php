<?php

namespace App\Livewire\Site;

use App\Actions\Orders\CreateOrder;
use App\Data\OrderLine;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Enums\SalesChannel;
use App\Exceptions\ApiException;
use App\Models\BoardingPoint;
use App\Models\BoardingStop;
use App\Models\Customer;
use App\Models\Event;
use App\Rules\ValidPhoneNumber;
use App\Services\Sales\EventCatalog;
use App\Services\Sales\PricingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * « Choisir mon Pass » (SP-04 à SP-08) : point de départ (et arrêt du trajet, facultatif), type de Pass, offre,
 * nombre, total frais inclus. Plusieurs lignes dans une même commande : « Ajouter à ma commande » met la sélection
 * dans le panier, puis on en compose une autre (autre offre, autre type, autre point) ; « Payer » règle tout.
 * La sélection est conservée dans l'URL et le panier dans la session : après connexion, tout est retrouvé intact.
 */
#[Layout('components.layouts.site', ['width' => 'max-w-3xl'])]
class ChoosePass extends Component
{
    public Event $event;

    #[Url(as: 'point')]
    public ?int $pointId = null;

    /** Arrêt du trajet où le spectateur montera (facultatif, même prix que le point). */
    #[Url(as: 'arret')]
    public ?int $stopId = null;

    #[Url(as: 'type')]
    public string $passType = 'aller_retour';

    #[Url(as: 'offre')]
    public string $offer = 'standard';

    #[Url(as: 'nb')]
    public int $quantity = 1;

    public bool $gift = false;

    public string $beneficiaryPhone = '';

    /** NF-14 : CGV et politique de confidentialité acceptées à l'achat. */
    public bool $acceptTerms = false;

    /**
     * Panier : lignes déjà ajoutées à la commande.
     *
     * @var list<array{point: int, stop: int|null, type: string, offer: string, quantity: int}>
     */
    public array $cart = [];

    public function mount(string $slug, EventCatalog $catalog): void
    {
        $this->event = $catalog->onSale(SalesChannel::Web)->with(['venue', 'category', 'boardingPoints' => fn ($query) => $query->whereNull('cancelled_at'), 'boardingPoints.stops', 'offers', 'prices', 'dropZones'])->where('slug', $slug)->firstOrFail();
        $this->pointId ??= $this->event->boardingPoints->first()?->id;
        $this->cart = array_values((array) session('cart.'.$this->event->id, []));
        $this->quantity = max(1, min($this->quantity, $this->max()));
    }

    /**
     * Ajoute la sélection au panier (même ligne : quantités additionnées) et repart d'un Pass pour la suivante.
     */
    public function addToCart(PricingService $pricing): void
    {
        $this->resetErrorBag('order');

        if ($this->cartCount() + $this->quantity > $this->maxPerOrder()) {
            $this->addError('order', "Une commande compte {$this->maxPerOrder()} Pass au plus.");

            return;
        }

        try {
            $pricing->quoteLines($this->event, [$this->currentLine()]);
        } catch (ApiException $exception) {
            $this->addError('order', $exception->getMessage());

            return;
        }

        $this->cart = array_map(fn (OrderLine $line): array => [
            'point' => $line->boardingPointId, 'stop' => $line->boardingStopId, 'type' => $line->type->value, 'offer' => $line->offer->value, 'quantity' => $line->quantity,
        ], OrderLine::merge([...$this->cartLines(), $this->currentLine()]));
        $this->quantity = 1;
        $this->saveCart();
    }

    public function removeFromCart(int $index): void
    {
        unset($this->cart[$index]);
        $this->cart = array_values($this->cart);
        $this->saveCart();
    }

    /**
     * Autre point de départ : l'arrêt choisi n'est plus sur le trajet.
     */
    public function updatedPointId(): void
    {
        $this->stopId = null;
    }

    public function increment(): void
    {
        $this->quantity = min($this->quantity + 1, $this->max());
    }

    /**
     * Lignes à commander : le panier, ou la seule sélection en cours s'il est vide.
     *
     * @return list<OrderLine>
     */
    private function orderLines(): array
    {
        return $this->cart === [] ? [$this->currentLine()] : $this->cartLines();
    }

    /**
     * @return list<OrderLine>
     */
    private function cartLines(): array
    {
        return array_map(fn (array $line): OrderLine => OrderLine::fromArray([
            'boarding_point_id' => $line['point'], 'offer' => $line['offer'], 'pass_type' => $line['type'], 'quantity' => $line['quantity'], 'boarding_stop_id' => $line['stop'],
        ]), $this->cart);
    }

    private function currentLine(): OrderLine
    {
        return new OrderLine((int) $this->pointId, Offer::from($this->offer), PassType::from($this->passType), $this->quantity, $this->stopId);
    }

    private function cartCount(): int
    {
        return (int) array_sum(array_column($this->cart, 'quantity'));
    }

    private function saveCart(): void
    {
        session()->put('cart.'.$this->event->id, $this->cart);
    }

    public function decrement(): void
    {
        $this->quantity = max(1, $this->quantity - 1);
    }

    public function pay(CreateOrder $createOrder): Redirector|RedirectResponse|null
    {
        $customer = auth('customer')->user();

        if (! $customer instanceof Customer) {
            session()->put('url.intended', route('site.events.show', ['slug' => $this->event->slug, 'point' => $this->pointId, 'arret' => $this->stopId, 'type' => $this->passType, 'offre' => $this->offer, 'nb' => $this->quantity]));

            return $this->redirectRoute('site.login');
        }

        $this->validate(['acceptTerms' => ['accepted']], ['acceptTerms.accepted' => 'Acceptez les conditions générales de vente pour continuer.']);

        if ($this->gift) {
            $this->validate(['beneficiaryPhone' => ['required', 'string', new ValidPhoneNumber]], attributes: ['beneficiaryPhone' => 'numéro du bénéficiaire']);
        }

        try {
            $order = $createOrder->handleLines($customer, $this->event, $this->orderLines(), SalesChannel::Web, $this->gift ? $this->beneficiaryPhone : null);
        } catch (ApiException $exception) {
            $this->addError('order', $exception->getMessage());

            return null;
        }

        session()->forget('cart.'.$this->event->id);

        return $this->redirectRoute('site.orders.pay', $order);
    }

    /**
     * Pass encore possibles pour la sélection en cours (10 au plus par commande, panier compris).
     */
    private function max(): int
    {
        return max(1, $this->maxPerOrder() - $this->cartCount());
    }

    private function maxPerOrder(): int
    {
        return (int) config('eventtrans.sales.max_passes_per_order');
    }

    public function render(EventCatalog $catalog, PricingService $pricing): View
    {
        $point = $this->event->boardingPoints->firstWhere('id', $this->pointId) ?? $this->event->boardingPoints->first();

        if ($this->stopId !== null && $point?->stops->doesntContain('id', $this->stopId)) {
            $this->stopId = null;
        }
        $offers = $catalog->offers($this->event);

        // Types de Pass vendus depuis la zone de ce point (un prix existe pour au moins une offre).
        $availableTypes = array_values(array_filter(PassType::cases(), fn (PassType $type) => collect($offers)
            ->contains(fn (array $offer) => isset($offer['prices'][$type->value][$point?->zone]))));

        if (! in_array($this->passType, array_map(fn (PassType $type) => $type->value, $availableTypes), true)) {
            $this->passType = PassType::RoundTrip->value;
        }

        $quote = null;

        if ($point instanceof BoardingPoint) {
            try {
                $quote = $pricing->quote($this->event, $point, Offer::from($this->offer), PassType::from($this->passType), $this->quantity);
            } catch (ApiException) {
                $quote = null;
            }
        }

        $cartQuote = null;
        $cartError = null;

        if ($this->cart !== []) {
            try {
                $cartQuote = $pricing->quoteLines($this->event, $this->cartLines());
            } catch (ApiException $exception) {
                $cartError = $exception->getMessage();
            }
        }

        return view('livewire.site.choose-pass', [
            'cartQuote' => $cartQuote,
            'cartError' => $cartError,
            'cartCount' => $this->cartCount(),
            'point' => $point,
            'offers' => $offers,
            'availableTypes' => $availableTypes,
            'quote' => $quote,
            'map' => [
                'center' => [$this->event->venue->location->getLatitude(), $this->event->venue->location->getLongitude()],
                'zoom' => 11,
                'fit' => true,
                'markers' => $this->event->boardingPoints->map(fn (BoardingPoint $boardingPoint) => [
                    'id' => 'point-'.$boardingPoint->id,
                    'lat' => $boardingPoint->location->getLatitude(),
                    'lng' => $boardingPoint->location->getLongitude(),
                    'label' => $boardingPoint->commune.' · '.$boardingPoint->place,
                    'tone' => $boardingPoint->id === $point?->id ? 'brand' : 'neutral',
                    'compact' => true,
                    'show_label' => $boardingPoint->id === $point?->id,
                ])->concat($point?->stops->map(fn (BoardingStop $stop) => [
                    'id' => 'stop-'.$stop->id,
                    'lat' => $stop->location->getLatitude(),
                    'lng' => $stop->location->getLongitude(),
                    'label' => 'Arrêt · '.$stop->name.' · '.$stop->passageAt()->format('H\hi'),
                    'tone' => $stop->id === $this->stopId ? 'brand' : 'neutral',
                    'compact' => true,
                    'show_label' => $stop->id === $this->stopId,
                ]) ?? [])->push([
                    'id' => 'venue',
                    'lat' => $this->event->venue->location->getLatitude(),
                    'lng' => $this->event->venue->location->getLongitude(),
                    'label' => $this->event->venue->name,
                    'tone' => 'venue',
                    'compact' => true,
                    'show_label' => true,
                ])->values()->all(),
                'zones' => $this->event->dropZones->map(fn ($zone) => [
                    'lat' => $zone->location->getLatitude(),
                    'lng' => $zone->location->getLongitude(),
                    'radius' => $zone->radius_m,
                    'label' => $zone->name.' · '.$zone->usage->label(),
                ])->values()->all(),
            ],
            'stopOptions' => $point === null || $point->stops->isEmpty() ? [] : $point->stops->mapWithKeys(fn (BoardingStop $stop) => [
                $stop->id => $stop->name.' · passage vers '.$stop->passageAt()->format('H\hi'),
            ])->all(),
            'pointOptions' => $this->event->boardingPoints->mapWithKeys(fn (BoardingPoint $boardingPoint) => [
                $boardingPoint->id => $boardingPoint->commune.' · '.$boardingPoint->place.' · '.$boardingPoint->boardingCallAt()->format('H\hi'),
            ])->all(),
        ])->title('Choisir mon Pass · '.$this->event->name);
    }
}
