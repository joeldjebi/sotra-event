<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Personnel de l'app pro : mot de passe fixé par la compagnie (8 chiffres) et envoyé par SMS ; le changer à la
 * première connexion est proposé, plus imposé. Historique des affectations des missions (bus, chauffeur,
 * convoyeur, terminal), qui peuvent changer au cours de la journée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->boolean('password_change_suggested')->default(false)->after('must_change_password');
        });

        DB::table('staff')->where('must_change_password', true)->update(['must_change_password' => false, 'password_change_suggested' => true]);

        Schema::create('mission_assignment_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mission_id')->constrained()->cascadeOnDelete();
            $table->string('field', 20);
            $table->unsignedBigInteger('previous_id')->nullable();
            $table->unsignedBigInteger('new_id')->nullable();
            $table->string('previous_label')->nullable();
            $table->string('new_label')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at');

            $table->index(['mission_id', 'created_at']);
            $table->index(['field', 'new_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mission_assignment_changes');

        Schema::table('staff', function (Blueprint $table) {
            $table->dropColumn('password_change_suggested');
        });
    }
};
