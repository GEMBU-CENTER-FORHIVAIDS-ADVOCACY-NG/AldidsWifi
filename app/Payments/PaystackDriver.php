<?php

namespace App\Payments;

use App\Models\PaymentGateway;
use App\Models\Sale;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PaystackDriver implements PaymentGatewayDriver
{
    private string $baseUrl = 'https://api.paystack.co';

    public function initialize(Sale $sale, PaymentGateway $config, string $callbackUrl): array
    {
        $email = $sale->customer?->email ?: 'customer@example.com';

        try {
            $response = Http::withToken($config->secret_key)
                ->timeout(15)
                ->post("{$this->baseUrl}/transaction/initialize", [
                    'email' => $email,
                    'amount' => (int) round(((float) $sale->total) * 100),
                    'currency' => $sale->currency ?: 'NGN',
                    'reference' => $sale->reference,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'sale_id' => $sale->id,
                        'team_id' => $sale->team_id,
                    ],
                ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not reach Paystack: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed() || ! $response->json('status')) {
            throw new RuntimeException('Paystack initialize failed: '.($response->json('message') ?? $response->body()));
        }

        return [
            'authorization_url' => $response->json('data.authorization_url'),
            'reference' => $response->json('data.reference'),
            'gateway_ref' => $response->json('data.reference'),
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
                ->get("{$this->baseUrl}/transaction/verify/{$reference}");
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not reach Paystack: '.$e->getMessage(), previous: $e);
        }

        $data = $response->json('data') ?? [];

        return [
            'success' => ($data['status'] ?? null) === 'success',
            'amount' => isset($data['amount']) ? ((float) $data['amount']) / 100 : 0.0,
            'currency' => $data['currency'] ?? '',
            'reference' => $data['reference'] ?? $reference,
            'fee' => isset($data['fees']) ? ((float) $data['fees']) / 100 : 0.0,
            'raw' => $data,
        ];
    }

    public function verifyWebhookSignature(string $rawBody, ?string $signatureHeader, PaymentGateway $config): bool
    {
        if (! $signatureHeader || ! $config->secret_key) {
            return false;
        }

        // Paystack signs with the secret key: HMAC-SHA512 of the raw body.
        $expected = hash_hmac('sha512', $rawBody, $config->secret_key);

        return hash_equals($expected, $signatureHeader);
    }
}
