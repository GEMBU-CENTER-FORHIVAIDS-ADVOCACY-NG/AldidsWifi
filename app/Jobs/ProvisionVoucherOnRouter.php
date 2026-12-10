<?php

namespace App\Jobs;

use App\Models\Team;
use App\Models\Voucher;
use App\Services\RouterProvisioner;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProvisionVoucherOnRouter implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(
        public int $teamId,
        public int $voucherId,
        public string $action = 'provision',
    ) {
        $this->onQueue('router');
    }

    public function handle(RouterProvisioner $provisioner, TenantContext $context): void
    {
        $team = Team::find($this->teamId);

        if (! $team) {
            return;
        }

        $context->run($team, function () use ($provisioner) {
            $voucher = Voucher::find($this->voucherId);

            if (! $voucher) {
                return;
            }

            $ok = $this->action === 'disable'
                ? $provisioner->disable($voucher, queueRetry: false)
                : $provisioner->provision($voucher, queueRetry: false);

            if (! $ok) {
                throw new \RuntimeException('Router provisioning failed; will retry.');
            }
        });
    }
}
