<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paiement par page hébergée (FineoPay) : lien de paiement à rouvrir si le spectateur revient, et référence de la
 * transaction chez l'agrégateur, pour le support et les remboursements manuels.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->text('checkout_url')->nullable()->after('msisdn');
            $table->string('operator_reference', 100)->nullable()->after('checkout_url');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['checkout_url', 'operator_reference']);
        });
    }
};
