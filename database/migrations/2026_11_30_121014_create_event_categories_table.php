<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catégories d'événements (concert, football, festival…), gérées par l'admin. Chaque événement en a une :
 * les événements existants sont rangés dans « Autre », à reclasser depuis l'admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        $categories = ['Concert', 'Football', 'Festival', 'Spectacle', 'Conférence', 'Autre'];

        foreach ($categories as $position => $name) {
            DB::table('event_categories')->insert([
                'name' => $name,
                'slug' => str($name)->slug()->toString(),
                'position' => $position + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('event_category_id')->nullable()->after('name')->constrained()->restrictOnDelete();
        });

        DB::table('events')->update(['event_category_id' => DB::table('event_categories')->where('slug', 'autre')->value('id')]);

        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('event_category_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('event_category_id');
        });

        Schema::dropIfExists('event_categories');
    }
};
