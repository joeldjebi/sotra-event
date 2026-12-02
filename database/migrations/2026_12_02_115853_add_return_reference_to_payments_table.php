<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Référence de transaction reçue au retour de la page de paiement (FineoPay `reference`) : indice pour relire le
 * statut chez l'agrégateur, jamais une preuve de paiement (elle vient du navigateur).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('return_reference', 64)->nullable()->after('operator_reference');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('return_reference');
        });
    }
};
