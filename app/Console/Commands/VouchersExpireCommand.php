<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Models\Voucher;
use App\Services\VoucherService;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class VouchersExpireCommand extends Command
{
    protected $signature = 'vouchers:expire';

    protected $description = 'Expire vouchers past their expiry (per tenant)';

    public function handle(VoucherService $vouchers, TenantContext $context): int
    {
        Team::query()->each(function (Team $team) use ($context) {
            $context->run($team, function () use ($team) {
                // Scope to this tenant explicitly.
                $count = Voucher::query()
                    ->where('team_id', $team->id)
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<=', now())
                    ->whereIn('status', ['unused', 'sold', 'active'])
                    ->update(['status' => 'expired']);

                if ($count > 0) {
                    $this->info("{$team->slug}: expired {$count} voucher(s)");
                }
            });
        });

        return self::SUCCESS;
    }
}
