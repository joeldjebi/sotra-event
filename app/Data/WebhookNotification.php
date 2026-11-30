<?php

namespace App\Data;

use App\Enums\PaymentStatus;

/**
 * Notification de paiement reçue de l'agrégateur, signature déjà vérifiée.
 *
 * @phpstan-type Payload array<string, mixed>
 */
final readonly class WebhookNotification
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $eventId,
        public string $reference,
        public PaymentStatus $status,
        public array $payload,
        public ?string $failureReason = null,
        /** Montant annoncé par l'agrégateur : comparé à celui du paiement avant de l'appliquer. */
        public ?int $amount = null,
        /** Référence de la transaction chez l'agrégateur, gardée pour le support. */
        public ?string $operatorReference = null,
    ) {}
}
