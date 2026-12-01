<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QR tournant (NF-02) : secret TOTP propre à chaque Pass (20 octets, en hexadécimal), renouvelé quand le Pass
 * est offert. Les Pass existants en reçoivent un.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('passes', function (Blueprint $table) {
            $table->string('qr_secret', 40)->nullable()->after('token_version');
        });

        DB::table('passes')->whereNull('qr_secret')->orderBy('id')->lazyById()->each(function (object $pass): void {
            DB::table('passes')->where('id', $pass->id)->update(['qr_secret' => bin2hex(random_bytes(20))]);
        });
    }

    public function down(): void
    {
        Schema::table('passes', function (Blueprint $table) {
            $table->dropColumn('qr_secret');
        });
    }
};
