<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\DropZoneUsage;
use App\Enums\PassStatus;
use App\Enums\ScanResult;
use App\Enums\Segment;
use App\Models\BoardingStop;
use App\Models\Customer;
use App\Models\Pass;
use App\Services\Finance\RefundPolicy;
use App\Services\Quality\ReviewService;
use App\Services\Sales\PassNotifier;
use App\Services\Sales\PassTokenService;
use App\Services\Sales\WalletPassService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pass du spectateur (SP-14 à SP-17). qr_token est stockable sur le téléphone pour l'affichage hors ligne.
 *
 * @mixin Pass
 */
class PassResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $point = $this->boardingPoint;
        $pickup = $this->event->dropZones->firstWhere('usage', DropZoneUsage::PickUp);
        $viewer = $request->user('sanctum') ?? $request->user('customer');
        $role = $viewer instanceof Customer ? ($this->roleFor($viewer) ?? Pass::ROLE_OWNER) : Pass::ROLE_OWNER;
        $isOwner = $role === Pass::ROLE_OWNER;
        // Pass offert par le spectateur : consultation seule, sans QR (il ne peut plus le faire scanner).
        $gifted = $role === Pass::ROLE_GIFTED;
        $usable = in_array($this->status, [PassStatus::Valid, PassStatus::OutboundUsed, PassStatus::ReturnUsed], true);

        return [
            'code' => $this->code,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'offer' => $this->offer->value,
            'offer_label' => $this->offer->label(),
            'pass_type' => $this->pass_type->value,
            'pass_type_label' => $this->pass_type->label(),
            /** Partie fixe (signée) du QR, à garder sur le téléphone (utilisable sans réseau). Ne pas l'afficher seule : afficher le QR tournant décrit par `qr`. */
            'qr_token' => $usable && ! $gifted ? app(PassTokenService::class)->sign($this->resource) : null,
            /** QR tournant (NF-02) à recalculer toutes les `period` secondes, même sans réseau (voir « QR tournant »). */
            'qr' => $usable && ! $gifted ? [
                'format' => '{token}.{timestamp}.{totp}',
                'token' => app(PassTokenService::class)->sign($this->resource),
                'totp_secret_hex' => $this->qr_secret,
                'algorithm' => 'SHA1',
                'digits' => (int) config('eventtrans.qr.digits'),
                'period' => PassTokenService::period(),
                'server_time' => now()->getTimestamp(),
            ] : null,
            'public_url' => $this->code && ! $gifted ? PassNotifier::publicUrl($this->resource) : null,
            /** Ajout au wallet du téléphone (`null` : Pass sans QR valide, offert à quelqu'un d'autre, ou wallet non configuré). */
            'wallet' => $gifted ? ['apple_url' => null, 'google_url' => null] : app(WalletPassService::class)->links($this->resource),
            /** `owner` : mon Pass ; `shared_with_me` : partagé avec moi (même QR) ; `gifted` : Pass que j'ai offert (sans QR). */
            'ownership' => $role,
            'gift' => $this->gift($gifted),
            'sharing' => $this->sharing($role),
            /** Historique : motif (`null` si le Pass est à venir : `used`, `transferred`, `gifted` acheté pour quelqu'un, `cancelled`, `refunded`, `event_ended`), heures de scan, transfert que j'ai fait. */
            'history' => $this->history($viewer instanceof Customer ? $viewer : null),
            'transferable' => $isOwner && $this->isTransferable(),
            'cancellation' => $this->cancellation($role),
            'refund' => $this->refund ? [
                'reference' => $this->refund->reference,
                'amount' => $this->refund->amount,
                'retained' => $this->refund->retained_amount,
                'status' => $this->refund->status->value,
                'status_label' => $this->refund->status->label(),
            ] : null,
            'review' => [
                'sent' => $this->review()->exists(),
                'available' => app(ReviewService::class)->canReview($this->resource),
            ],
            'event' => [
                'id' => $this->event->id,
                'name' => $this->event->name,
                'starts_at' => $this->event->starts_at->toIso8601String(),
                'venue' => $this->event->venue->name,
            ],
            /** Arrêt où le spectateur montera (`null` : au point d'embarquement). Même QR, même prix. */
            'boarding_stop' => $this->boardingStop?->toApiArray(),
            /** Arrêts du trajet de ce Pass, au choix (`PUT /passes/{code}/stop`). */
            'stops' => $point->stops->map(fn (BoardingStop $stop) => $stop->toApiArray())->values()->all(),
            /** `true` : le détenteur (ou la personne avec qui il partage) peut encore choisir son arrêt. */
            'can_choose_stop' => ! $gifted && $point->stops->isNotEmpty() && $this->canChooseStop(),
            'outbound' => $this->includesOutbound() ? [
                'commune' => $point->commune,
                'place' => $point->place,
                'boarding_call_at' => $point->boardingCallAt()->toIso8601String(),
                'departure_at' => $point->departure_at->toIso8601String(),
                'scanned' => in_array($this->status, [PassStatus::OutboundUsed, PassStatus::Completed], true),
            ] : null,
            'return' => $this->includesReturn() ? [
                'departure_at' => $point->return_departure_at->toIso8601String(),
                'pickup_zone' => $pickup?->name,
                'scanned' => in_array($this->status, [PassStatus::ReturnUsed, PassStatus::Completed], true),
            ] : null,
        ];
    }

    /**
     * @return array{reason: string|null, reason_label: string|null, outbound_scanned_at: string|null, return_scanned_at: string|null, transferred_to: array{name: string|null, phone: string}|null, transferred_at: string|null}
     */
    private function history(?Customer $viewer): array
    {
        $reason = $viewer !== null ? $this->historyReasonFor($viewer) : null;
        $scanAt = fn (Segment $segment): ?string => $this->scans
            ->where('segment', $segment)->whereIn('result', [ScanResult::Green, ScanResult::Orange])->where('conflict', false)
            ->sortBy('scanned_at')->first()?->scanned_at?->toIso8601String();
        $transfer = $viewer !== null ? $this->transfers->where('from_customer_id', $viewer->id)->sortByDesc('id')->first() : null;
        $to = $reason === 'transferred' ? $transfer?->to : null;

        return [
            'reason' => $reason,
            'reason_label' => match ($reason) {
                'used' => 'Utilisé',
                'transferred' => 'Transféré',
                'gifted' => 'Offert',
                'cancelled' => 'Annulé',
                'refunded' => 'Remboursé',
                'event_ended' => 'Événement terminé',
                default => null,
            },
            'outbound_scanned_at' => $scanAt(Segment::Outbound),
            'return_scanned_at' => $scanAt(Segment::Return),
            'transferred_to' => $to === null ? null : ['name' => $to->fullName() !== '' ? $to->fullName() : null, 'phone' => $to->phone],
            'transferred_at' => $reason === 'transferred' ? $transfer?->created_at?->toIso8601String() : null,
        ];
    }

    /**
     * Annulation possible (SP-25) : montants et date limite selon les règles RG-18 et RG-19.
     *
     * @return array<string, mixed>
     */
    private function cancellation(string $role): array
    {
        $isOwner = $role === Pass::ROLE_OWNER;
        $quote = app(RefundPolicy::class)->quote($this->resource);

        return [
            'allowed' => $isOwner && $quote['allowed'],
            'reason' => $quote['reason']?->value,
            'paid' => $quote['paid'],
            'retained' => $quote['retained'],
            'refund_amount' => $quote['amount'],
            'deadline' => $quote['deadline']?->toIso8601String(),
            'message' => match ($role) {
                Pass::ROLE_OWNER => $quote['message'],
                Pass::ROLE_SHARED_WITH_ME => 'Seule la personne qui vous a partagé ce Pass peut l\'annuler.',
                default => 'Ce Pass appartient maintenant à la personne à qui vous l\'avez offert : elle seule peut l\'annuler.',
            },
        ];
    }

    /**
     * Cadeau : pour le détenteur (ou la personne qui le partage), qui le lui a offert, comment et quand ; pour la
     * personne qui l'a offert, à qui.
     *
     * @return array{received: bool, via: string|null, received_at: string|null, offered_by: array{name: string|null, phone: string}|null, offered_to: array{name: string|null, phone: string}|null}
     */
    private function gift(bool $gifted): array
    {
        $person = fn (?Customer $customer): ?array => $customer === null ? null : [
            'name' => $customer->fullName() !== '' ? $customer->fullName() : null,
            'phone' => $customer->phone,
        ];

        // Comment le détenteur l'a reçu : transfert après l'achat, ou acheté directement pour lui.
        $transfer = $gifted ? null : $this->transfers()->where('to_customer_id', $this->holder_id)->latest('id')->first();
        $offeredBy = $gifted ? null : $this->offeredBy();
        $via = match (true) {
            $offeredBy === null => null,
            $transfer !== null => 'transfer',
            default => 'purchase',
        };

        return [
            /** Pass reçu en cadeau : afficher un badge « Cadeau de … » dans la liste. */
            'received' => $offeredBy !== null,
            /** `transfer` : offert après l'achat (« Transféré par … ») ; `purchase` : acheté pour moi (« Offert par … ») ; `null` : pas un cadeau. */
            'via' => $via,
            /** Date à laquelle je l'ai reçu (transfert, ou paiement de la commande). */
            'received_at' => match ($via) {
                'transfer' => $transfer->created_at->toIso8601String(),
                'purchase' => $this->order->paid_at?->toIso8601String(),
                default => null,
            },
            'offered_by' => $person($offeredBy),
            'offered_to' => $gifted ? $person($this->holder) : null,
        ];
    }

    /**
     * Partage du Pass : pour le détenteur, avec qui il est partagé ; pour le destinataire, qui le partage.
     *
     * @return array<string, mixed>
     */
    private function sharing(string $role): array
    {
        $isOwner = $role === Pass::ROLE_OWNER;
        $person = fn (?Customer $customer): ?array => $customer === null ? null : [
            'name' => $customer->fullName() !== '' ? $customer->fullName() : null,
            'phone' => $customer->phone,
        ];

        return [
            'shareable' => $isOwner && $this->isShareable(),
            'shared' => $this->shared_with_id !== null && $role !== Pass::ROLE_GIFTED,
            'shared_with' => $isOwner ? $person($this->sharedWith) : null,
            'shared_by' => $role === Pass::ROLE_SHARED_WITH_ME ? $person($this->holder) : null,
            'shared_at' => $this->shared_at?->toIso8601String(),
        ];
    }
}
