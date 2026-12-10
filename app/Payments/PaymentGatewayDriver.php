<?php

namespace App\Payments;

use App\Models\PaymentGateway;
use App\Models\Sale;

interface PaymentGatewayDriver
{
    /**
     * Initialize a hosted checkout. Returns the redirect URL + reference.
     *
     * @return array{authorization_url: string, reference: string, gateway_ref: string|null}
     */
    public function initialize(Sale $sale, PaymentGateway $config, string $callbackUrl): array;

    /**
     * Server-side verification of a reference.
     *
     * @return array{success: bool, amount: float, currency: string, reference: string, fee: float, raw: array<string, mixed>}
     */
    public function verify(string $reference, PaymentGateway $config): array;

    /**
     * Validate a webhook signature against the raw request body.
     */
    public function verifyWebhookSignature(string $rawBody, ?string $signatureHeader, PaymentGateway $config): bool;
}
