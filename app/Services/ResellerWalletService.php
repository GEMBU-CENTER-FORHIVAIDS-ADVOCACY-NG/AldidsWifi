<?php

namespace App\Services;

use App\Enums\ResellerTransactionType;
use App\Models\Reseller;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Prepaid reseller wallet: top-ups and purchases are ledger rows
 * (reseller_transactions) with the running balance recorded.
 * Balance may go negative only down to -credit_limit.
 */
class ResellerWalletService
{
    public function __construct(
        protected ActivityLogger $activity,
    ) {}

    public function topup(Reseller $reseller, float $amount, ?User $actor = null, ?string $reference = null, ?string $notes = null): Reseller
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Top-up amount must be positive.']);
        }

        return DB::transaction(function () use ($reseller, $amount, $actor, $reference, $notes) {
            $locked = Reseller::query()->whereKey($reseller->id)->lockForUpdate()->firstOrFail();
            $locked->increment('wallet_balance', $amount);

            $locked->transactions()->create([
                'team_id' => $locked->team_id,
                'type' => ResellerTransactionType::Topup,
                'amount' => round($amount, 2),
                'balance_after' => $locked->fresh()->wallet_balance,
                'reference' => $reference,
                'notes' => $notes,
            ]);

            $this->activity->log('reseller.topup', $locked->tenant, $actor, $locked, ['amount' => $amount]);

            return $locked->fresh();
        });
    }

    public function payout(Reseller $reseller, float $amount, ?User $actor = null, ?string $notes = null): Reseller
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Payout amount must be positive.']);
        }

        return DB::transaction(function () use ($reseller, $amount, $actor, $notes) {
            $locked = Reseller::query()->whereKey($reseller->id)->lockForUpdate()->firstOrFail();
            $this->assertFunds($locked, $amount);
            $locked->decrement('wallet_balance', $amount);

            $locked->transactions()->create([
                'team_id' => $locked->team_id,
                'type' => ResellerTransactionType::Payout,
                'amount' => round(-$amount, 2),
                'balance_after' => $locked->fresh()->wallet_balance,
                'notes' => $notes,
            ]);

            $this->activity->log('reseller.payout', $locked->tenant, $actor, $locked, ['amount' => $amount]);

            return $locked->fresh();
        });
    }

    /**
     * Deduct a purchase total from the wallet (called inside the
     * sale transaction with the reseller row locked by the caller
     * via lockForUpdate in PosSaleService — here we re-lock to be safe
     * under the same DB transaction).
     */
    public function chargePurchase(Reseller $reseller, float $total, ?string $reference = null): void
    {
        $locked = Reseller::query()->whereKey($reseller->id)->lockForUpdate()->firstOrFail();
        $this->assertFunds($locked, $total);
        $locked->decrement('wallet_balance', $total);

        $locked->transactions()->create([
            'team_id' => $locked->team_id,
            'type' => ResellerTransactionType::Purchase,
            'amount' => round(-$total, 2),
            'balance_after' => $locked->fresh()->wallet_balance,
            'reference' => $reference,
        ]);
    }

    protected function assertFunds(Reseller $reseller, float $amount): void
    {
        $available = ((float) $reseller->wallet_balance) + ((float) $reseller->credit_limit);

        if ($available < $amount) {
            throw ValidationException::withMessages([
                'amount' => 'Insufficient wallet balance (available '.number_format($available, 2).'). Top up the reseller wallet first.',
            ]);
        }
    }
}
