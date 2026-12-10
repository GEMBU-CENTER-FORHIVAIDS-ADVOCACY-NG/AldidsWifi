<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Core domain schema (TODO section 3). Every tenant-owned table
     * carries team_id (the tenant). Team = tenant in this codebase.
     */
    public function up(): void
    {
        Schema::create('routers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->unique()->constrained('teams')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('host');
            $table->unsignedInteger('port')->default(443);
            $table->string('driver', 20)->default('rest');
            $table->string('username');
            // Encrypted at rest via model cast; never returned to the frontend.
            $table->text('password');
            $table->boolean('use_ssl')->default(true);
            $table->string('cert_fingerprint')->nullable();
            $table->string('version')->nullable();
            $table->string('identity')->nullable();
            $table->string('hotspot_dns_name')->nullable();
            $table->string('status', 20)->default('unknown')->index();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['host', 'port']);
        });

        Schema::create('router_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('router_id')->constrained('routers')->cascadeOnDelete();
            $table->string('type', 20); // export|state
            $table->longText('payload');
            $table->timestamp('taken_at')->nullable();
            $table->timestamps();
        });

        Schema::create('config_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('router_id')->constrained('routers')->cascadeOnDelete();
            $table->string('key', 64);
            $table->json('desired')->nullable();
            $table->string('status', 20)->default('missing');
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['router_id', 'key']);
        });

        Schema::create('config_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('router_id')->constrained('routers')->cascadeOnDelete();
            $table->string('type', 20); // scan|apply|sync
            $table->boolean('dry_run')->default(false);
            $table->json('diff')->nullable();
            $table->text('result')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('name');
            $table->decimal('price', 12, 2)->default(0);
            $table->char('currency', 3)->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->unsignedBigInteger('data_limit_bytes')->nullable();
            $table->string('rate_limit')->nullable();
            $table->unsignedSmallInteger('shared_users')->default(1);
            $table->unsignedSmallInteger('validity_days')->nullable();
            $table->string('router_profile_name');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['team_id', 'active']);
        });

        Schema::create('voucher_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('prefix')->nullable();
            $table->unsignedSmallInteger('code_length');
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('printed_count')->default(0);
            $table->timestamps();
        });

        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('voucher_batches')->nullOnDelete();
            $table->string('code');
            $table->string('password')->nullable();
            $table->string('status', 20)->default('unused')->index();
            $table->string('router_user_id')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('mac_address')->nullable()->index();
            $table->timestamp('printed_at')->nullable();
            $table->unsignedInteger('print_count')->default(0);
            $table->timestamps();

            $table->unique(['team_id', 'code']);
            $table->unique(['team_id', 'router_user_id']);
            $table->index(['team_id', 'status']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('phone')->nullable()->index();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('blacklisted')->default(false);
            $table->string('blacklist_reason')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'phone']);
        });

        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('opened_at');
            $table->decimal('opening_float', 12, 2)->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->decimal('expected_cash', 12, 2)->nullable();
            $table->decimal('counted_cash', 12, 2)->nullable();
            $table->decimal('variance', 12, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'cashier_id', 'closed_at']);
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('cash_shifts')->cascadeOnDelete();
            $table->string('type', 20); // payout|deposit|handover|expense
            $table->decimal('amount', 12, 2);
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('receipt_no')->nullable();
            $table->string('channel', 20)->index(); // portal|pos|reseller
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->char('currency', 3)->nullable();
            $table->foreignId('cashier_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('cash_shifts')->nullOnDelete();
            $table->foreignId('reseller_id')->nullable();
            $table->string('mac_address')->nullable();
            $table->string('ip', 45)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->string('reference')->nullable()->unique();
            $table->timestamps();

            $table->unique(['team_id', 'receipt_no']);
            $table->index(['team_id', 'created_at', 'status']);
            $table->index(['team_id', 'cashier_id']);
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->unsignedInteger('qty')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('line_total', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->string('method', 30)->index();
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('fee', 12, 2)->default(0);
            $table->string('status', 30)->default('pending')->index();
            $table->string('reference')->nullable()->unique();
            $table->string('gateway_ref')->nullable();
            $table->string('bank_name')->nullable();
            $table->string('depositor_name')->nullable();
            $table->string('proof_path')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'created_at', 'status']);
        });

        Schema::create('payment_gateways', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('provider', 30);
            $table->boolean('enabled')->default(false);
            $table->string('mode', 10)->default('test');
            $table->string('public_key')->nullable();
            // Encrypted at rest via model cast; masked, never sent to frontend.
            $table->text('secret_key')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->json('extra')->nullable();
            $table->timestamps();

            $table->unique(['team_id', 'provider']);
        });

        Schema::create('print_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 30);
            $table->json('layout')->nullable();
            $table->json('branding')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('voucher_batches')->nullOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('print_templates')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('voucher_count')->default(0);
            $table->timestamp('printed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('resellers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('commission_pct', 5, 2)->default(0);
            $table->decimal('wallet_balance', 12, 2)->default(0);
            $table->string('status', 20)->default('active');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('reseller_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('reseller_id')->constrained('resellers')->cascadeOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_after', 12, 2)->nullable();
            $table->string('reference')->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreign('reseller_id')->references('id')->on('resellers')->nullOnDelete();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('category');
            $table->decimal('amount', 12, 2);
            $table->date('date');
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('daily_sales_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->date('date');
            $table->string('channel', 20)->nullable();
            $table->string('method', 30)->nullable();
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->unsignedInteger('qty')->default(0);
            $table->decimal('gross', 12, 2)->default(0);
            $table->decimal('discounts', 12, 2)->default(0);
            $table->decimal('fees', 12, 2)->default(0);
            $table->decimal('net', 12, 2)->default(0);
            $table->timestamps();

            $table->index(['team_id', 'date']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('key', 128);
            $table->text('value')->nullable();
            $table->boolean('encrypted')->default(false);
            $table->timestamps();

            $table->unique(['team_id', 'key']);
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained('teams')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action')->index();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['team_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('daily_sales_summaries');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('reseller_transactions');
        Schema::dropIfExists('resellers');
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('print_templates');
        Schema::dropIfExists('payment_gateways');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('cash_shifts');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('vouchers');
        Schema::dropIfExists('voucher_batches');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('config_runs');
        Schema::dropIfExists('config_components');
        Schema::dropIfExists('router_snapshots');
        Schema::dropIfExists('routers');
    }
};
