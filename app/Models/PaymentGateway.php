<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\GatewayMode;
use App\Enums\GatewayProvider;
use App\Support\SecretMask;
use Database\Factories\PaymentGatewayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-tenant gateway credentials. Secrets are encrypted at rest and
 * must never be sent to the frontend (see toPublicArray()).
 *
 * @property int $id
 * @property int $team_id
 * @property GatewayProvider $provider
 * @property bool $enabled
 * @property GatewayMode $mode
 * @property string|null $public_key
 * @property string|null $secret_key
 * @property string|null $webhook_secret
 * @property array<string, mixed>|null $extra
 */
#[Fillable(['team_id', 'provider', 'enabled', 'mode', 'public_key', 'secret_key', 'webhook_secret', 'extra'])]
class PaymentGateway extends Model
{
    /** @use HasFactory<PaymentGatewayFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * Safe representation for the admin UI: secrets masked, never raw.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider->value,
            'enabled' => $this->enabled,
            'mode' => $this->mode->value,
            'publicKey' => $this->public_key,
            'maskedSecretKey' => SecretMask::mask($this->secret_key),
            'hasSecretKey' => ! empty($this->secret_key),
            'maskedWebhookSecret' => SecretMask::mask($this->webhook_secret),
            'hasWebhookSecret' => ! empty($this->webhook_secret),
            'isDefault' => (bool) data_get($this->extra, 'is_default', false),
            'minAmount' => isset($this->extra['min_amount'])
                ? number_format((float) $this->extra['min_amount'], 2, '.', '')
                : null,
            'maxAmount' => isset($this->extra['max_amount'])
                ? number_format((float) $this->extra['max_amount'], 2, '.', '')
                : null,
            'feePassThrough' => (bool) data_get($this->extra, 'fee_pass_through', false),
            'feePct' => isset($this->extra['fee_pct'])
                ? number_format((float) $this->extra['fee_pct'], 2, '.', '')
                : null,
        ];
    }

    /**
     * Basic key-prefix vs mode sanity check (e.g. sk_test_ in live mode).
     */
    public function keyModeMismatch(): bool
    {
        $key = $this->secret_key ?? '';

        if ($this->mode === GatewayMode::Live && str_contains($key, '_test_')) {
            return true;
        }

        return $this->mode === GatewayMode::Test && str_contains($key, '_live_');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => GatewayProvider::class,
            'enabled' => 'boolean',
            'mode' => GatewayMode::class,
            'secret_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'extra' => 'array',
        ];
    }
}
