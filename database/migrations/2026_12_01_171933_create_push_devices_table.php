<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Téléphones qui reçoivent les notifications push (Firebase Cloud Messaging) : un jeton FCM par installation de
 * l'app spectateur ou de l'app pro, rattaché au spectateur ou au membre du personnel connecté, et au jeton d'accès
 * de la session (supprimé à la déconnexion).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_devices', function (Blueprint $table) {
            $table->id();
            $table->morphs('owner');
            $table->string('token', 512)->unique();
            $table->string('platform', 10);
            $table->foreignId('personal_access_token_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_devices');
    }
};
