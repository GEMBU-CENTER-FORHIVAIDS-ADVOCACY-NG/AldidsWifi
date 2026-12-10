<?php

namespace App\Support;

use App\Models\Team;

/**
 * Signed token baked into each tenant's router login.html and
 * validated on the portal. Binds mac/ip/link-login/link-orig and
 * expires after a short window.
 */
class PortalToken
{
    /**
     * @return array{token: string, expires_at: int}
     */
    public function issue(Team $team, string $mac, string $ip, string $linkLogin, string $linkOrig, int $ttlMinutes = 30): array
    {
        $expiresAt = now()->addMinutes($ttlMinutes)->getTimestamp();

        $payload = [
            'tenant_id' => $team->id,
            'slug' => $team->slug,
            'mac' => $mac,
            'ip' => $ip,
            'link_login' => $linkLogin,
            'link_orig' => $linkOrig,
            'exp' => $expiresAt,
        ];

        $json = json_encode($payload);
        if ($json === false) {
            throw new \RuntimeException('Could not encode portal token payload.');
        }

        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $encoded, $this->key());

        return ['token' => $encoded.'.'.$signature, 'expires_at' => $expiresAt];
    }

    /**
     * @return array<string, mixed>|null decoded payload when valid, else null
     */
    public function verify(string $token, ?int $teamId = null): ?array
    {
        $parts = explode('.', $token, 2);

        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $signature] = $parts;

        if (! hash_equals(hash_hmac('sha256', $encoded, $this->key()), $signature)) {
            return null;
        }

        $json = base64_decode(strtr($encoded, '-_', '+/'), true);

        if ($json === false) {
            return null;
        }

        $payload = json_decode($json, true);

        if (! is_array($payload) || ($payload['exp'] ?? 0) < now()->timestamp) {
            return null;
        }

        if ($teamId !== null && ($payload['tenant_id'] ?? null) !== $teamId) {
            return null;
        }

        return $payload;
    }

    /**
     * link-login must point at the tenant's own hotspot (prevents
     * open-redirect / cross-tenant abuse) when the router is known.
     */
    public function linkLoginMatchesTenant(string $linkLogin, ?string $hotspotDnsName, ?string $routerHost): bool
    {
        $host = parse_url($linkLogin, PHP_URL_HOST);

        if (! $host) {
            return false;
        }

        $allowed = array_filter([$hotspotDnsName, $routerHost]);

        return $allowed === [] || in_array($host, $allowed, true);
    }

    protected function key(): string
    {
        return (string) config('app.key');
    }
}
