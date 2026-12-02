<?php

namespace Database\Factories;

use App\Enums\Offer;
use App\Enums\PassType;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Les lignes réalistes se créent avec leur commande par l'action CreateOrder ; cette factory sert aux cas limites.
 *
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'offer' => Offer::Standard,
            'pass_type' => PassType::RoundTrip,
            'quantity' => 1,
            'unit_price' => 3000,
            'unit_fee' => 60,
            'unit_commission' => 300,
            'unit_company_amount' => 2700,
            'subtotal' => 3000,
        ];
    }
}
