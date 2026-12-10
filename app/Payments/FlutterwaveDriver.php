<?php

namespace App\Payments;

use App\Models\PaymentGateway;
use App\Models\Sale;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FlutterwaveDriver implements PaymentGatewayDriver
{
    private string $baseUrl = 'https://api.flutterwave.com/v3';

    public function initialize(Sale $sale, PaymentGateway $config, string $callbackUrl): array
    {
        try {
            $response = Http::withToken($config->secret_key)
                ->timeout(15)
                ->post("{$this->baseUrl}/payments", [
                    'tx_ref' => $sale->reference,
                    'amount' => (float) $sale->total,
                    'currency' => $sale->currency ?: 'NGN',
                    'redirect_url' => $callbackUrl,
                    'payment_options' => 'card,banktransfer,ussd',
                    'customer' => [
                        'email' => $sale->customer?->email ?: 'customer@example.com',
                        'name' => $sale->customer?->name ?: 'Customer',
                    ],
                    'meta' => [
                        'sale_id' => $sale->id,
                        'team_id' => $sale->team_id,
                    ],
                ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not reach Flutterwave: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed() || $response->json('status') !== 'success') {
            throw new RuntimeException('Flutterwave initialize failed: '.($response->json('message') ?? $response->body()));
        }

        return [
            'authorization_url' => $response->json('data.link'),
            'reference' => $sale->reference,
            'gateway_ref' => (string) ($response->json('data.id') ?? $sale->reference),
        ];
    }

    /**
     * @return array{success: bool, amount: float, currency: string, reference: string, fee: float, raw: array<string, mixed>}
     */
    public function verify(string $reference, PaymentGateway $config): array
    {
        try {
            $response = Http::withToken($config->secret_key)
                ->timeout(15)
                ->get("{$this->baseUrl}/transactions/verify_by_reference", ['tx_ref' => $reference]);
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not reach Flutterwave: '.$e->getMessage(), previous: $e);
        }

        $data = $response->json('data') ?? [];

        return [
            'success' => ($data['status'] ?? null) === 'successful',
            'amount' => isset($data['amount']) ? (float) $data['amount'] : 0.0,
            'currency' => $data['currency'] ?? '',
            'reference' => $data['tx_ref'] ?? $reference,
            'fee' => isset($data['fee']) ? (float) $data['fee'] : 0.0,
            'raw' => $data,
        ];
    }

    public function verifyWebhookSignature(string $rawBody, ?string $signatureHeader, PaymentGateway $config): bool
    {
        // Flutterwave sends the configured secret hash in the verif-hash header.
        if (! $signatureHeader || ! $config->webhook_secret) {
            return false;
        }

        return hash_equals($config->webhook_secret, $signatureHeader);
    }
}
