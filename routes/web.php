<?php

use App\Http\Controllers\Customers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Payments\GatewayController;
use App\Http\Controllers\Payments\PaymentsController;
use App\Http\Controllers\Plans\PlanController;
use App\Http\Controllers\Platform\TenantController as PlatformTenantController;
use App\Http\Controllers\Portal\PortalController;
use App\Http\Controllers\Portal\WebhookController;
use App\Http\Controllers\Pos\PosController;
use App\Http\Controllers\Printing\PrintTemplateController;
use App\Http\Controllers\Reports\AuditLogController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Resellers\ResellerController;
use App\Http\Controllers\Resellers\ResellerPortalController;
use App\Http\Controllers\Router\RouterController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Vouchers\VoucherController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// OTP email verification (code entry on the Fortify verification prompt)
Route::middleware(['auth'])->post('email/verification-otp', [\App\Http\Controllers\Auth\EmailOtpVerificationController::class, 'store'])
    ->name('verification.otp')
    ->middleware('throttle:6,1');

// Public tenant logo (branding on portal + print views)
Route::get('logos/{tenant}', [TeamController::class, 'showLogo'])->name('teams.logo.show');

// Public tenant portal (tenant-aware, throttled writes)
Route::prefix('p/{tenant}')->group(function () {
    Route::get('/', [PortalController::class, 'show'])->name('portal.show');
    Route::post('/purchase', [PortalController::class, 'purchase'])->name('portal.purchase')->middleware('throttle:10,1');
    Route::get('/payment/callback', [PortalController::class, 'callback'])->name('portal.callback');
    Route::post('/recover', [PortalController::class, 'recover'])->name('portal.recover')->middleware('throttle:10,1');
    Route::get('/status', [PortalController::class, 'status'])->name('portal.status')->middleware('throttle:30,1');
});

// Gateway webhooks (tenant-scoped URL; signature validated in controller)
Route::post('webhooks/{tenant}/{provider}', WebhookController::class)->name('webhooks.gateway');

// Platform (super admin) console
Route::middleware(['auth', 'verified'])->post('platform/impersonation/stop', [PlatformTenantController::class, 'stopImpersonation'])->name('platform.impersonation.stop');

Route::middleware(['auth', 'verified', 'platform', 'admin-network'])->prefix('platform')->group(function () {
    Route::get('tenants', [PlatformTenantController::class, 'index'])->name('platform.tenants.index');
    Route::get('tenants/create', [PlatformTenantController::class, 'create'])->name('platform.tenants.create');
    Route::post('tenants', [PlatformTenantController::class, 'store'])->name('platform.tenants.store');
    Route::post('impersonate/{user}', [PlatformTenantController::class, 'impersonate'])->name('platform.impersonate');
    Route::patch('tenants/{tenant}', [PlatformTenantController::class, 'updateStatus'])->name('platform.tenants.update');
    Route::get('tenants/{tenant}/edit', [PlatformTenantController::class, 'edit'])->name('platform.tenants.edit');
    Route::patch('tenants/{tenant}/details', [PlatformTenantController::class, 'updateDetails'])->name('platform.tenants.update-details');
    Route::delete('tenants/{tenant}', [PlatformTenantController::class, 'destroy'])->name('platform.tenants.destroy');
    Route::get('settings', [PlatformTenantController::class, 'settingsEdit'])->name('platform.settings.edit');
    Route::patch('settings', [PlatformTenantController::class, 'settingsUpdate'])->name('platform.settings.update');
});

// Tenant admin (team = tenant), scoped by {current_team} slug
Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', 'admin-network', EnsureTeamMembership::class])
    ->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');

        // Plans
        Route::get('plans', [PlanController::class, 'index'])->name('plans.index');
        Route::post('plans', [PlanController::class, 'store'])->name('plans.store');
        Route::patch('plans/{plan}', [PlanController::class, 'update'])->name('plans.update');
        Route::delete('plans/{plan}', [PlanController::class, 'destroy'])->name('plans.destroy');

        // Vouchers & printing
        Route::get('vouchers', [VoucherController::class, 'index'])->name('vouchers.index');
        Route::post('vouchers', [VoucherController::class, 'store'])->name('vouchers.store');
        Route::get('vouchers/print', [VoucherController::class, 'print'])->name('vouchers.print');
        Route::get('vouchers/print.pdf', [VoucherController::class, 'pdf'])->name('vouchers.pdf');
        Route::post('vouchers/pdf-jobs', [VoucherController::class, 'storePdfJob'])->name('vouchers.pdf-jobs.store');
        Route::get('vouchers/pdf-jobs/{job}/status', [VoucherController::class, 'pdfJobStatus'])->name('vouchers.pdf-jobs.status');
        Route::get('vouchers/pdf-jobs/{job}/download', [VoucherController::class, 'downloadPdfJob'])->name('vouchers.pdf-jobs.download');
        Route::post('vouchers/escpos-print', [VoucherController::class, 'escPosPrint'])->name('vouchers.escpos-print');
        Route::patch('vouchers/{voucher}/disable', [VoucherController::class, 'disable'])->name('vouchers.disable');
        Route::post('vouchers/{voucher}/extend', [VoucherController::class, 'extend'])->name('vouchers.extend');
        Route::delete('vouchers/{voucher}', [VoucherController::class, 'destroy'])->name('vouchers.destroy');

        // Print templates (editor + per-tenant default)
        Route::get('print-templates', [PrintTemplateController::class, 'index'])->name('print-templates.index');
        Route::post('print-templates', [PrintTemplateController::class, 'store'])->name('print-templates.store');
        Route::patch('print-templates/{template}', [PrintTemplateController::class, 'update'])->name('print-templates.update');
        Route::post('print-templates/{template}/default', [PrintTemplateController::class, 'setDefault'])->name('print-templates.default');
        Route::delete('print-templates/{template}', [PrintTemplateController::class, 'destroy'])->name('print-templates.destroy');
        Route::post('print-templates/printer', [PrintTemplateController::class, 'updatePrinter'])->name('print-templates.printer.update');
        Route::post('print-templates/printer/test', [PrintTemplateController::class, 'testPrinter'])->name('print-templates.printer.test')->middleware('throttle:5,1');

        // POS & shifts
        Route::get('pos', [PosController::class, 'index'])->name('pos.index');
        Route::post('pos/sales', [PosController::class, 'store'])->name('pos.sales.store');
        Route::get('pos/sales/{sale}/print', [PosController::class, 'salePrint'])->name('pos.sales.print');
        Route::post('pos/sales/{sale}/escpos-print', [PosController::class, 'escPosSalePrint'])->name('pos.sales.escpos-print');
        Route::get('pos/customers/lookup', [PosController::class, 'lookup'])->name('pos.customers.lookup');
        Route::get('pos/proofs/{payment}', [PosController::class, 'showProof'])->name('pos.proofs.show');
        Route::get('pos/shifts/{shift}/report', [PosController::class, 'shiftReport'])->name('pos.shifts.report');
        Route::post('pos/shifts/open', [PosController::class, 'openShift'])->name('pos.shifts.open');
        Route::post('pos/shifts/{shift}/close', [PosController::class, 'closeShift'])->name('pos.shifts.close');
        Route::post('pos/shifts/{shift}/movements', [PosController::class, 'movement'])->name('pos.shifts.movements.store');
        Route::post('pos/payments/{payment}/confirm', [PosController::class, 'confirmPayment'])->name('pos.payments.confirm');
        Route::post('pos/payments/{payment}/reject', [PosController::class, 'rejectPayment'])->name('pos.payments.reject');
        Route::post('pos/sales/{sale}/void', [PosController::class, 'voidSale'])->name('pos.sales.void');

        // Router
        Route::get('router', [RouterController::class, 'index'])->name('router.index');
        Route::post('router', [RouterController::class, 'store'])->name('router.store');
        Route::post('router/test', [RouterController::class, 'testConnection'])->name('router.test');
        Route::post('router/disconnect', [RouterController::class, 'disconnect'])->name('router.disconnect');
        Route::post('router/reconnect', [RouterController::class, 'reconnect'])->name('router.reconnect');
        Route::delete('router', [RouterController::class, 'remove'])->name('router.destroy');
        Route::post('router/scan', [RouterController::class, 'scan'])->name('router.scan');
        Route::post('router/resync', [RouterController::class, 'resync'])->name('router.resync');
        Route::post('router/sessions/kick', [RouterController::class, 'kickSession'])->name('router.sessions.kick');
        Route::post('router/import', [RouterController::class, 'import'])->name('router.import');
        Route::post('router/repair', [RouterController::class, 'repair'])->name('router.repair');
        Route::post('router/rollback/{snapshot}', [RouterController::class, 'rollback'])->name('router.rollback');
        Route::get('router/snapshots/{snapshot}/download', [RouterController::class, 'downloadSnapshot'])->name('router.snapshots.download');
        Route::get('router/runs', [RouterController::class, 'runs'])->name('router.runs');
        Route::get('router/login-page', [RouterController::class, 'loginPage'])->name('router.login-page');
        Route::get('router/fallback-pages', [RouterController::class, 'fallbackPages'])->name('router.fallback-pages');
        Route::post('router/apply', [RouterController::class, 'apply'])->name('router.apply');
        Route::post('router/bootstrap', [RouterController::class, 'bootstrap'])->name('router.bootstrap');

        // Payment gateways (per tenant)
        Route::get('payments/gateways', [GatewayController::class, 'index'])->name('gateways.index');
        Route::patch('payments/gateways/{provider}', [GatewayController::class, 'update'])->name('gateways.update');
        Route::post('payments/gateways/{provider}/test', [GatewayController::class, 'test'])->name('gateways.test');

        // Payments admin (list + manual tools)
        Route::get('payments', [PaymentsController::class, 'index'])->name('payments.index');
        Route::post('payments/{payment}/reverify', [PaymentsController::class, 'reverify'])->name('payments.reverify');
        Route::post('payments/{sale}/mark-paid', [PaymentsController::class, 'markPaid'])->name('payments.mark-paid');

        // Customers (search, history, blacklist)
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        Route::patch('customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');

        // Resellers (admin managed + self-service portal)
        Route::get('resellers', [ResellerController::class, 'index'])->name('resellers.index');
        Route::post('resellers', [ResellerController::class, 'store'])->name('resellers.store');
        Route::patch('resellers/{reseller}', [ResellerController::class, 'update'])->name('resellers.update');
        Route::post('resellers/{reseller}/topup', [ResellerController::class, 'topup'])->name('resellers.topup');
        Route::post('resellers/{reseller}/payout', [ResellerController::class, 'payout'])->name('resellers.payout');
        Route::get('resellers/{reseller}/statement', [ResellerController::class, 'statement'])->name('resellers.statement');
        Route::get('reseller', [ResellerPortalController::class, 'portal'])->name('reseller.portal');
        Route::post('reseller/sell', [ResellerPortalController::class, 'sell'])->name('reseller.sell');

        // Audit log (dedicated browser over activity_logs)
        Route::get('audit-log/export', [AuditLogController::class, 'export'])->name('audit-log.export');
        Route::get('audit-log', [AuditLogController::class, 'index'])->name('audit-log.index');

        // Reports
        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::post('reports/presets', [ReportController::class, 'storePreset'])->name('reports.presets.store');
        Route::post('reports/email-settings', [ReportController::class, 'emailSettings'])->name('reports.email-settings.update');
        Route::delete('reports/presets/{name}', [ReportController::class, 'destroyPreset'])->name('reports.presets.destroy');
        Route::get('reports/export', [ReportController::class, 'export'])->name('reports.export');
        Route::get('reports/{report}/export', [ReportController::class, 'exportReport'])->name('reports.export.report');
        Route::get('reports/{report}/print', [ReportController::class, 'printReport'])->name('reports.print');
    });

Route::middleware(['auth'])->group(function () {
    Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');
});

require __DIR__.'/settings.php';
