<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SaleStatus;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Sale;
use App\Payments\PaymentGatewayFactory;
use App\Support\ActivityLogger;
use App\Support\PayloadSanitizer;
use App\Support\ReceiptNumberService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Server-side verification + idempotent completion of an online sale.
 * Safe to call from callback, webhook and poller (row-locked, once-only).
 */
class PaymentCompletionService
{
    public function __construct(
        protected PaymentGatewayFactory $factory,
        protected VoucherService $vouchers,
        protected RouterProvisioner $provisioner,
        protected ReceiptNumberService $receipts,
        protected ActivityLogger $activity,
    ) {}

    /**
     * @param  array{success: bool, amount: float, currency: string, reference: string, fee: float, raw: array<string, mixed>}  $verification
     */
    public function completeFromVerification(Sale $sale, PaymentGateway $config, array $verification, PaymentMethod $method): Sale
    {
        if (! $verification['success']) {
            throw new RuntimeException('Gateway did not confirm a successful payment.');
        }

        if ($verification['reference'] !== $sale->reference) {
            throw new RuntimeException('Gateway reference does not match this sale.');
        }

        $expected = round((float) $sale->total, 2);
        $received = round((float) $verification['amount'], 2);

        if (abs($expected - $received) > 0.01) {
            throw new RuntimeException("Gateway amount {$received} does not match sale total {$expected}.");
        }

        if (! empty($verification['currency']) && ! empty($sale->currency)
            && strtoupper($verification['currency']) !== strtoupper($sale->currency)) {
            throw new RuntimeException('Gateway currency does not match this sale.');
        }

        $vouchers = [];
        $completed = DB::transaction(function () use ($sale, $config, $verification, $method, &$vouchers) {
            $locked = Sale::withoutGlobalScope('tenant')->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            // Idempotent: callback + webhook + poller may all race here.
            if ($locked->status === SaleStatus::Paid) {
                return $locked;
            }

            if ($locked->status === SaleStatus::Void || $locked->status === SaleStatus::Refunded) {
                throw new RuntimeException('Sale is already '.$locked->status->value.'.');
            }

            $paymentData = [
                'team_id' => $locked->team_id,
                'method' => $method,
                'amount' => $verification['amount'],
                'fee' => $verification['fee'],
                'status' => PaymentStatus::Confirmed,
                'reference' => $locked->reference,
                'gateway_ref' => $verification['raw']['id'] ?? $verification['reference'],
                'confirmed_at' => now(),
                'raw' => PayloadSanitizer::sanitize($verification['raw']),
            ];

            // Re-verification of an existing pending payment updates
            // that row instead of violating the unique reference.
            $existing = $locked->payments()
                ->where('reference', $locked->reference)
                ->where('method', $method->value)
                ->first();

            if ($existing) {
                $existing->update($paymentData);
            } else {
                $locked->payments()->create($paymentData);
            }

            // Assign vouchers to items that do not have one yet.
            foreach ($locked->items()->whereNull('voucher_id')->get() as $item) {
                $plan = Plan::withoutGlobalScope('tenant')->find($item->plan_id);
                if (! $plan) {
                    continue;
                }

                $claimed = $this->vouchers->claimForSale($plan, $item->qty);
                $first = true;
                foreach ($claimed as $voucher) {
                    $vouchers[] = $voucher;
                    if ($first) {
                        $item->update(['voucher_id' => $voucher->id]);
                        $first = false;
                    } else {
                        $locked->items()->create([
                            'team_id' => $locked->team_id,
                            'plan_id' => $plan->id,
                            'voucher_id' => $voucher->id,
                            'qty' => 1,
                            'unit_price' => $item->unit_price,
                            'line_total' => $item->unit_price,
                        ]);
                    }
                }
            }

            $locked->update([
                'status' => SaleStatus::Paid,
                'receipt_no' => $locked->receipt_no ?: $this->receipts->next($locked->tenant),
            ]);

            $this->activity->log('payment.completed', $locked->tenant, null, $locked, [
                'gateway' => $config->provider->value,
                'amount' => $verification['amount'],
                'fee' => $verification['fee'],
            ]);

            return $locked->fresh();
        });

        foreach ($vouchers as $voucher) {
            $this->provisioner->provision($voucher);
        }

        return $completed;
    }

    /**
     * Verify with the gateway and complete. Throws RuntimeException
     * when the gateway says the payment did not succeed.
     */
    public function verifyAndComplete(Sale $sale, PaymentGateway $config): Sale
    {
        $driver = $this->factory->make($config);
        $verification = $driver->verify($sale->reference, $config);

        $method = $config->provider->value === 'paystack'
            ? PaymentMethod::Paystack
            : PaymentMethod::Flutterwave;

        return $this->completeFromVerification($sale, $config, $verification, $method);
    }
}
