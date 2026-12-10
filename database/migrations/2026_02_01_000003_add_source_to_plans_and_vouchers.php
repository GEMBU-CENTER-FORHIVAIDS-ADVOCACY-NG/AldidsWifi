<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a plan/voucher came from: app (created here), hotspot
     * (imported local hotspot profile/user), userman (imported
     * User Manager/RADIUS profile/user on RouterOS v6).
     */
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('source', 20)->default('app')->index();
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('source', 20)->default('app');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('source');
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
