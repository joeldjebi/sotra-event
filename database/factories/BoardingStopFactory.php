<?php

namespace Database\Factories;

use App\Models\BoardingStop;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BoardingStop>
 */
class BoardingStopFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Carrefour '.fake()->lastName(),
            'location' => Point::makeGeodetic(5.33 + fake()->randomFloat(3, 0, 0.05), -4.03 + fake()->randomFloat(3, 0, 0.05)),
            'minutes_after_departure' => fake()->numberBetween(5, 25),
            'position' => 1,
        ];
    }
}
