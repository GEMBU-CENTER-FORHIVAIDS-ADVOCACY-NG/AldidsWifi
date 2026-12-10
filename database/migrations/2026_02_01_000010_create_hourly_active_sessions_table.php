<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hourly_active_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('router_id')->constrained('routers')->cascadeOnDelete();
            $table->timestamp('hour');
            $table->unsignedInteger('active_count')->default(0);
            $table->timestamps();

            $table->unique(['team_id', 'router_id', 'hour']);
            $table->index(['team_id', 'hour']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hourly_active_sessions');
    }
};
