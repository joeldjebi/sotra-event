<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Réglages des offres (Standard, Premium, Gold) gérés par l'admin : nom affiché, description, ordre et activation.
 * Les codes restent fixes ; ces réglages ne changent que la présentation et la disponibilité des offres.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offer_settings', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 40);
            $table->string('description', 160);
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        $offers = [
            ['standard', 'Standard', 'Trajet direct, sans correspondance'],
            ['premium', 'Premium', 'Plus de confort à bord'],
            ['gold', 'Gold', 'Haut de gamme, places réservées'],
        ];

        foreach ($offers as $position => [$code, $name, $description]) {
            DB::table('offer_settings')->insert([
                'code' => $code,
                'name' => $name,
                'description' => $description,
                'position' => $position + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('offer_settings');
    }
};
