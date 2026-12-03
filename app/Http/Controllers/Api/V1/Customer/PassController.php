<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Actions\Passes\ChooseBoardingStop;
use App\Actions\Passes\SharePass;
use App\Actions\Passes\TransferPass;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PassResource;
use App\Models\Customer;
use App\Models\Pass;
use App\Rules\ValidPhoneNumber;
use App\Services\Finance\RefundPolicy;
use App\Services\Finance\RefundService;
use App\Services\Operations\PassTrip;
use App\Support\PassGroups;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Mes Pass (les miens et ceux partagés avec moi), détail avec QR, « Partager » et « Offrir ce Pass » (SP-14 à SP-20).
 */
#[Group('Pass', 'App spectateur · mes Pass avec leur QR, partager, offrir, annuler et être remboursé, suivre mon bus.', weight: 4)]
class PassController extends Controller
{
    /**
     * Mes Pass : à venir (par défaut), historique, achetés par moi, ou tous.
     *
     * `status=upcoming` (par défaut) : Pass à venir, encore utilisables (avec QR). `status=history` : historique,
     * **tous les Pass que j'ai achetés** (gardés, offerts ou transférés, chacun avec son statut) plus les Pass terminés,
     * utilisés, annulés ou remboursés ; `history.reason` dit pourquoi un Pass n'est plus utilisable (`used`,
     * `transferred`, `gifted` acheté pour quelqu'un, `cancelled`, `refunded`, `event_ended`) et vaut `null` pour un
     * Pass encore valide. `status=past` reste accepté (même chose que `history`). `status=purchased` : tous les Pass
     * que j'ai achetés. `status=all` : toute ma liste. Les plus récents d'abord, sauf « à venir » (ordre d'achat).
     *
     * `group=event` (pour un affichage en accordéon) : mêmes Pass, regroupés **par événement** quels que soient la
     * commande et le moment de l'achat, puis **par offre et type de trajet** (`Standard · Aller-retour`). Réponse :
     * `data[]` = `{event, passes_count, groups[]}`, chaque groupe = `{offer, offer_label, pass_type, pass_type_label,
     * label, passes_count, passes[]}` avec des Pass complets (mêmes champs que sans `group`). Événements : le plus
     * proche d'abord pour « à venir », le plus récent d'abord sinon.
     */
    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        $request->validate([
            'status' => ['nullable', 'in:upcoming,history,past,purchased,all'],
            'group' => ['nullable', 'in:event'],
        ]);
        $status = (string) $request->query('status', 'upcoming');
        $passes = Pass::appList($this->customer($request), $status)->get();

        if ($request->query('group') !== 'event') {
            return PassResource::collection($passes);
        }

        $data = array_map(fn (array $event): array => [
            'event' => [
                'id' => $event['event']->id,
                'name' => $event['event']->name,
                'starts_at' => $event['event']->starts_at->toIso8601String(),
                'venue' => $event['event']->venue->name,
            ],
            'passes_count' => $event['count'],
            'groups' => array_map(fn (array $group): array => [
                'offer' => $group['offer']->value,
                'offer_label' => $group['offer']->label(),
                'pass_type' => $group['type']->value,
                'pass_type_label' => $group['type']->label(),
                'label' => $group['label'],
                'passes_count' => $group['passes']->count(),
                'passes' => PassResource::collection($group['passes'])->resolve($request),
            ], $event['groups']),
        ], PassGroups::byEvent($passes, soonestFirst: $status === 'upcoming'));

        return response()->json(['data' => $data]);
    }

    /**
     * Détail d'un Pass (le mien ou partagé avec moi), avec le jeton QR signé (affichable hors connexion).
     */
    public function show(Request $request, Pass $pass): PassResource
    {
        abort_unless($pass->isVisibleTo($this->customer($request)), 404);

        return new PassResource($pass->load(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission', 'holder', 'sharedWith']));
    }

    /**
     * Partager ce Pass avec un autre numéro : je le garde, la personne le voit aussi dans ses Pass (même QR).
     *
     * Une seule personne à la fois (un nouveau numéro remplace le précédent). Sans compte, elle est prévenue par
     * SMS et WhatsApp et retrouve le Pass en se connectant avec ce numéro. Réservé au détenteur.
     */
    public function share(Request $request, Pass $pass, SharePass $sharing): PassResource
    {
        $request->validate(['phone' => ['required', 'string', new ValidPhoneNumber]]);
        $customer = $this->customer($request);
        abort_unless($pass->isVisibleTo($customer), 404);

        $pass = $sharing->share($pass, $customer, $request->string('phone')->toString());

        return new PassResource($pass->load(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission', 'holder', 'sharedWith']));
    }

    /**
     * Arrêter le partage : le Pass disparaît de la liste de la personne. Réservé au détenteur.
     */
    public function unshare(Request $request, Pass $pass, SharePass $sharing): PassResource
    {
        $customer = $this->customer($request);
        abort_unless($pass->isVisibleTo($customer), 404);

        $pass = $sharing->stop($pass, $customer);

        return new PassResource($pass->fresh(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission', 'holder', 'sharedWith']));
    }

    /**
     * Offrir ce Pass à un autre numéro (tant que l'aller n'est pas scanné). L'ancien QR devient invalide.
     *
     * Le nouveau détenteur reçoit le Pass avec un nouveau QR (SMS et WhatsApp, même sans compte). Celui qui l'offre
     * le garde dans sa liste, dans l'historique, sans QR ni action : la réponse est le Pass vu par lui
     * (`ownership: gifted`, `history.reason: transferred`). Un éventuel partage est arrêté. Erreurs : **403**
     * `PASS_NOT_OWNED` (Pass de ma liste que je ne détiens pas : offert, transféré ou partagé avec moi), **422**
     * `PASS_NOT_TRANSFERABLE` (aller déjà scanné, annulé, remboursé), **422** `PASS_SAME_HOLDER` (mon propre numéro).
     */
    public function transfer(Request $request, Pass $pass, TransferPass $transfer): PassResource
    {
        $request->validate(['phone' => ['required', 'string', new ValidPhoneNumber]]);
        $customer = $this->customer($request);
        // Un Pass de ma liste que je ne détiens pas (offert, transféré, partagé avec moi) : 403 PASS_NOT_OWNED, pas 404.
        abort_unless($pass->isVisibleTo($customer), 404);

        $pass = $transfer->handle($pass, $customer, $request->string('phone')->toString());

        return new PassResource($pass->load(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission']));
    }

    /**
     * Choisir l'arrêt où je monte.
     *
     * `boarding_stop_id` : un des `stops` du Pass, ou `null` pour monter au point d'embarquement. Même prix, même QR :
     * le choix sert aux alertes (« votre bus arrive à votre arrêt ») et au convoyeur. Possible pour le détenteur ou la
     * personne avec qui il partage le Pass, tant que `can_choose_stop` vaut `true` (bus aller pas encore parti).
     * Erreurs : **409** `STOP_NOT_EDITABLE`, **422** `STOP_NOT_FOUND`.
     */
    public function chooseStop(Request $request, Pass $pass, ChooseBoardingStop $chooseStop): PassResource
    {
        $request->validate(['boarding_stop_id' => ['present', 'nullable', 'integer']]);
        $customer = $this->customer($request);
        abort_unless($pass->isVisibleTo($customer), 404);

        $pass = $chooseStop->handle($pass, $customer, $request->filled('boarding_stop_id') ? $request->integer('boarding_stop_id') : null);

        return new PassResource($pass->fresh(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission', 'holder', 'sharedWith']));
    }

    /**
     * Mon trajet : étapes de l'aller et du retour, position du bus et arrivée estimée (SP-18).
     */
    public function trip(Request $request, Pass $pass, PassTrip $trip): JsonResponse
    {
        abort_unless($pass->isVisibleTo($this->customer($request)), 404);

        return response()->json(['data' => $trip->forPass($pass)]);
    }

    /**
     * Annuler son Pass et être remboursé (SP-25) : jusqu'à 24 h avant le départ, Pass non scanné, 8 % retenus
     * (RG-19) ; sans retenue si l'événement a été reporté (RG-18). Le montant est confirmé dans `refund`.
     * Erreurs : **403** `PASS_NOT_OWNED` (Pass offert, transféré ou partagé avec moi), **409** `PASS_NOT_CANCELLABLE`.
     */
    public function cancel(Request $request, Pass $pass, RefundPolicy $policy, RefundService $refunds): PassResource
    {
        $customer = $this->customer($request);
        abort_unless($pass->isVisibleTo($customer), 404);

        // Pass de ma liste que je ne détiens pas (offert, transféré, partagé avec moi) : seul le détenteur annule.
        if ($pass->holder_id !== $customer->id) {
            throw new ApiException('Seul le détenteur de ce Pass peut l\'annuler.', 'PASS_NOT_OWNED', 403);
        }

        $quote = $policy->quote($pass);

        if (! $quote['allowed'] || $quote['reason'] === null) {
            throw new ApiException($quote['message'], 'PASS_NOT_CANCELLABLE', 409);
        }

        $refunds->cancel($pass, $quote['reason']);

        return new PassResource($pass->fresh(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission', 'refund']));
    }

    private function customer(Request $request): Customer
    {
        $customer = $request->user('sanctum');
        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }
}
