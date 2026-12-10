<?php

namespace App\Console\Commands;

use App\Enums\SaleChannel;
use App\Enums\SaleStatus;
use App\Models\PaymentGateway;
use App\Models\Sale;
use App\Models\Team;
use App\Services\PaymentCompletionService;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use RuntimeException;

class SalesReconcilePendingCommand extends Command
{
    protected $signature = 'sales:reconcile-pending {--minutes=2 : Verify pending sales older than N minutes}';

    protected $description = 'Poll gateways to verify pending online sales (callback may have been lost)';

    public function handle(PaymentCompletionService $completion, TenantContext $context): int
    {
        $cutoff = now()->subMinutes((int) $this->option('minutes'));

        Team::query()->each(function (Team $team) use ($completion, $context, $cutoff) {
            $context->run($team, function () use ($completion, $team, $cutoff) {
                $pending = Sale::query()
                    ->where('team_id', $team->id)
                    ->where('channel', SaleChannel::Portal->value)
                    ->where('status', SaleStatus::Pending->value)
                    ->whereNotNull('reference')
                    ->where('created_at', '<=', $cutoff)
                    ->get();

                foreach ($pending as $sale) {
                    $config = PaymentGateway::query()
                        ->where('team_id', $team->id)
                        ->where('enabled', true)
                        ->get()
                        ->first(fn (PaymentGateway $gateway) => $gateway->provider->value === $this->providerFromReference($sale));

                    if (! $config) {
                        continue;
                    }

                    try {
                        $completion->verifyAndComplete($sale, $config);
                        $this->info("{$sale->reference}: verified paid");
                    } catch (RuntimeException $e) {
                        // Gateway says not successful yet / unreachable:
                        // leave pending for the next pass (offline queue).
                        $this->warn("{$sale->reference}: {$e->getMessage()}");
                    }
                }
            });
        });

        return self::SUCCESS;
    }

    protected function providerFromReference(Sale $sale): ?string
    {
        // References are prefixed PS-/FW- at creation (see PortalController).
        return match (true) {
            str_starts_with((string) $sale->reference, 'FW-') => 'flutterwave',
            default => 'paystack',
        };
    }
}
