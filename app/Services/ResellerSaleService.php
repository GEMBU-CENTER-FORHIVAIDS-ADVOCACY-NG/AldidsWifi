<?php

namespace App\Services;

use App\Enums\SaleChannel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Team;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Validation\ValidationException;

/**
 * A reseller buying vouchers from their prepaid wallet:
 * reseller discount % off, tax as configured, wallet charged
 * atomically inside the sale transaction (see PosSaleService).
 */
class ResellerSaleService
{
    public function __construct(
        protected PosSaleService $pos,
    ) {}

    /**
     * @param  array<int, array{plan_id: int, qty: int}>  $items
     * @return array{sale: Sale, change_due: float, vouchers: array<int, Voucher>}
     */
    public function sell(Team $team, Reseller $reseller, User $actor, array $items): array
    {
        if ($reseller->status !== 'active') {
            throw ValidationException::withMessages(['reseller' => 'This reseller account is not active.']);
        }

        $subtotal = 0.0;
        foreach ($items as $item) {
            $plan = Plan::query()->where('team_id', $team->id)->whereKey($item['plan_id'])->first();
            abort_if(! $plan || ! $plan->active, 422, 'One of the selected plans is not available.');
            $subtotal += ((float) $plan->price) * max(1, (int) $item['qty']);
        }

        $discount = round($subtotal * ((float) $reseller->discount_pct) / 100, 2);
        $taxable = max(0, $subtotal - $discount);
        $tax = round($taxable * (float) $team->setting('tax_pct', 0) / 100, 2);
        $total = round($taxable + $tax, 2);

        return $this->pos->create(
            $team,
            $actor,
            $items,
            [['method' => 'wallet', 'amount' => $total]],
            $discount,
            $discount > 0 ? "Reseller discount {$reseller->discount_pct}%" : null,
            null,
            [],
            null,
            SaleChannel::Reseller,
            reseller: $reseller,
        );
    }
}
