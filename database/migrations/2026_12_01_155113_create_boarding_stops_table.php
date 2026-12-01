<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Points d'arrêt (facultatifs) d'un point d'embarquement : arrêts du bus entre le point et le lieu de l'événement.
 * Même prix que le point ; le spectateur peut indiquer celui où il montera (passes.boarding_stop_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boarding_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('boarding_point_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->geography('location', 'point', 4326);
            $table->unsignedSmallInteger('minutes_after_departure');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['boarding_point_id', 'position']);
        });

        Schema::table('passes', function (Blueprint $table) {
            $table->foreignId('boarding_stop_id')->nullable()->after('boarding_point_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('passes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('boarding_stop_id');
        });

        Schema::dropIfExists('boarding_stops');
    }
};
