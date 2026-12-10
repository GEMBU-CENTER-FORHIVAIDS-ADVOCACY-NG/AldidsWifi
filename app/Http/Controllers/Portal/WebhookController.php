<?php

namespace App\Http\Controllers\Portal;

use App\Enums\GatewayProvider;
use App\Http\Controllers\Controller;
use App\Models\PaymentGateway;
use App\Models\Sale;
use App\Models\Team;
use App\Payments\PaymentGatewayFactory;
use App\Services\PaymentCompletionService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class WebhookController extends Controller
{
    public function __invoke(Request $request, string $tenant, string $provider, PaymentGatewayFactory $factory, PaymentCompletionService $completion, TenantContext $context): JsonResponse
    {
        $team = Team::where('slug', $tenant)->firstOrFail();
        $context->set($team);

        $providerEnum = GatewayProvider::from($provider);
        $config = PaymentGateway::query()
            ->where('team_id', $team->id)
            ->where('provider', $providerEnum->value)
            ->firstOrFail();

        $driver = $factory->make($config);
        $signature = $providerEnum === GatewayProvider::Paystack
            ? $request->header('x-paystack-signature')
            : $request->header('verif-hash');

        abort_unless($driver->verifyWebhookSignature($request->getContent(), $signature, $config), 401, 'Invalid webhook signature.');

        $payload = $request->json()->all();
        $reference = $payload['data']['reference'] ?? $payload['tx_ref'] ?? $payload['data']['tx_ref'] ?? null;

        if (! $reference) {
            return response()->json(['received' => true]);
        }

        $sale = Sale::query()->where('team_id', $team->id)->where('reference', $reference)->first();

        if ($sale) {
            try {
                $completion->verifyAndComplete($sale, $config);
            } catch (RuntimeException) {
                // Leave for the poller to reconcile; ACK so the gateway stops retrying.
            }
        }

        return response()->json(['received' => true]);
    }
}
