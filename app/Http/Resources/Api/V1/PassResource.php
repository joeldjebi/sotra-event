<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\DropZoneUsage;
use App\Enums\PassStatus;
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
        $isOwner = ! $viewer instanceof Customer || $this->holder_id === $viewer->id;

        return [
            'code' => $this->code,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'offer' => $this->offer->value,
            'offer_label' => $this->offer->label(),
            'pass_type' => $this->pass_type->value,
            'pass_type_label' => $this->pass_type->label(),
            'qr_token' => $this->status === PassStatus::Valid || $this->status === PassStatus::OutboundUsed || $this->status === PassStatus::ReturnUsed
                ? app(PassTokenService::class)->sign($this->resource) : null,
            'public_url' => $this->code ? PassNotifier::publicUrl($this->resource) : null,
            /** Ajout au wallet du téléphone (`null` : Pass sans QR valide ou wallet non configuré). */
            'wallet' => app(WalletPassService::class)->links($this->resource),
            /** `owner` : mon Pass ; `shared_with_me` : Pass qu'un autre spectateur partage avec moi (même QR). */
            'ownership' => $isOwner ? 'owner' : 'shared_with_me',
            'sharing' => $this->sharing($isOwner),
            'transferable' => $isOwner && $this->isTransferable(),
            'cancellation' => $this->cancellation($isOwner),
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
     * Annulation possible (SP-25) : montants et date limite selon les règles RG-18 et RG-19.
     *
     * @return array<string, mixed>
     */
    private function cancellation(bool $isOwner): array
    {
        $quote = app(RefundPolicy::class)->quote($this->resource);

        return [
            'allowed' => $isOwner && $quote['allowed'],
            'reason' => $quote['reason']?->value,
            'paid' => $quote['paid'],
            'retained' => $quote['retained'],
            'refund_amount' => $quote['amount'],
            'deadline' => $quote['deadline']?->toIso8601String(),
            'message' => $isOwner ? $quote['message'] : 'Seule la personne qui vous a partagé ce Pass peut l\'annuler.',
        ];
    }

    /**
     * Partage du Pass : pour le détenteur, avec qui il est partagé ; pour le destinataire, qui le partage.
     *
     * @return array<string, mixed>
     */
    private function sharing(bool $isOwner): array
    {
        $person = fn (?Customer $customer): ?array => $customer === null ? null : [
            'name' => $customer->fullName() !== '' ? $customer->fullName() : null,
            'phone' => $customer->phone,
        ];

        return [
            'shareable' => $isOwner && $this->isShareable(),
            'shared' => $this->shared_with_id !== null,
            'shared_with' => $isOwner ? $person($this->sharedWith) : null,
            'shared_by' => $isOwner ? null : $person($this->holder),
            'shared_at' => $this->shared_at?->toIso8601String(),
        ];
    }
}
