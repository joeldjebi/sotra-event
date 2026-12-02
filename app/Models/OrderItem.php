<?php

namespace App\Models;

use App\Enums\Offer;
use App\Enums\PassType;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ligne d'une commande : un point de montée (et un arrêt, facultatif), une offre, un type de Pass, une quantité,
 * avec ses montants unitaires figés (prix, frais de paiement, commission, part de la compagnie).
 *
 * @property int $id
 * @property int $order_id
 * @property int $boarding_point_id
 * @property int|null $boarding_stop_id
 * @property Offer $offer
 * @property PassType $pass_type
 * @property int $quantity
 * @property int $unit_price
 * @property int $unit_fee
 * @property int $unit_commission
 * @property int $unit_company_amount
 * @property int $subtotal
 * @property-read Order $order
 * @property-read BoardingPoint $boardingPoint
 * @property-read BoardingStop|null $boardingStop
 */
#[Fillable(['order_id', 'boarding_point_id', 'boarding_stop_id', 'offer', 'pass_type', 'quantity', 'unit_price', 'unit_fee', 'unit_commission', 'unit_company_amount', 'subtotal'])]
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'offer' => Offer::class,
            'pass_type' => PassType::class,
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'unit_fee' => 'integer',
            'unit_commission' => 'integer',
            'unit_company_amount' => 'integer',
            'subtotal' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<BoardingPoint, $this>
     */
    public function boardingPoint(): BelongsTo
    {
        return $this->belongsTo(BoardingPoint::class);
    }

    /**
     * @return BelongsTo<BoardingStop, $this>
     */
    public function boardingStop(): BelongsTo
    {
        return $this->belongsTo(BoardingStop::class);
    }

    /**
     * « 2 × Premium aller-retour · Yopougon »
     */
    public function label(): string
    {
        return "{$this->quantity} × {$this->offer->label()} ".mb_strtolower($this->pass_type->label()).' · '.$this->boardingPoint->commune;
    }
}
