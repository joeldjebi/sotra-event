<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([RolesAndPermissionsSeeder::class, AbidjanPickupPointsSeeder::class]);

        if (app()->environment(['local', 'staging', 'testing'])) {
            $this->call([DemoSeeder::class, DemoEventsSeeder::class]);
        }
    }
}
