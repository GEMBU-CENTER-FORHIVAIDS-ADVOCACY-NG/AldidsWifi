<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Last-synced usage from User Manager (download+upload bytes and
     * uptime), shown on the public ticket-status page.
     */
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->unsignedBigInteger('data_used_bytes')->default(0);
            $table->unsignedInteger('uptime_used_seconds')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropColumn(['data_used_bytes', 'uptime_used_seconds']);
        });
    }
};
