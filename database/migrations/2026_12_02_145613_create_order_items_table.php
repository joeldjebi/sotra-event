<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lignes d'une commande : plusieurs Pass de types, offres et points de montée différents dans une seule commande.
 * Chaque ligne fige son prix unitaire, ses frais, sa commission et la part de la compagnie. Les commandes existantes
 * deviennent une commande à une ligne. Les colonnes offre, type et point de la commande gardent la première ligne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('boarding_point_id')->constrained()->restrictOnDelete();
            $table->foreignId('boarding_stop_id')->nullable()->constrained()->nullOnDelete();
            $table->string('offer');
            $table->string('pass_type');
            $table->unsignedSmallInteger('quantity');
            $table->unsignedInteger('unit_price');
            $table->unsignedInteger('unit_fee');
            $table->unsignedInteger('unit_commission');
            $table->unsignedInteger('unit_company_amount');
            $table->unsignedInteger('subtotal');
            $table->timestamps();

            $table->index(['order_id']);
        });

        // Commandes existantes : une ligne chacune (montants unitaires lus sur leurs Pass).
        DB::statement(<<<'SQL'
            insert into order_items (order_id, boarding_point_id, boarding_stop_id, offer, pass_type, quantity, unit_price, unit_fee, unit_commission, unit_company_amount, subtotal, created_at, updated_at)
            select o.id, o.boarding_point_id,
                   (select p.boarding_stop_id from passes p where p.order_id = o.id order by p.id limit 1),
                   o.offer, o.pass_type, o.quantity, o.unit_price,
                   coalesce((select p.fee_amount from passes p where p.order_id = o.id order by p.id limit 1), 0),
                   coalesce((select p.commission_amount from passes p where p.order_id = o.id order by p.id limit 1), 0),
                   coalesce((select p.company_amount from passes p where p.order_id = o.id order by p.id limit 1), o.unit_price),
                   o.subtotal, o.created_at, o.updated_at
            from orders o
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
