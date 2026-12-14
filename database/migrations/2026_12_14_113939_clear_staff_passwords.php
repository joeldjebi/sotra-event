<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le personnel de l'app pro (convoyeurs, techniciens) se connecte uniquement par code SMS : les mots de passe
 * existants sont effacés (colonnes conservées, inutilisées pour le personnel).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('staff')->update(['password' => null, 'must_change_password' => false, 'password_change_suggested' => false]);
    }

    public function down(): void
    {
        // Les mots de passe effacés ne peuvent pas être restaurés.
    }
};
