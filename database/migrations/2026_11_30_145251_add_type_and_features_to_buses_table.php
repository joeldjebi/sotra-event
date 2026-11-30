<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flotte : type de véhicule, équipements (climatisation, accès PMR…), marque, modèle et année.
 * Les bus existants sont rangés en « Bus standard », sans équipement déclaré.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buses', function (Blueprint $table) {
            $table->string('type', 20)->default('standard')->after('category');
            $table->json('features')->default('[]')->after('type');
            $table->string('brand', 40)->nullable()->after('features');
            $table->string('model', 40)->nullable()->after('brand');
            $table->unsignedSmallInteger('year')->nullable()->after('model');
        });
    }

    public function down(): void
    {
        Schema::table('buses', function (Blueprint $table) {
            $table->dropColumn(['type', 'features', 'brand', 'model', 'year']);
        });
    }
};
