<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Arrêts d'un point de ramassage du catalogue : recopiés dans les points d'arrêt de l'événement qui le reprend.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pickup_point_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pickup_point_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->geography('location', 'point', 4326);
            $table->unsignedSmallInteger('minutes_after_departure');
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('needs_review')->default(false);
            $table->timestamps();

            $table->index(['pickup_point_id', 'position']);
        });

        Schema::table('boarding_points', function (Blueprint $table) {
            $table->foreignId('pickup_point_id')->nullable()->after('company_line_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('boarding_points', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pickup_point_id');
        });

        Schema::dropIfExists('pickup_point_stops');
    }
};
