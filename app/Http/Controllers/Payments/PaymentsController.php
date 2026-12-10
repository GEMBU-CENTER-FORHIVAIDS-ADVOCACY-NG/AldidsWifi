<?php

namespace App\Http\Controllers\Payments;

use App\Enums\GatewayProvider;
use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\Sale;
use App\Payments\PaymentGatewayFactory;
use App\Services\PaymentCompletionService;
use App\Services\SalesReportService;
use App\Support\ActivityLogger;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class PaymentsController extends Controller
{
    public function index(Request $request, SalesReportService $reports): Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsView);

        [$from, $to] = $this->range($request);
        $stringFilter = fn (string $key) => is_string($request->query($key)) && $request->query($key) !== ''
            ? (string) $request->query($key)
            : null;
        $filters = [
            'channel' => $stringFilter('channel'),
            'method' => $stringFilter('method'),
        ];
        $search = $stringFilter('q');

        $payments = Payment::query()
            ->where('team_id', $team->id)
            ->with(['sale.items.plan', 'sale.items.voucher'])
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from->startOfDay()))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to->endOfDay()))
            ->when($request->query('method'), fn ($q, $v) => $q->where('method', $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('channel'), fn ($q, $v) => $q->whereHas('sale', fn ($s) => $s->where('channel', $v)))
            ->when($search !== null, function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('reference', 'like', '%'.$search.'%')
                        ->orWhereHas('sale', fn ($s) => $s->where('receipt_no', 'like', '%'.$search.'%'))
                        ->orWhereHas('sale.items.voucher', fn ($v) => $v->where('code', 'like', '%'.$search.'%'));
                });
            })
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Payment $payment) => [
                'id' => $payment->id,
                'date' => $payment->created_at?->toISOString(),
                'receiptNo' => $payment->sale?->receipt_no,
                'channel' => $payment->sale?->channel->value,
                'saleId' => $payment->sale_id,
                'saleStatus' => $payment->sale?->status->value,
                'status' => $payment->status->value,
                'method' => $payment->method->value,
                'amount' => $payment->amount,
                'fee' => $payment->fee,
                'reference' => $payment->reference,
                'gatewayRef' => $payment->gateway_ref,
                'plans' => $payment->sale?->items->map(fn ($i) => $i->plan?->name)->filter()->unique()->implode(', '),
                'voucherCodes' => $payment->sale?->items->map(fn ($i) => $i->voucher?->code)->filter()->values(),
                'voucherIds' => $payment->sale?->items->map(fn ($i) => $i->voucher_id)->filter()->values(),
                'canReverify' => in_array($payment->sale?->status, [SaleStatus::Pending, SaleStatus::Partial], true)
                    && in_array($payment->method, [PaymentMethod::Paystack, PaymentMethod::Flutterwave], true),
                'canMarkPaid' => in_array($payment->sale?->status, [SaleStatus::Pending, SaleStatus::Partial], true),
            ]);

        return Inertia::render('payments/index', [
            'payments' => $payments,
            'summary' => $reports->summary($team, $from, $to, $filters),
            'currency' => $team->currency,
            'filters' => $request->only(['q', 'method', 'status', 'channel', 'range', 'from', 'to']),
            'canManageGateway' => $request->user()->hasTeamPermission($team, TeamPermission::GatewayManage),
            'canPrint' => $request->user()->hasTeamPermission($team, TeamPermission::VouchersPrint),
        ]);
    }

    public function reverify(Request $request, string $current_team, Payment $payment, PaymentCompletionService $completion, PaymentGatewayFactory $factory): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($payment, $team);
        $this->ensurePermission($request, $team, TeamPermission::GatewayManage);

        $sale = $payment->sale;

        if ($sale->status === SaleStatus::Paid) {
            return $this->success('Sale already paid — nothing to re-verify.');
        }

        $provider = match ($payment->method) {
            PaymentMethod::Paystack => GatewayProvider::Paystack,
            PaymentMethod::Flutterwave => GatewayProvider::Flutterwave,
            default => null,
        };

        if ($provider === null || empty($sale->reference)) {
            return $this->failure('Only gateway payments with a reference can be re-verified.');
        }

        try {
            $config = $factory->configFor($provider, $team->id);
            $completion->verifyAndComplete($sale, $config);
        } catch (RuntimeException $e) {
            return $this->failure('Re-verification failed: '.$e->getMessage());
        }

        return $this->success('Payment confirmed and voucher provisioned for receipt '.($sale->fresh()->receipt_no ?? '—').'.');
    }

    public function markPaid(Request $request, string $current_team, Sale $sale, PaymentCompletionService $completion, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($sale, $team);
        $this->ensurePermission($request, $team, TeamPermission::GatewayManage);

        if ($sale->status === SaleStatus::Paid) {
            return $this->success('Sale already paid.');
        }

        if (in_array($sale->status, [SaleStatus::Void, SaleStatus::Refunded, SaleStatus::Failed], true)) {
            return $this->failure('A '.$sale->status->value.' sale cannot be marked paid.');
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        if (empty($sale->reference)) {
            $sale->update(['reference' => 'MANUAL-'.$sale->id]);
        }

        $method = match (true) {
            str_starts_with((string) $sale->reference, 'FW-') => PaymentMethod::Flutterwave,
            str_starts_with((string) $sale->reference, 'PS-') => PaymentMethod::Paystack,
            default => PaymentMethod::Other,
        };

        $config = PaymentGateway::query()->where('team_id', $team->id)
            ->where('provider', $method->value)->first()
            ?? tap(new PaymentGateway, fn (PaymentGateway $g) => $g->forceFill([
                'team_id' => $team->id,
                'provider' => $method->value === 'other' ? 'paystack' : $method->value,
            ]));

        try {
            $completion->completeFromVerification($sale, $config, [
                'success' => true,
                'amount' => (float) $sale->total,
                'currency' => $sale->currency ?? $team->currency,
                'reference' => $sale->reference,
                'fee' => 0.0,
                'raw' => ['manual_mark_paid' => true, 'reason' => $data['reason'], 'marked_by' => $request->user()->id],
            ], $method);
        } catch (RuntimeException $e) {
            return $this->failure('Could not mark as paid: '.$e->getMessage());
        }

        $activity->log('payment.manual_mark_paid', $team, $request->user(), $sale, ['reason' => $data['reason']]);

        return $this->success('Marked as paid manually. Voucher provisioned for receipt '.$sale->fresh()->receipt_no.'.');
    }

    protected function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back()->with('success', $message);
    }

    protected function failure(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back()->withErrors(['payment' => $message]);
    }

    /**
     * @return array{0: ?CarbonInterface, 1: ?CarbonInterface}
     */
    protected function range(Request $request): array
    {
        return match ($request->query('range', '30d')) {
            'today' => [now(), now()],
            '7d' => [now()->subDays(6), now()],
            'custom' => [
                $request->filled('from') ? Carbon::parse($request->query('from')) : null,
                $request->filled('to') ? Carbon::parse($request->query('to')) : null,
            ],
            default => [now()->subDays(29), now()],
        };
    }
}
