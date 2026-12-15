<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalogue des points de ramassage (géré par l'admin) : plusieurs par commune, repris dans un événement
 * (étape 2) avec leur position, leur durée de trajet et leurs arrêts. Réservable à un lieu d'événement.
 * « needs_review » : position importée non trouvée sur OpenStreetMap, à placer par l'admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pickup_points', function (Blueprint $table) {
            $table->id();
            $table->string('commune_code', 8);
            $table->string('name');
            $table->geography('location', 'point', 4326);
            $table->foreignId('venue_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('travel_minutes')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('needs_review')->default(false);
            $table->timestamps();

            $table->index(['commune_code', 'is_main']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pickup_points');
    }
};
