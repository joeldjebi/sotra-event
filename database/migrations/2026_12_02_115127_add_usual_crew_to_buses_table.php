<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Équipage habituel de chaque bus (chauffeur et convoyeur) : il suit le bus quand la compagnie l'affecte à un départ.
 * Un convoyeur (ou un chauffeur) n'est l'équipage habituel que d'un seul bus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buses', function (Blueprint $table) {
            $table->foreignId('driver_id')->nullable()->after('depot_id')->unique()->constrained('staff')->nullOnDelete();
            $table->foreignId('conveyor_id')->nullable()->after('driver_id')->unique()->constrained('staff')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('buses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('conveyor_id');
            $table->dropConstrainedForeignId('driver_id');
        });
    }
};
