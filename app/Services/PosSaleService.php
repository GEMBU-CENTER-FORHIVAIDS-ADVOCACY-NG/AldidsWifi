<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SaleChannel;
use App\Enums\SaleStatus;
use App\Models\CashShift;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Team;
use App\Models\User;
use App\Models\Voucher;
use App\Support\ActivityLogger;
use App\Support\ReceiptNumberService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Offline-first POS sales: cash / bank transfer / POS terminal (+ split).
 * Never depends on a payment gateway or the internet.
 */
class PosSaleService
{
    public function __construct(
        protected VoucherService $vouchers,
        protected ReceiptNumberService $receipts,
        protected RouterProvisioner $provisioner,
        protected ActivityLogger $activity,
        protected ResellerWalletService $wallet,
    ) {}

    /**
     * @param  array<int, array{plan_id: int, qty: int}>  $items
     * @param  array<int, array{method: string, amount: float, tendered?: float|null, bank_name?: string|null, depositor_name?: string|null, reference?: string|null, proof_path?: string|null}>  $payments
     * @param  array{name?: string|null, phone?: string|null, email?: string|null}  $customerData
     * @return array{sale: Sale, change_due: float, vouchers: array<int, Voucher>}
     */
    public function create(
        Team $team,
        User $cashier,
        array $items,
        array $payments,
        float $discount = 0,
        ?string $discountReason = null,
        ?CashShift $shift = null,
        array $customerData = [],
        ?string $notes = null,
        SaleChannel $channel = SaleChannel::Pos,
        ?string $mac = null,
        ?string $ip = null,
        ?Reseller $reseller = null,
    ): array {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'At least one item is required.']);
        }

        $plans = collect($items)->map(function (array $item) use ($team) {
            $plan = Plan::query()->where('team_id', $team->id)->whereKey($item['plan_id'])->first();

            abort_if(! $plan || ! $plan->active, 422, 'One of the selected plans is not available.');

            return [$plan, max(1, (int) $item['qty'])];
        });

        $subtotal = 0.0;
        foreach ($plans as [$plan, $qty]) {
            $subtotal += ((float) $plan->price) * $qty;
        }
        $subtotal = round($subtotal, 2);
        $discount = round(max(0, $discount), 2);

        $taxRate = (float) ($team->setting('tax_pct', 0));
        $taxable = max(0, $subtotal - $discount);
        $tax = round($taxable * $taxRate / 100, 2);
        $total = round($taxable + $tax, 2);

        $paidMinor = 0;
        $changeDue = 0.0;

        foreach ($payments as $payment) {
            $amount = round((float) $payment['amount'], 2);
            $paidMinor += (int) round($amount * 100);

            if ($payment['method'] === PaymentMethod::Cash->value && isset($payment['tendered'])) {
                $changeDue = round(max(0, ((float) $payment['tendered']) - $amount), 2);
            }
        }

        if ($paidMinor !== (int) round($total * 100)) {
            throw ValidationException::withMessages([
                'payments' => 'Payments ('.number_format($paidMinor / 100, 2).') do not equal the sale total ('.number_format($total, 2).').',
            ]);
        }

        $result = DB::transaction(function () use ($team, $cashier, $plans, $payments, $subtotal, $discount, $tax, $total, $discountReason, $shift, $customerData, $notes, $channel, $mac, $ip, $changeDue, $reseller) {
            $customer = $this->resolveCustomer($team, $customerData);

            $sale = Sale::create([
                'team_id' => $team->id,
                'receipt_no' => $this->receipts->next($team),
                'channel' => $channel,
                'status' => SaleStatus::Pending,
                'customer_id' => $customer?->id,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'currency' => $team->currency,
                'cashier_id' => $cashier->id,
                'shift_id' => $shift?->id,
                'reseller_id' => $reseller?->id,
                'mac_address' => $mac,
                'ip' => $ip,
                'notes' => $discount > 0 && $discountReason ? "Discount: {$discountReason}" : $notes,
            ]);

            $vouchers = [];
            $needsConfirmation = (bool) $team->setting('transfer_requires_confirmation', false);
            $allConfirmed = true;

            foreach ($plans as [$plan, $qty]) {
                $claimed = $needsConfirmation
                    ? collect()
                    : $this->vouchers->claimForSale($plan, $qty);

                if ($needsConfirmation) {
                    $sale->items()->create([
                        'team_id' => $team->id,
                        'plan_id' => $plan->id,
                        'voucher_id' => null,
                        'qty' => $qty,
                        'unit_price' => $plan->price,
                        'line_total' => round(((float) $plan->price) * $qty, 2),
                    ]);
                } else {
                    foreach ($claimed as $voucher) {
                        $vouchers[] = $voucher;
                        $sale->items()->create([
                            'team_id' => $team->id,
                            'plan_id' => $plan->id,
                            'voucher_id' => $voucher->id,
                            'qty' => 1,
                            'unit_price' => $plan->price,
                            'line_total' => $plan->price,
                        ]);
                    }
                }
            }

            foreach ($payments as $paymentInput) {
                $method = PaymentMethod::from($paymentInput['method']);
                $pendingTransfer = $method === PaymentMethod::BankTransfer && $needsConfirmation;

                if ($pendingTransfer) {
                    $allConfirmed = false;
                }

                $sale->payments()->create([
                    'team_id' => $team->id,
                    'method' => $method,
                    'amount' => round((float) $paymentInput['amount'], 2),
                    'fee' => 0,
                    'status' => $pendingTransfer ? PaymentStatus::PendingConfirmation : PaymentStatus::Confirmed,
                    'reference' => $paymentInput['reference'] ?? null,
                    'bank_name' => $paymentInput['bank_name'] ?? null,
                    'depositor_name' => $paymentInput['depositor_name'] ?? null,
                    'proof_path' => $paymentInput['proof_path'] ?? null,
                    'received_by' => $cashier->id,
                    'confirmed_by' => $pendingTransfer ? null : $cashier->id,
                    'confirmed_at' => $pendingTransfer ? null : now(),
                ]);
            }

            if ($reseller) {
                $this->wallet->chargePurchase($reseller, $total, $sale->receipt_no);
            }

            $sale->update([
                'status' => $allConfirmed ? SaleStatus::Paid : SaleStatus::Partial,
            ]);

            $this->activity->log('sale.created', $team, $cashier, $sale, [
                'channel' => $channel->value,
                'total' => $total,
                'discount' => $discount,
            ]);

            return ['sale' => $sale->fresh(['items', 'payments']), 'change_due' => $changeDue, 'vouchers' => $vouchers];
        });

        // Router provisioning is best-effort and queued on failure;
        // the sale/vouchers are already committed (offline-first).
        foreach ($result['vouchers'] as $voucher) {
            $this->provisioner->provision($voucher);
        }

        return $result;
    }

    /**
     * Confirm a pending bank-transfer payment: claim/provision the
     * sale's vouchers if they were held back, then mark the sale paid
     * when every payment is confirmed.
     */
    public function confirmPayment(Payment $payment, User $confirmedBy): Sale
    {
        return DB::transaction(function () use ($payment, $confirmedBy) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== PaymentStatus::PendingConfirmation) {
                return $payment->sale;
            }

            $payment->update([
                'status' => PaymentStatus::Confirmed,
                'confirmed_by' => $confirmedBy->id,
                'confirmed_at' => now(),
            ]);

            $sale = Sale::whereKey($payment->sale_id)->lockForUpdate()->firstOrFail();

            // Claim vouchers held back pending confirmation.
            $heldItems = $sale->items()->whereNull('voucher_id')->get();
            foreach ($heldItems as $item) {
                if (! $item->plan_id) {
                    continue;
                }
                $plan = Plan::find($item->plan_id);
                $claimed = $this->vouchers->claimForSale($plan, $item->qty);
                $first = true;
                foreach ($claimed as $voucher) {
                    if ($first) {
                        $item->update(['voucher_id' => $voucher->id]);
                        $this->provisioner->provision($voucher);
                        $first = false;
                    } else {
                        $sale->items()->create([
                            'team_id' => $sale->team_id,
                            'plan_id' => $plan->id,
                            'voucher_id' => $voucher->id,
                            'qty' => 1,
                            'unit_price' => $item->unit_price,
                            'line_total' => $item->unit_price,
                        ]);
                        $this->provisioner->provision($voucher);
                    }
                    $voucher->update(['sold_at' => $voucher->sold_at ?? now()]);
                }
            }

            $sale->refresh();
            if ($sale->payments()->where('status', '!=', PaymentStatus::Confirmed->value)->doesntExist()) {
                $sale->update(['status' => SaleStatus::Paid]);
            }

            $this->activity->log('payment.confirmed', $sale->tenant, $confirmedBy, $payment);

            return $sale->fresh();
        });
    }

    public function rejectPayment(Payment $payment, User $rejectedBy, ?string $reason = null): Sale
    {
        return DB::transaction(function () use ($payment, $rejectedBy, $reason) {
            $payment->update([
                'status' => PaymentStatus::Failed,
                'confirmed_by' => $rejectedBy->id,
                'confirmed_at' => now(),
            ]);

            $sale = $payment->sale;
            if ($sale->payments()->where('status', PaymentStatus::Confirmed->value)->doesntExist()) {
                $sale->update(['status' => SaleStatus::Failed]);
            }

            $this->activity->log('payment.rejected', $sale->tenant, $rejectedBy, $payment, ['reason' => $reason]);

            return $sale->fresh();
        });
    }

    /**
     * Void a sale (immutable ledger: reverse, never edit). Vouchers
     * are disabled on router + app; payments reversed.
     */
    public function voidSale(Sale $sale, User $voidedBy, string $reason): Sale
    {
        $vouchers = DB::transaction(function () use ($sale, $voidedBy, $reason) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            abort_if($sale->status === SaleStatus::Void, 422, 'Sale is already void.');

            $sale->payments()->where('status', PaymentStatus::Confirmed->value)
                ->update(['status' => PaymentStatus::Reversed->value]);

            $sale->update([
                'status' => SaleStatus::Void,
                'voided_by' => $voidedBy->id,
                'voided_at' => now(),
                'void_reason' => $reason,
            ]);

            $this->activity->log('sale.voided', $sale->tenant, $voidedBy, $sale, ['reason' => $reason]);

            $vouchers = $sale->items()->whereNotNull('voucher_id')->with('voucher')->get()
                ->map(fn ($item) => $item->voucher)->filter();

            foreach ($vouchers as $voucher) {
                $this->vouchers->disable($voucher);
            }

            return [$sale->fresh(), $vouchers];
        });

        [$sale, $vouchers] = $vouchers;

        foreach ($vouchers as $voucher) {
            $this->provisioner->disable($voucher);
        }

        return $sale;
    }

    public function refundSale(Sale $sale, User $refundedBy, string $reason): Sale
    {
        return DB::transaction(function () use ($sale, $refundedBy, $reason) {
            $sale->update([
                'status' => SaleStatus::Refunded,
                'voided_by' => $refundedBy->id,
                'voided_at' => now(),
                'void_reason' => $reason,
            ]);

            $this->activity->log('sale.refunded', $sale->tenant, $refundedBy, $sale, ['reason' => $reason]);

            return $sale->fresh();
        });
    }

    /**
     * @param  array{name?: string|null, phone?: string|null, email?: string|null}  $data
     */
    protected function resolveCustomer(Team $team, array $data): ?Customer
    {
        if (empty($data['phone']) && empty($data['email']) && empty($data['name'])) {
            return null;
        }

        if (! empty($data['phone'])) {
            $existing = Customer::query()
                ->where('team_id', $team->id)
                ->where('phone', $data['phone'])
                ->first();

            if ($existing) {
                if ($existing->blacklisted) {
                    throw ValidationException::withMessages([
                        'customer_phone' => 'This customer is blacklisted'.($existing->blacklist_reason ? " ({$existing->blacklist_reason})" : '').' — sale blocked.',
                    ]);
                }

                return $existing;
            }
        }

        return Customer::create([
            'team_id' => $team->id,
            'name' => $data['name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
        ]);
    }
}
