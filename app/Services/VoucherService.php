<?php

namespace App\Services;

use App\Enums\VoucherStatus;
use App\Models\Plan;
use App\Models\Team;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Support\VoucherCodeGenerator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoucherService
{
    public function __construct(
        protected VoucherCodeGenerator $generator,
    ) {}

    /**
     * Bulk-generate a batch of unused vouchers for a plan.
     */
    public function generateBatch(
        Team $team,
        Plan $plan,
        User $creator,
        int $quantity,
        ?string $prefix = null,
        int $codeLength = 10,
        bool $withPassword = false,
    ): VoucherBatch {
        return DB::transaction(function () use ($team, $plan, $creator, $quantity, $prefix, $codeLength, $withPassword) {
            $maxVouchers = $team->limits['max_vouchers'] ?? null;
            if ($maxVouchers && Voucher::query()->where('team_id', $team->id)->count() + $quantity > (int) $maxVouchers) {
                throw ValidationException::withMessages([
                    'quantity' => 'This would exceed the tenant voucher limit of '.$maxVouchers.' vouchers.',
                ]);
            }

            $batch = VoucherBatch::create([
                'team_id' => $team->id,
                'plan_id' => $plan->id,
                'quantity' => $quantity,
                'prefix' => $prefix,
                'code_length' => $codeLength,
                'created_by' => $creator->id,
            ]);

            $rows = [];

            for ($i = 0; $i < $quantity; $i++) {
                $rows[] = [
                    'team_id' => $team->id,
                    'plan_id' => $plan->id,
                    'batch_id' => $batch->id,
                    'code' => $this->generator->uniqueCode($team->id, $prefix, $codeLength),
                    'password' => $withPassword ? $this->generator->password() : null,
                    'status' => VoucherStatus::Unused->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            Voucher::insert($rows);

            return $batch;
        });
    }

    /**
     * Claim $quantity usable vouchers for a plan: unused pool rows
     * first, on-demand generation to fill any shortfall. Call inside
     * the caller's transaction (sale creation) so a failure rolls back.
     *
     * @return Collection<int, Voucher>
     */
    public function claimForSale(Plan $plan, int $quantity, ?int $batchId = null): Collection
    {
        $claimed = Voucher::query()
            ->where('team_id', $plan->team_id)
            ->where('plan_id', $plan->id)
            ->where('status', VoucherStatus::Unused->value)
            ->orderBy('id')
            ->lockForUpdate()
            ->limit($quantity)
            ->get();

        $claimed->each(function (Voucher $voucher) {
            $voucher->update([
                'status' => VoucherStatus::Sold,
                'sold_at' => now(),
            ]);
        });

        $shortfall = $quantity - $claimed->count();

        for ($i = 0; $i < $shortfall; $i++) {
            $claimed->push(Voucher::create([
                'team_id' => $plan->team_id,
                'plan_id' => $plan->id,
                'batch_id' => $batchId,
                'code' => $this->generator->uniqueCode($plan->team_id, null, 10),
                'password' => null,
                'status' => VoucherStatus::Sold,
                'sold_at' => now(),
                // On-demand vouchers inherit the plan's origin so
                // provisioning uses the right channel (e.g. Userman).
                'source' => $plan->source ?? 'app',
            ]));
        }

        return $claimed;
    }

    public function disable(Voucher $voucher): Voucher
    {
        $voucher->update(['status' => VoucherStatus::Disabled]);

        return $voucher;
    }

    /**
     * Expire vouchers whose expiry has passed. Returns the count.
     * Caller sets tenant context (or runs cross-tenant without one).
     */
    public function expireDue(): int
    {
        return Voucher::query()
            ->withoutGlobalScope('tenant')
            ->whereIn('status', [VoucherStatus::Unused->value, VoucherStatus::Sold->value, VoucherStatus::Active->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => VoucherStatus::Expired->value]);
    }

    /**
     * Inventory counts per status for a plan (or tenant when null).
     *
     * @return array<string, int>
     */
    public function inventoryCounts(?Plan $plan = null): array
    {
        $query = Voucher::query();

        if ($plan !== null) {
            $query->where('plan_id', $plan->id);
        }

        $counts = $query->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $result = [];
        foreach (VoucherStatus::cases() as $status) {
            $result[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        return $result;
    }
}
