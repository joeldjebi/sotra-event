<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compte spectateur désactivé par la console (fraude, abus, demande du titulaire) : plus aucune connexion (app et
 * site), sessions coupées. Réactivable ; distinct de la suppression (anonymized_at), qui est définitive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('disabled_at')->nullable()->after('anonymized_at');
            $table->string('disabled_reason', 300)->nullable()->after('disabled_at');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['disabled_at', 'disabled_reason']);
        });
    }
};
