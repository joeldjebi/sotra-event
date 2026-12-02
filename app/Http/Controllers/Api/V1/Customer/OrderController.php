<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Actions\Orders\CreateOrder;
use App\Actions\Payments\InitiatePayment;
use App\Actions\Payments\VerifyPayment;
use App\Contracts\PaymentGateway;
use App\Enums\Offer;
use App\Enums\PaymentMethod;
use App\Enums\SalesChannel;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Site\PaymentReturnController;
use App\Http\Requests\Api\V1\CreateOrderRequest;
use App\Http\Requests\Api\V1\PayOrderRequest;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Sales\EventCatalog;
use App\Services\Sales\PricingService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Commande et paiement d'un Pass (SP-06 à SP-13).
 */
#[Group('Commandes', 'App spectateur · devis d’une commande ; la réservation et le paiement sont dans « Processus de paiement ».', weight: 3)]
class OrderController extends Controller
{
    /** Rubrique du menu de la documentation qui regroupe tout le paiement (description longue : resources/docs/payment-process.md). */
    public const PAYMENT_GROUP = 'Processus de paiement';

    public const PAYMENT_GROUP_DESCRIPTION = 'App spectateur · paiement d’une commande de bout en bout avec FineoPay : commande, lien de paiement, confirmation, suivi et Pass.';

    public function __construct(private readonly EventCatalog $catalog) {}

    /**
     * Calculer le total d'une commande (frais de paiement inclus), sans bloquer de place.
     *
     * Mêmes champs que `POST /orders` : plusieurs lignes dans `items`, ou une seule ligne (ancien format). Réponse :
     * totaux de la commande et détail de chaque ligne dans `items`.
     */
    public function quote(CreateOrderRequest $request, PricingService $pricing): JsonResponse
    {
        $event = $this->catalog->onSale(SalesChannel::App)->findOrFail($request->integer('event_id'));

        return response()->json(['data' => $pricing->quoteLines($event, $request->lines())->toArray()]);
    }

    /**
     * Étape 1 · Créer la commande (places bloquées 15 minutes).
     *
     * Une commande peut réunir **plusieurs Pass de types, offres et points de montée différents** : les envoyer dans
     * `items` (chaque ligne : `boarding_point_id`, `offer`, `pass_type`, `quantity`, `boarding_stop_id` facultatif ;
     * 10 Pass au total au plus). Une seule ligne : `items` à un élément, ou l'ancien format (`boarding_point_id`,
     * `offer`, `pass_type`, `quantity` à la racine), toujours accepté. Tout ou rien : si une ligne n'a plus de place,
     * rien n'est réservé (**409** `CAPACITY_REACHED`, message avec l'offre concernée).
     *
     * Garder `data.reference` (`CMD-…`) pour les étapes suivantes, afficher `data.total` et un compte à rebours
     * jusqu'à `data.expires_at`. Variables : `event_id` (`GET /events`), `boarding_point_id`
     * (`GET /events/{event}/boarding-points`), `offer` et `pass_type` (`GET /events/{event}/offers`), `quantity`,
     * `accept_terms` (`true`), `beneficiary_phone` (facultatif, Pass offert : tous les Pass de la commande),
     * `boarding_stop_id` (facultatif : arrêt du trajet où le spectateur montera, même prix).
     */
    #[Group(self::PAYMENT_GROUP, self::PAYMENT_GROUP_DESCRIPTION, weight: 3)]
    public function store(CreateOrderRequest $request, CreateOrder $createOrder): JsonResponse
    {
        $event = $this->catalog->onSale(SalesChannel::App)->findOrFail($request->integer('event_id'));

        $order = $createOrder->handleLines(
            $this->customer($request),
            $event,
            $request->lines(),
            SalesChannel::App,
            $request->filled('beneficiary_phone') ? $request->string('beneficiary_phone')->toString() : null,
        );

        return (new OrderResource($order->load(['event', 'boardingPoint', 'items.boardingPoint'])))->response()->setStatusCode(201);
    }

    /**
     * Annexe · Détail d'une commande.
     *
     * Pour suivre le paiement, utiliser `GET /orders/{order}/payment-status` (étape 4), qui vérifie le statut chez
     * FineoPay. La confirmation peut prendre jusqu'à quelques minutes. `data.status` :
     * `en_attente_paiement` (attendre, sans proposer de nouveau paiement), `payee` (Pass émis, codes dans
     * `data.passes` : ouvrir « Mes Pass »), `echouee` (payer de nouveau, étape 2), `expiree` (recommencer à
     * l'étape 1), `a_rembourser` (paiement tardif, remboursé). `data.items` détaille chaque ligne de la commande.
     */
    #[Group(self::PAYMENT_GROUP, self::PAYMENT_GROUP_DESCRIPTION, weight: 3)]
    public function show(Request $request, Order $order): OrderResource
    {
        $this->ensureOwner($request, $order);

        return new OrderResource($order->load(['event', 'boardingPoint', 'passes', 'items.boardingPoint']));
    }

    /**
     * Étape 4 · Suivre le paiement jusqu'au succès ou à l'échec (statut vérifié chez FineoPay).
     *
     * À appeler dès que la vue web arrive sur l'adresse de retour `https://<domaine>/paiement/retour/PAY-…`
     * (fin du paiement sur FineoPay : fermer la vue), ou dès sa fermeture, puis toutes les 3 secondes tant que
     * `state` vaut `pending` (2 minutes au plus, ensuite toutes les 30 secondes). Le serveur relit le statut chez
     * FineoPay (au plus toutes les 10 secondes) sans attendre le callback. `state` : `pending` (attendre),
     * `paid` (Pass émis : étape 5, `GET /me/passes`), `failed` (refusé ou annulé : proposer de payer de nouveau,
     * `POST /orders/{order}/pay`), `expired` (délai dépassé : recommencer la commande).
     */
    #[Group(self::PAYMENT_GROUP, self::PAYMENT_GROUP_DESCRIPTION, weight: 3)]
    public function paymentStatus(Request $request, Order $order, VerifyPayment $verify): JsonResponse
    {
        $this->ensureOwner($request, $order);
        $payment = $order->payments()->latest('id')->first();

        if ($payment !== null) {
            $verify->handle($payment);
            $payment->refresh();
        }

        $order->refresh();
        $state = $payment !== null ? PaymentReturnController::state($payment) : ($order->isPayable() ? 'pending' : 'expired');

        return response()->json(['data' => [
            /** `pending`, `paid`, `failed` ou `expired`. */
            'state' => $state,
            /** Message prêt à afficher. */
            'message' => match ($state) {
                'paid' => 'Paiement confirmé : votre Pass est prêt.',
                'failed' => 'Paiement refusé ou annulé. Aucun montant n\'a été débité : vous pouvez réessayer.',
                'expired' => 'Délai de paiement dépassé : les places ont été libérées.',
                default => 'Paiement en cours de confirmation…',
            },
            'order_status' => $order->status->value,
            'payment_reference' => $payment?->provider_reference,
            'failure_reason' => $payment?->failure_reason,
            /** Codes des Pass émis (`paid`). */
            'passes' => $state === 'paid' ? $order->passes()->orderBy('id')->pluck('code')->all() : [],
            'expires_at' => $order->expires_at->toIso8601String(),
        ]]);
    }

    /**
     * Étapes 2 et 3 · Lancer le paiement, puis ouvrir la page FineoPay dans une vue web.
     *
     * Sans corps. Étape 3 : ouvrir `data.instructions.redirect_url` dans une vue web ; le spectateur y choisit Orange
     * Money, MTN, Moov, Wave ou la carte. À la fin, FineoPay charge `https://<domaine>/paiement/retour/PAY-…` dans la
     * vue web : la fermer dès cette adresse (ou dès que le spectateur la ferme) et passer à l'étape 4, sans croire le
     * `status` de l'adresse. `{order}` : référence `CMD-…` de l'étape 1. Erreurs : **502** `PAYMENT_PROVIDER_UNAVAILABLE` (réessayer), **422**
     * `ORDER_NOT_PAYABLE` (recommencer à l'étape 1).
     */
    #[Group(self::PAYMENT_GROUP, self::PAYMENT_GROUP_DESCRIPTION, weight: 3)]
    public function pay(PayOrderRequest $request, Order $order, InitiatePayment $initiatePayment): JsonResponse
    {
        $this->ensureOwner($request, $order);

        $result = $initiatePayment->handle(
            $order,
            $request->filled('method') ? PaymentMethod::from($request->string('method')->toString()) : null,
            $request->filled('msisdn') ? $request->string('msisdn')->toString() : null,
        );

        return response()->json(['data' => [
            'reference' => $result['payment']->provider_reference,
            'status' => $result['payment']->status->value,
            'amount' => $result['payment']->amount,
            'instructions' => $result['instructions']->toArray(),
        ]], 202);
    }

    /**
     * Annexe · Moyens de paiement (un seul avec FineoPay, facultatif).
     *
     * Moyens proposés par l'agrégateur en service. `method` est la valeur à envoyer dans `POST /orders/{order}/pay` ;
     * `requires_msisdn` indique s'il faut aussi demander le numéro Mobile Money qui paie (`msisdn`). Avec un seul
     * moyen de type `checkout` (FineoPay), `method` peut être omis : le spectateur choisit son opérateur sur la page
     * de paiement.
     *
     * @unauthenticated
     */
    #[Group(self::PAYMENT_GROUP, self::PAYMENT_GROUP_DESCRIPTION, weight: 3)]
    public function paymentMethods(PaymentGateway $gateway): JsonResponse
    {
        return response()->json([
            'data' => array_map(fn (PaymentMethod $method) => [
                'method' => $method->value,
                'label' => $method->label(),
                /** `mobile_money` (numéro saisi), `card` (3-D Secure) ou `checkout` (page de paiement hébergée : ouvrir `instructions.redirect_url`). */
                'type' => $method->kind(),
                /** Demander le numéro qui paie (`msisdn`). */
                'requires_msisdn' => $method->isMobileMoney(),
            ], $gateway->methods()),
        ]);
    }

    private function customer(Request $request): Customer
    {
        $customer = $request->user('sanctum');
        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }

    private function ensureOwner(Request $request, Order $order): void
    {
        abort_unless($order->customer_id === $this->customer($request)->id, 404);
    }
}
