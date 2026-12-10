<?php

namespace App\Http\Controllers\Portal;

use App\Enums\GatewayProvider;
use App\Enums\PaymentMethod;
use App\Enums\SaleChannel;
use App\Enums\SaleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\StartPurchaseRequest;
use App\Models\Customer;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Router;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Team;
use App\Models\TenantSetting;
use App\Models\Voucher;
use App\Payments\PaymentGatewayFactory;
use App\Services\PaymentCompletionService;
use App\Support\PortalToken;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Public tenant portal: /p/{tenant}
 * Strategy A (router login.html redirects here with mac/ip/link-login/
 * link-orig + signed token). Voucher login posts straight to the
 * router's link-login; online purchase uses redirect checkout.
 */
class PortalController extends Controller
{
    public function show(Request $request, string $tenant, PortalToken $tokens, TenantContext $context): Response
    {
        $team = Team::where('slug', $tenant)->firstOrFail();
        $context->set($team);

        $payload = $request->filled('portal_token')
            ? $tokens->verify((string) $request->query('portal_token'), $team->id)
            : null;

        $router = Router::query()->where('team_id', $team->id)->first();
        $linkLoginValid = true;

        if ($request->filled('link_login')) {
            $linkLoginValid = $tokens->linkLoginMatchesTenant(
                (string) $request->query('link_login'),
                $router?->hotspot_dns_name,
                $router?->host,
            );
        }

        $gateways = PaymentGateway::query()
            ->where('team_id', $team->id)
            ->where('enabled', true)
            ->get(['provider', 'extra'])
            ->sortByDesc(fn (PaymentGateway $g) => (bool) data_get($g->extra, 'is_default', false))
            ->pluck('provider')
            ->map(fn ($provider) => $provider->value);

        return Inertia::render('portal/index', [
            'tenant' => [
                'name' => $team->name,
                'slug' => $team->slug,
                'currency' => $team->currency,
                'suspended' => $team->isSuspended(),
                'welcomeText' => $team->setting('portal_welcome'),
                'supportPhone' => $team->setting('support_phone'),
                'footer' => $team->setting('receipt_footer'),
                'offlinePaymentEnabled' => (bool) $team->setting('portal_offline_payment', false),
                'bankDetails' => $team->setting('bank_details'),
            ],
            'plans' => $team->isSuspended() ? [] : Plan::query()
                ->where('team_id', $team->id)
                ->where('active', true)
                ->orderBy('sort')->orderBy('name')
                ->get()
                ->map(fn (Plan $plan) => [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'price' => $plan->price,
                    'currency' => $plan->currency ?? $team->currency,
                    'durationMinutes' => $plan->duration_minutes,
                    'dataLimitBytes' => $plan->data_limit_bytes,
                    'rateLimit' => $plan->rate_limit,
                    'validityDays' => $plan->validity_days,
                ]),
            'gateways' => $gateways->values(),
            // Never offer a login POST to an unvalidated host (open-redirect guard).
            'linkLogin' => $linkLoginValid ? $request->query('link_login') : null,
            'linkOrig' => $request->query('link_orig'),
            'mac' => $request->query('mac'),
            'ip' => $request->query('ip'),
            'portalToken' => $payload ? $request->query('portal_token') : null,
            'tokenValid' => $payload !== null,
            'linkLoginValid' => $linkLoginValid,
            // In browser preview the literal $(error) template var is
            // unresolved — don't show it as if it were a real error.
            'error' => ($error = $request->query('error')) && ! str_contains((string) $error, '$(') ? $error : null,
            'hotspotDns' => $router?->hotspot_dns_name,
        ]);
    }

    /**
     * Start an online purchase: create pending sale -> gateway
     * initialize -> redirect to hosted checkout.
     */
    public function purchase(StartPurchaseRequest $request, string $tenant, PaymentGatewayFactory $factory, TenantContext $context): RedirectResponse|\Symfony\Component\HttpFoundation\Response
    {
        $team = Team::where('slug', $tenant)->firstOrFail();
        abort_if($team->isSuspended(), 503, 'This hotspot is temporarily unavailable.');

        $context->set($team);
        $data = $request->validated();

        $provider = GatewayProvider::from($data['provider']);
        $config = $factory->configFor($provider, $team->id);
        abort_if(! $config->enabled, 422, 'This payment method is not enabled.');

        $plan = Plan::query()->where('team_id', $team->id)->where('active', true)->whereKey($data['plan_id'])->firstOrFail();
        $qty = (int) ($data['qty'] ?? 1);
        $subtotal = round(((float) $plan->price) * $qty, 2);

        $taxRate = (float) $team->setting('tax_pct', 0);
        $tax = round($subtotal * $taxRate / 100, 2);
        $baseTotal = round($subtotal + $tax, 2);

        // Per-gateway amount limits (extra.min_amount/max_amount) apply
        // to the pre-fee order total.
        $minAmount = $config->extra['min_amount'] ?? null;
        $maxAmount = $config->extra['max_amount'] ?? null;

        if ($minAmount !== null && $baseTotal < (float) $minAmount) {
            return back()->withErrors(['provider' => 'Minimum order is '.$team->currency.' '.number_format((float) $minAmount, 2).' for this payment method.']);
        }

        if ($maxAmount !== null && $baseTotal > (float) $maxAmount) {
            return back()->withErrors(['provider' => 'Maximum order is '.$team->currency.' '.number_format((float) $maxAmount, 2).' for this payment method.']);
        }

        // Optional service-fee pass-through: the customer pays the
        // configured fee % on top (recorded in the sale notes; the
        // gateway is charged the all-in total).
        $feePassThrough = (bool) data_get($config->extra, 'fee_pass_through', false);
        $feePct = (float) data_get($config->extra, 'fee_pct', 0);
        $customerFee = $feePassThrough && $feePct > 0
            ? round($baseTotal * $feePct / 100, 2)
            : 0.0;
        $total = round($baseTotal + $customerFee, 2);

        $reference = ($provider === GatewayProvider::Flutterwave ? 'FW-' : 'PS-')
            .strtoupper(Str::random(12));

        if (! empty($data['phone'] ?? null)) {
            $blocked = Customer::query()->where('team_id', $team->id)
                ->where('phone', $data['phone'])->where('blacklisted', true)->first();
            if ($blocked) {
                return back()->withErrors(['provider' => 'This phone number is blocked'.($blocked->blacklist_reason ? " ({$blocked->blacklist_reason})" : '').'. Please contact the attendant.']);
            }
        }

        $sale = DB::transaction(function () use ($team, $plan, $qty, $subtotal, $total, $tax, $customerFee, $reference, $data) {
            $customer = null;
            if (! empty($data['phone']) || ! empty($data['email'])) {
                $customer = Customer::firstOrCreate(
                    ['team_id' => $team->id, 'phone' => $data['phone'] ?? null],
                    ['name' => $data['name'] ?? null, 'email' => $data['email'] ?? null],
                );
            }

            $sale = Sale::create([
                'team_id' => $team->id,
                'channel' => SaleChannel::Portal,
                'status' => SaleStatus::Pending,
                'customer_id' => $customer?->id,
                'subtotal' => $subtotal,
                'discount' => 0,
                'tax' => $tax,
                'total' => $total,
                'currency' => $team->currency,
                'mac_address' => $data['mac'] ?? null,
                'ip' => $data['ip'] ?? null,
                'reference' => $reference,
                'notes' => trim(
                    (isset($data['link_orig']) ? 'link_orig: '.$data['link_orig'] : '')
                    .($customerFee > 0 ? ' incl. service fee '.$team->currency.' '.number_format($customerFee, 2) : '')
                ) ?: null,
            ]);

            $sale->items()->create([
                'team_id' => $team->id,
                'plan_id' => $plan->id,
                'qty' => $qty,
                'unit_price' => $plan->price,
                'line_total' => round(((float) $plan->price) * $qty, 2),
            ]);

            return $sale;
        });

        $callbackUrl = url("/p/{$team->slug}/payment/callback?reference={$reference}");

        try {
            $result = $factory->make($config)->initialize($sale, $config, $callbackUrl);
        } catch (RuntimeException $e) {
            return back()->withErrors(['provider' => $e->getMessage()]);
        }

        // Inertia location visit = hard browser navigation. A plain
        // redirect()->away() is followed by Inertia's XHR and dies on
        // CORS at the cross-domain checkout — the user sees nothing happen.
        return Inertia::location($result['authorization_url']);
    }

    /**
     * Gateway redirects back here. NEVER trust query params: verify
     * server-side against the sale's amount/currency/reference.
     */
    public function callback(Request $request, string $tenant, PaymentCompletionService $completion, TenantContext $context): Response|RedirectResponse
    {
        $team = Team::where('slug', $tenant)->firstOrFail();
        $context->set($team);

        $reference = (string) $request->query('reference', $request->query('trxref', ''));
        $sale = Sale::query()->where('team_id', $team->id)->where('reference', $reference)->first();

        if (! $sale) {
            abort(404, 'Payment not found.');
        }

        $method = str_starts_with($reference, 'FW-') ? PaymentMethod::Flutterwave : PaymentMethod::Paystack;
        $config = PaymentGateway::query()
            ->where('team_id', $team->id)
            ->where('provider', $method->value)
            ->firstOrFail();

        try {
            $completed = $completion->verifyAndComplete($sale, $config);
        } catch (RuntimeException $e) {
            return Inertia::render('portal/result', [
                'tenantName' => $team->name,
                'success' => false,
                'message' => $e->getMessage(),
                'voucherCodes' => [],
                'linkOrig' => $request->query('link_orig'),
            ]);
        }

        $codes = $completed->items()->whereNotNull('voucher_id')->with('voucher')->get()
            ->map(fn ($item) => $item->voucher?->code)
            ->filter()
            ->values();

        return Inertia::render('portal/result', [
            'tenantName' => $team->name,
            'success' => true,
            'message' => 'Payment confirmed. Use your ticket code below.',
            'receiptNo' => $completed->receipt_no,
            'voucherCodes' => $codes,
            'linkLogin' => $request->query('link_login'),
            'linkOrig' => $request->query('link_orig'),
            'mac' => $sale->mac_address,
        ]);
    }

    /**
     * Recover a ticket by phone/email/reference.
     */
    public function recover(Request $request, string $tenant, TenantContext $context): Response
    {
        $team = Team::where('slug', $tenant)->firstOrFail();
        $context->set($team);

        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:120'],
            'reference' => ['nullable', 'string', 'max:80'],
        ]);

        $sale = Sale::query()
            ->where('team_id', $team->id)
            ->where('status', SaleStatus::Paid->value)
            ->where(function ($query) use ($data) {
                if (! empty($data['reference'])) {
                    $query->where('reference', $data['reference']);
                }
                if (! empty($data['phone'])) {
                    $query->orWhereHas('customer', fn ($c) => $c->where('phone', $data['phone']));
                }
                if (! empty($data['email'])) {
                    $query->orWhereHas('customer', fn ($c) => $c->where('email', $data['email']));
                }
            })
            ->latest('id')
            ->first();

        $codes = $sale
            ? $sale->items()->whereNotNull('voucher_id')->with('voucher')->get()->map(fn ($item) => $item->voucher?->code)->filter()->values()
            : collect();

        return Inertia::render('portal/result', [
            'tenantName' => $team->name,
            'success' => $codes->isNotEmpty(),
            'message' => $codes->isNotEmpty() ? 'Here is your ticket.' : 'No paid ticket found for those details.',
            'receiptNo' => $sale?->receipt_no,
            'voucherCodes' => $codes,
        ]);
    }

    /**
     * Public ticket-status lookup by voucher code: plan, status,
     * synced usage (from the last router sync) and expiry.
     */
    public function status(Request $request, string $tenant, TenantContext $context): Response
    {
        $team = Team::where('slug', $tenant)->firstOrFail();
        $context->set($team);

        $code = $request->query('code') ?: $request->query('user');
        $code = is_string($code) ? trim($code) : null;

        $voucher = ($code !== null && $code !== '')
            ? Voucher::query()->where('team_id', $team->id)->where('code', $code)->with('plan')->first()
            : null;

        $expiresAt = $voucher?->expires_at;
        if (! $expiresAt && $voucher?->activated_at && $voucher->plan->validity_days) {
            $expiresAt = $voucher->activated_at->copy()->addDays((int) $voucher->plan->validity_days);
        }

        $receiptNo = $voucher
            ? SaleItem::query()->where('voucher_id', $voucher->id)->first()?->sale?->receipt_no
            : null;

        return Inertia::render('portal/status', [
            'tenant' => [
                'name' => $team->name,
                'slug' => $team->slug,
                'suspended' => $team->isSuspended(),
                'supportPhone' => $team->setting('support_phone'),
            ],
            'found' => $voucher !== null,
            'code' => $code,
            'voucher' => $voucher ? [
                'code' => $voucher->code,
                'status' => $voucher->status->value,
                'planName' => $voucher->plan->name,
                'planPrice' => $voucher->plan->price,
                'currency' => $voucher->plan->currency ?? $team->currency,
                'dataLimitBytes' => $voucher->plan->data_limit_bytes,
                'dataUsedBytes' => (int) $voucher->data_used_bytes,
                'durationMinutes' => $voucher->plan->duration_minutes,
                'uptimeUsedSeconds' => (int) $voucher->uptime_used_seconds,
                'activatedAt' => $voucher->activated_at?->toISOString(),
                'expiresAt' => $expiresAt?->toISOString(),
                'soldAt' => $voucher->sold_at?->toISOString(),
                'macAddress' => $voucher->mac_address,
                'receiptNo' => $receiptNo,
            ] : null,
            'lastSyncAt' => TenantSetting::getValue($team->id, 'last_session_sync_at'),
        ]);
    }
}
