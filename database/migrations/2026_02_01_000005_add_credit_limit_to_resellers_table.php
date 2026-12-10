<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reseller credit limit: how far below zero the wallet may go
     * (0 = prepaid only, balance must cover every purchase).
     */
    public function up(): void
    {
        Schema::table('resellers', function (Blueprint $table) {
            $table->decimal('credit_limit', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('resellers', function (Blueprint $table) {
            $table->dropColumn('credit_limit');
        });
    }
};
