<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partage d'un Pass : le détenteur le garde et une autre personne (par son numéro) le voit aussi dans ses Pass,
 * avec le même QR. Le destinataire sans compte reçoit un compte en attente, qu'il retrouve en se connectant
 * avec ce numéro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('passes', function (Blueprint $table) {
            $table->foreignId('shared_with_id')->nullable()->after('holder_id')->constrained('customers')->nullOnDelete();
            $table->timestamp('shared_at')->nullable()->after('shared_with_id');
        });
    }

    public function down(): void
    {
        Schema::table('passes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shared_with_id');
            $table->dropColumn('shared_at');
        });
    }
};
