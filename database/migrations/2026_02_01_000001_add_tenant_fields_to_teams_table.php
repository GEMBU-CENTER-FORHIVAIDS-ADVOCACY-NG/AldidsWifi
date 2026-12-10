<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Team is a tenant: one business/site (and, by schema, one router).
     * These columns carry the per-tenant fields from the TODO section 2.1.
     */
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->string('status', 20)->default('active')->index();
            $table->char('currency', 3)->default('NGN');
            $table->string('timezone', 64)->default('Africa/Lagos');
            $table->string('locale', 16)->default('en');
            $table->string('logo_path')->nullable();
            $table->json('settings')->nullable();
            $table->json('limits')->nullable();
            $table->unsignedBigInteger('receipt_counter')->default(0);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_platform_admin')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn([
                'status', 'currency', 'timezone', 'locale', 'logo_path',
                'settings', 'limits', 'receipt_counter',
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_platform_admin');
        });
    }
};
