<?php

namespace Database\Factories;

use App\Models\PickupPoint;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PickupPoint>
 */
class PickupPointFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'commune_code' => 'ABO',
            'name' => 'Gare '.fake()->lastName(),
            'location' => Point::makeGeodetic(5.41 + fake()->randomFloat(3, 0, 0.02), -4.02 + fake()->randomFloat(3, 0, 0.02)),
            'venue_id' => null,
            'travel_minutes' => null,
            'is_main' => false,
        ];
    }

    public function main(): static
    {
        return $this->state(['is_main' => true]);
    }
}
