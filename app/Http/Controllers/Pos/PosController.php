<?php

namespace App\Http\Controllers\Pos;

use App\Enums\QrMode;
use App\Enums\SaleStatus;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PrintJob;
use App\Models\PrintTemplate;
use App\Models\Router;
use App\Models\Sale;
use App\Models\Team;
use App\Services\PosSaleService;
use App\Services\ThermalPrinterService;
use App\Support\ActivityLogger;
use App\Support\PrintTemplateLayout;
use App\Support\QrCodeService;
use App\Support\QrPayloadBuilder;
use App\Support\VoucherPrintCards;
use BaconQrCode\Common\ErrorCorrectionLevel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PosController extends Controller
{
    public function index(Request $request): Response
    {
        $team = $this->routeTeam($request);
        $user = $request->user();

        $openShift = CashShift::query()
            ->where('team_id', $team->id)
            ->where('cashier_id', $user->id)
            ->whereNull('closed_at')
            ->latest('opened_at')
            ->first();

        $pendingTransfers = Payment::query()
            ->where('team_id', $team->id)
            ->where('status', 'pending_confirmation')
            ->with(['sale.items.plan'])
            ->latest()
            ->get()
            ->map(fn (Payment $payment) => [
                'id' => $payment->id,
                'amount' => $payment->amount,
                'bankName' => $payment->bank_name,
                'depositorName' => $payment->depositor_name,
                'reference' => $payment->reference,
                'saleReceipt' => $payment->sale?->receipt_no,
                'createdAt' => $payment->created_at?->toISOString(),
                'hasProof' => ! empty($payment->proof_path),
            ]);

        return Inertia::render('pos/index', [
            'plans' => Plan::query()->where('team_id', $team->id)->where('active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'price', 'currency']),
            'currency' => $team->currency,
            'taxPct' => (float) $team->setting('tax_pct', 0),
            'enabledMethods' => $team->setting('pos_payment_methods', ['cash', 'bank_transfer', 'pos_terminal']),
            'openShift' => $openShift ? [
                'id' => $openShift->id,
                'openingFloat' => $openShift->opening_float,
                'openedAt' => $openShift->opened_at->toISOString(),
            ] : null,
            'pendingTransfers' => $pendingTransfers,
            'recentShifts' => CashShift::query()
                ->where('team_id', $team->id)
                ->where('cashier_id', $user->id)
                ->whereNotNull('closed_at')
                ->latest('closed_at')
                ->limit(5)
                ->get()
                ->map(fn (CashShift $s) => [
                    'id' => $s->id,
                    'closedAt' => $s->closed_at?->toISOString(),
                    'variance' => $s->variance,
                ]),
            'autoPrint' => in_array($team->setting('pos_auto_print', 'none'), ['combo', 'receipt', 'tickets'], true)
                ? $team->setting('pos_auto_print')
                : 'none',
            'escposEnabled' => app(ThermalPrinterService::class)->config($team)['enabled'],
            'canCreateSales' => $user->hasTeamPermission($team, TeamPermission::SalesCreate),
            'canDiscount' => $user->hasTeamPermission($team, TeamPermission::SalesDiscount),
            'canVoid' => $user->hasTeamPermission($team, TeamPermission::SalesVoid),
            'requireShift' => (bool) $team->setting('require_open_shift', false),
        ]);
    }

    public function store(Request $request, PosSaleService $service): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::SalesCreate);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.plan_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.method' => ['required', Rule::in(['cash', 'bank_transfer', 'pos_terminal', 'other'])],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
            'payments.*.tendered' => ['nullable', 'numeric', 'min:0'],
            'payments.*.bank_name' => ['nullable', 'string', 'max:120'],
            'payments.*.depositor_name' => ['nullable', 'string', 'max:120'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'discount_reason' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'customer_email' => ['nullable', 'email', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'proof_file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $discount = (float) ($data['discount'] ?? 0);
        if ($discount > 0) {
            $this->ensurePermission($request, $team, TeamPermission::SalesDiscount);
        }

        $shift = null;
        if ($request->filled('shift_id')) {
            $shift = CashShift::query()->where('team_id', $team->id)->whereKey($request->integer('shift_id'))->first();
            abort_if(! $shift || ! $shift->isOpen(), 422, 'Selected shift is not open.');
        } elseif ((bool) $team->setting('require_open_shift', false)) {
            abort(422, 'Open a shift before selling.');
        }

        // Transfer proof screenshot -> tenant-namespaced private storage.
        if ($request->hasFile('proof_file')) {
            $file = $request->file('proof_file');
            $path = $file->storeAs(
                $team->storagePath('proofs'),
                Str::random(32).'.'.$file->getClientOriginalExtension(),
                'local'
            );

            foreach ($data['payments'] as $index => $paymentInput) {
                if (($paymentInput['method'] ?? null) === 'bank_transfer') {
                    $data['payments'][$index]['proof_path'] = $path;
                    break;
                }
            }
        }

        $result = $service->create(
            $team,
            $request->user(),
            $data['items'],
            $data['payments'],
            $discount,
            $data['discount_reason'] ?? null,
            $shift,
            [
                'name' => $data['customer_name'] ?? null,
                'phone' => $data['customer_phone'] ?? null,
                'email' => $data['customer_email'] ?? null,
            ],
            $data['notes'] ?? null,
        );

        return back()->with('sale', [
            'saleId' => $result['sale']->id,
            'receiptNo' => $result['sale']->receipt_no,
            'total' => $result['sale']->total,
            'changeDue' => number_format($result['change_due'], 2, '.', ''),
            'status' => $result['sale']->status->value,
            'voucherCodes' => collect($result['vouchers'])->pluck('code')->values(),
            'voucherIds' => collect($result['vouchers'])->pluck('id')->values(),
        ]);
    }

    /**
     * Printable sale receipt, optionally combined with the sale's
     * voucher cards (ticket QRs) on one sheet/roll. Printing tickets
     * here counts as a voucher print (counters + print job + audit).
     * Format: ?format=thermal|a4 (default thermal), ?include_vouchers=0
     * for receipt only, ?template=<id> for the ticket card template,
     * ?change_due=<amount> carried from the just-completed sale.
     */
    public function salePrint(Request $request, string $current_team, Sale $sale, QrCodeService $qrCodes, QrPayloadBuilder $payloads, ActivityLogger $activity): Response
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($sale, $team);

        // Receipts can carry voucher PINs via the ticket cards, so
        // report-only viewers are not enough: sales creators (or the
        // sale's own cashier) only.
        $user = $request->user();
        abort_unless(
            $user->hasTeamPermission($team, TeamPermission::SalesCreate)
            || $sale->cashier_id === $user->id,
            403
        );

        $data = $request->validate([
            'format' => ['nullable', Rule::in(['thermal', 'a4'])],
            'include_vouchers' => ['nullable', 'boolean'],
            'change_due' => ['nullable', 'numeric', 'min:0'],
            'template' => ['nullable', 'integer', 'min:1'],
        ]);

        $format = $data['format'] ?? 'thermal';
        $includeVouchers = (bool) ($data['include_vouchers'] ?? true);

        $sale->load(['items.plan', 'items.voucher.plan', 'payments', 'customer', 'cashier']);

        $router = Router::query()->where('team_id', $team->id)->first();
        $hotspotBase = $router?->hotspot_dns_name
            ? 'http://'.$router->hotspot_dns_name
            : rtrim(config('app.url'), '/');
        $portalUrl = rtrim(config('app.url'), '/').'/p/'.$team->slug;
        $ssid = (string) $team->setting('ssid', $team->name);

        $template = ! empty($data['template'])
            ? PrintTemplate::query()->where('team_id', $team->id)->whereKey($data['template'])->firstOrFail()
            : PrintTemplate::query()->where('team_id', $team->id)->where('is_default', true)->first();

        $layout = PrintTemplateLayout::normalize($template?->layout);
        $qrMode = QrMode::tryFrom((string) $layout['qr_mode']) ?? QrMode::AutoLogin;
        $level = match ((string) $layout['qr_error_correction']) {
            'L' => ErrorCorrectionLevel::L(),
            'Q' => ErrorCorrectionLevel::Q(),
            'H' => ErrorCorrectionLevel::H(),
            default => ErrorCorrectionLevel::M(),
        };

        $vouchers = $includeVouchers
            ? $sale->items->pluck('voucher')->filter()->unique('id')->values()
            : collect();

        $cards = $vouchers->map(fn ($voucher) => [
            'id' => $voucher->id,
            'batchId' => $voucher->batch_id,
            'code' => $voucher->code,
            'password' => $voucher->password,
            'isReprint' => $voucher->print_count > 0,
            'planName' => $voucher->plan?->name,
            'price' => $voucher->plan?->price,
            'durationMinutes' => $voucher->plan?->duration_minutes,
            'dataLimitBytes' => $voucher->plan?->data_limit_bytes,
            'validityDays' => $voucher->plan?->validity_days,
            'rateLimit' => $voucher->plan?->rate_limit,
            'expiresAt' => $voucher->expires_at?->toDateTimeString(),
            'qrSvg' => $qrCodes->svg(
                $payloads->build($qrMode, $voucher, $hotspotBase, $ssid, $portalUrl),
                PrintTemplateLayout::qrSize((string) $layout['qr_size']),
                $level,
            ),
        ])->values();

        DB::transaction(function () use ($team, $sale, $vouchers, $template, $user) {
            foreach ($vouchers as $voucher) {
                $voucher->printed_at = now();
                $voucher->print_count = $voucher->print_count + 1;
                $voucher->save();
            }

            PrintJob::create([
                'team_id' => $team->id,
                'batch_id' => $vouchers->first()?->batch_id,
                'sale_id' => $sale->id,
                'template_id' => $template?->id,
                'user_id' => $user->id,
                'voucher_count' => $vouchers->count(),
                'printed_at' => now(),
            ]);
        });

        $activity->log('sale.receipt_printed', $team, $user, $sale, [
            'format' => $format,
            'include_vouchers' => $includeVouchers,
            'voucher_count' => $vouchers->count(),
            'template_id' => $template?->id,
        ]);

        $groupedItems = $sale->items
            ->groupBy(fn ($item) => ($item->plan_id ?? 0).'|'.$item->unit_price)
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'planName' => $first->plan_id ? $first->plan->name : 'Item',
                    'qty' => (int) $group->sum('qty'),
                    'unitPrice' => (string) $first->unit_price,
                    'lineTotal' => number_format((float) $group->sum('line_total'), 2, '.', ''),
                ];
            })->values();

        return Inertia::render('pos/sale-print', [
            'tenant' => [
                'name' => $team->name,
                'currency' => $team->currency,
                'supportPhone' => $team->setting('support_phone'),
                'footer' => $team->setting('receipt_footer'),
                'ssid' => $ssid,
                'logoUrl' => $team->logo_path ? route('teams.logo.show', ['tenant' => $team->slug]) : null,
            ],
            'format' => $format,
            'templateType' => $template?->type->value ?? 'a4_grid',
            'template' => $template ? [
                'id' => $template->id,
                'name' => $template->name,
                'type' => $template->type->value,
                'isDefault' => $template->is_default,
            ] : null,
            'layout' => $layout,
            'changeDue' => isset($data['change_due'])
                ? number_format((float) $data['change_due'], 2, '.', '')
                : null,
            'sale' => [
                'id' => $sale->id,
                'receiptNo' => $sale->receipt_no,
                'status' => $sale->status->value,
                'channel' => $sale->channel->value,
                'createdAt' => $sale->created_at?->toISOString(),
                'cashierName' => $sale->cashier?->name,
                'customerName' => $sale->customer?->name,
                'customerPhone' => $sale->customer?->phone,
                'customerEmail' => $sale->customer?->email,
                'reference' => $sale->reference,
                'notes' => $sale->notes,
                'subtotal' => (string) $sale->subtotal,
                'discount' => (string) $sale->discount,
                'tax' => (string) $sale->tax,
                'total' => (string) $sale->total,
            ],
            'items' => $groupedItems,
            'payments' => $sale->payments->map(fn ($payment) => [
                'method' => $payment->method->value,
                'methodLabel' => self::paymentLabel($payment->method->value),
                'amount' => (string) $payment->amount,
                'status' => $payment->status->value,
                'reference' => $payment->reference ?? $payment->gateway_ref,
                'bankName' => $payment->bank_name,
                'depositorName' => $payment->depositor_name,
            ])->values(),
            'vouchers' => $cards,
        ]);
    }

    /**
     * Send the sale receipt (plus ticket cards, unless receipt-only)
     * straight to the tenant's ESC/POS thermal printer. Vouchers are
     * marked printed only after the printer accepted the job.
     */
    public function escPosSalePrint(Request $request, string $current_team, Sale $sale, ThermalPrinterService $thermal, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($sale, $team);

        $user = $request->user();
        abort_unless(
            $user->hasTeamPermission($team, TeamPermission::SalesCreate)
            || $sale->cashier_id === $user->id,
            403
        );

        $data = $request->validate([
            'include_vouchers' => ['nullable', 'boolean'],
            'change_due' => ['nullable', 'numeric', 'min:0'],
            'template' => ['nullable', 'integer', 'min:1'],
        ]);

        $includeVouchers = (bool) ($data['include_vouchers'] ?? true);
        $sale->load(['items.plan', 'items.voucher.plan', 'payments', 'customer', 'cashier']);

        $context = app(VoucherPrintCards::class)->context($team, $data['template'] ?? null);

        $result = $thermal->printSaleReceipt(
            $team,
            $sale,
            $context['layout'],
            $context['hotspotBase'],
            $context['ssid'],
            $context['portalUrl'],
            $includeVouchers,
            isset($data['change_due']) ? number_format((float) $data['change_due'], 2, '.', '') : null,
        );

        if (! $result['ok']) {
            return back()->withErrors(['escpos' => $result['error'] ?? 'Thermal printing failed.']);
        }

        $vouchers = $includeVouchers
            ? $sale->items->pluck('voucher')->filter()->unique('id')->values()
            : collect();

        DB::transaction(function () use ($team, $sale, $vouchers, $context, $user) {
            foreach ($vouchers as $voucher) {
                $voucher->printed_at = now();
                $voucher->print_count = $voucher->print_count + 1;
                $voucher->save();
            }

            PrintJob::create([
                'team_id' => $team->id,
                'batch_id' => $vouchers->first()?->batch_id,
                'sale_id' => $sale->id,
                'template_id' => $context['template']?->id,
                'user_id' => $user->id,
                'voucher_count' => $vouchers->count(),
                'printed_at' => now(),
            ]);
        });

        $activity->log('sale.receipt_printed', $team, $user, $sale, [
            'format' => 'escpos',
            'include_vouchers' => $includeVouchers,
            'voucher_count' => $vouchers->count(),
            'template_id' => $context['template']?->id,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Receipt sent to the thermal printer.']);

        return back()->with('success', 'Receipt sent to the thermal printer.');
    }

    protected static function paymentLabel(string $method): string
    {
        return match ($method) {
            'cash' => 'Cash',
            'bank_transfer' => 'Bank transfer',
            'pos_terminal' => 'POS terminal',
            'other' => 'Other',
            'wallet' => 'Reseller wallet',
            'paystack' => 'Paystack',
            'flutterwave' => 'Flutterwave',
            default => ucwords(str_replace('_', ' ', $method)),
        };
    }

    /**
     * Quick re-sell lookup: last paid plan for a customer phone number.
     */
    public function lookup(Request $request, string $current_team): JsonResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::SalesCreate);

        $data = $request->validate(['phone' => ['required', 'string', 'max:40']]);

        $customer = Customer::query()->where('team_id', $team->id)->where('phone', $data['phone'])->first();

        if (! $customer) {
            return response()->json(['found' => false]);
        }

        $sale = Sale::query()->where('team_id', $team->id)->where('customer_id', $customer->id)
            ->whereIn('status', ['paid', 'partial'])
            ->with('items.plan')
            ->latest('id')
            ->first();

        $item = $sale?->items->first();

        return response()->json([
            'found' => $item !== null,
            'blacklisted' => $customer->blacklisted,
            'blacklistReason' => $customer->blacklist_reason,
            'name' => $customer->name,
            'planId' => $item?->plan_id,
            'planName' => $item?->plan?->name,
            // Items are stored one row per voucher — sum for the plan.
            'qty' => $item ? (int) $sale->items->where('plan_id', $item->plan_id)->sum('qty') : 1,
            'lastReceipt' => $sale?->receipt_no,
        ]);
    }

    /**
     * Serve a transfer proof screenshot (tenant-scoped, authorized users only).
     */
    public function showProof(Request $request, string $current_team, Payment $payment): StreamedResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($payment, $team);

        $user = $request->user();
        abort_unless(
            $payment->received_by === $user->id
            || $user->hasTeamPermission($team, TeamPermission::SettingsManage)
            || $user->hasTeamPermission($team, TeamPermission::GatewayManage),
            403
        );

        abort_if(empty($payment->proof_path), 404);

        return Storage::disk('local')->response($payment->proof_path);
    }

    /**
     * Printable shift Z-report (open shifts preview with live expected cash).
     */
    public function shiftReport(Request $request, string $current_team, CashShift $shift): Response
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($shift, $team);
        abort_unless(
            $request->user()->hasTeamPermission($team, TeamPermission::ShiftsManage)
            || $request->user()->hasTeamPermission($team, TeamPermission::ReportsView)
            || $shift->cashier_id === $request->user()->id,
            403
        );

        $sales = Sale::query()->where('team_id', $team->id)->where('shift_id', $shift->id)->get();
        $paid = $sales->where('status', SaleStatus::Paid->value);
        $voids = $sales->where('status', SaleStatus::Void->value);

        $byMethod = DB::table('payments')
            ->where('payments.team_id', $team->id)
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('sales.shift_id', $shift->id)
            ->where('payments.status', 'confirmed')
            ->selectRaw('payments.method as method, COALESCE(SUM(payments.amount),0) as amount, COALESCE(SUM(payments.fee),0) as fee, COUNT(*) as cnt')
            ->groupBy('payments.method')
            ->get()
            ->map(fn ($r) => ['method' => $r->method, 'amount' => $r->amount, 'fee' => $r->fee, 'count' => (int) $r->cnt])
            ->values();

        $byPlan = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('plans', 'plans.id', '=', 'sale_items.plan_id')
            ->where('sale_items.team_id', $team->id)
            ->where('sales.shift_id', $shift->id)
            ->where('sales.status', 'paid')
            ->selectRaw('plans.name as plan_name, COALESCE(SUM(sale_items.qty),0) as qty, COALESCE(SUM(sale_items.line_total),0) as revenue')
            ->groupBy('plans.name')
            ->get()
            ->map(fn ($r) => ['plan' => $r->plan_name ?? '—', 'qty' => (int) $r->qty, 'revenue' => $r->revenue])
            ->values();

        return Inertia::render('pos/shift-report', [
            'tenantName' => $team->name,
            'currency' => $team->currency,
            'shift' => [
                'id' => $shift->id,
                'cashierName' => $shift->cashier->name ?? '—',
                'openedAt' => $shift->opened_at->toISOString(),
                'closedAt' => $shift->closed_at?->toISOString(),
                'isOpen' => $shift->isOpen(),
                'openingFloat' => $shift->opening_float,
                'expectedCash' => $shift->expected_cash ?? $shift->computeExpectedCash(),
                'countedCash' => $shift->counted_cash,
                'variance' => $shift->variance,
            ],
            'summary' => [
                'salesCount' => $paid->count(),
                'gross' => number_format((float) $paid->sum('total'), 2, '.', ''),
                'discounts' => number_format((float) $paid->sum('discount'), 2, '.', ''),
                'voidsCount' => $voids->count(),
                'voidsAmount' => number_format((float) $voids->sum('total'), 2, '.', ''),
            ],
            'byMethod' => $byMethod,
            'byPlan' => $byPlan,
            'movements' => $shift->movements()->orderBy('id')->get()->map(fn ($m) => [
                'type' => $m->type->value,
                'amount' => $m->amount,
                'reason' => $m->reason,
                'at' => $m->created_at?->toISOString(),
            ])->values(),
        ]);
    }

    public function openShift(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ShiftsManage);

        $data = $request->validate(['opening_float' => ['required', 'numeric', 'min:0']]);

        abort_if(
            CashShift::query()->where('team_id', $team->id)->where('cashier_id', $request->user()->id)->whereNull('closed_at')->exists(),
            422,
            'You already have an open shift.'
        );

        $shift = CashShift::create([
            'team_id' => $team->id,
            'cashier_id' => $request->user()->id,
            'opened_at' => now(),
            'opening_float' => $data['opening_float'],
        ]);

        $activity->log('shift.opened', $team, $request->user(), $shift);

        return back()->with('success', 'Shift opened.');
    }

    public function closeShift(Request $request, Team $current_team, CashShift $shift, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($shift, $team);
        $this->ensurePermission($request, $team, TeamPermission::ShiftsManage);
        abort_if($shift->cashier_id !== $request->user()->id && ! $request->user()->hasTeamPermission($team, TeamPermission::SettingsManage), 403);
        abort_if(! $shift->isOpen(), 422, 'Shift is already closed.');

        $data = $request->validate([
            'counted_cash' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $shift->close((float) $data['counted_cash'], $data['notes'] ?? null);
        $activity->log('shift.closed', $team, $request->user(), $shift, [
            'expected' => $shift->expected_cash,
            'counted' => $shift->counted_cash,
            'variance' => $shift->variance,
        ]);

        return back()->with('success', 'Shift closed.');
    }

    public function movement(Request $request, Team $current_team, CashShift $shift): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($shift, $team);
        $this->ensurePermission($request, $team, TeamPermission::ShiftsManage);
        abort_if(! $shift->isOpen(), 422, 'Shift is closed.');

        $data = $request->validate([
            'type' => ['required', Rule::in(['payout', 'deposit', 'handover', 'expense'])],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        CashMovement::create([
            'team_id' => $team->id,
            'shift_id' => $shift->id,
            'type' => $data['type'],
            'amount' => $data['amount'],
            'reason' => $data['reason'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Cash movement recorded.');
    }

    public function confirmPayment(Request $request, Team $current_team, Payment $payment, PosSaleService $service): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($payment, $team);
        $this->ensurePermission($request, $team, TeamPermission::SalesCreate);

        $service->confirmPayment($payment, $request->user());

        return back()->with('success', 'Transfer confirmed; voucher released.');
    }

    public function rejectPayment(Request $request, Team $current_team, Payment $payment, PosSaleService $service): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($payment, $team);
        $this->ensurePermission($request, $team, TeamPermission::SalesVoid);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $service->rejectPayment($payment, $request->user(), $data['reason'] ?? null);

        return back()->with('success', 'Transfer rejected.');
    }

    public function voidSale(Request $request, Team $current_team, Sale $sale, PosSaleService $service): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($sale, $team);
        $this->ensurePermission($request, $team, TeamPermission::SalesVoid);

        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        $service->voidSale($sale, $request->user(), $data['reason']);

        return back()->with('success', 'Sale voided.');
    }
}
