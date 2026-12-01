<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étapes du trajet signalées par le convoyeur : départ du dépôt (vers le point de montée) et arrivée au point
 * (embarquement), en plus du départ et de l'arrivée existants. Chaque étape notifie les passagers concernés une
 * seule fois (mission_notifications).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('missions', function (Blueprint $table) {
            $table->timestamp('left_depot_at')->nullable()->after('planned_departure_at');
            $table->timestamp('at_stop_at')->nullable()->after('left_depot_at');
        });

        Schema::create('mission_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mission_id')->constrained()->cascadeOnDelete();
            $table->string('step', 20);
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['mission_id', 'step', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mission_notifications');

        Schema::table('missions', function (Blueprint $table) {
            $table->dropColumn(['left_depot_at', 'at_stop_at']);
        });
    }
};
