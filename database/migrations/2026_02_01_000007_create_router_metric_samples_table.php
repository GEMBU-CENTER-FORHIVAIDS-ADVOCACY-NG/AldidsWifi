<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('router_metric_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('router_id')->constrained('routers')->cascadeOnDelete();
            $table->unsignedSmallInteger('cpu_load')->nullable();
            $table->decimal('memory_used_pct', 5, 2)->nullable();
            $table->unsignedBigInteger('memory_total')->nullable();
            $table->unsignedBigInteger('memory_free')->nullable();
            $table->unsignedBigInteger('rx_bytes')->nullable();
            $table->unsignedBigInteger('tx_bytes')->nullable();
            $table->timestamp('sampled_at');
            $table->timestamps();

            $table->index(['router_id', 'sampled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('router_metric_samples');
    }
};
