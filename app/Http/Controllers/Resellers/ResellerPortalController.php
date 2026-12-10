<?php

namespace App\Http\Controllers\Resellers;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Team;
use App\Services\ResellerSaleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Self-service reseller portal: wallet balance, buy vouchers from
 * wallet, own sales/transactions. The signed-in user must own a
 * reseller record in this tenant.
 */
class ResellerPortalController extends Controller
{
    public function portal(Request $request): Response
    {
        $team = $this->routeTeam($request);
        $reseller = $this->ownReseller($request, $team);

        return Inertia::render('reseller/portal', [
            'reseller' => [
                'name' => $reseller->name,
                'walletBalance' => $reseller->wallet_balance,
                'creditLimit' => $reseller->credit_limit,
                'discountPct' => $reseller->discount_pct,
                'status' => $reseller->status,
            ],
            'plans' => Plan::query()->where('team_id', $team->id)->where('active', true)
                ->orderBy('sort')->orderBy('name')
                ->get(['id', 'name', 'price', 'currency', 'data_limit_bytes', 'duration_minutes']),
            'currency' => $team->currency,
            'recentSales' => $reseller->sales()->with('items.voucher', 'items.plan')->latest('id')->limit(10)->get()
                ->map(fn ($s) => [
                    'receiptNo' => $s->receipt_no,
                    'status' => $s->status->value,
                    'total' => $s->total,
                    'discount' => $s->discount,
                    'codes' => $s->items->map(fn ($i) => $i->voucher?->code)->filter()->values(),
                    'voucherIds' => $s->items->map(fn ($i) => $i->voucher_id)->filter()->values(),
                    'at' => $s->created_at?->toISOString(),
                ])->values(),
            'transactions' => $reseller->transactions()->latest('id')->limit(10)->get()
                ->map(fn ($t) => [
                    'type' => $t->type->value,
                    'amount' => $t->amount,
                    'balanceAfter' => $t->balance_after,
                    'at' => $t->created_at?->toISOString(),
                ])->values(),
        ]);
    }

    public function sell(Request $request, ResellerSaleService $sales): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $reseller = $this->ownReseller($request, $team);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.plan_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        try {
            $result = $sales->sell($team, $reseller, $request->user(), $data['items']);
        } catch (ValidationException $e) {
            return back()->withErrors(['reseller' => implode(' ', $e->validator->errors()->all())]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Purchase complete. Wallet balance '.$reseller->fresh()->wallet_balance.'.']);

        return back()->with('sale', [
            'saleId' => $result['sale']->id,
            'receiptNo' => $result['sale']->receipt_no,
            'total' => $result['sale']->total,
            'voucherCodes' => collect($result['vouchers'])->pluck('code')->values(),
            'voucherIds' => collect($result['vouchers'])->pluck('id')->values(),
        ]);
    }

    protected function ownReseller(Request $request, Team $team): Reseller
    {
        return Reseller::query()
            ->where('team_id', $team->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
    }
}
