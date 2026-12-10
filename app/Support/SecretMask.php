<?php

namespace App\Support;

class SecretMask
{
    /**
     * Mask a secret for display: keeps a short prefix and last 4 chars,
     * e.g. sk_live_****abcd. Returns null for empty secrets.
     */
    public static function mask(?string $secret): ?string
    {
        if ($secret === null || $secret === '') {
            return null;
        }

        $prefix = '';

        foreach (['sk_live_', 'sk_test_', 'pk_live_', 'pk_test_', 'FLWSECK_TEST-', 'FLWSECK-'] as $candidate) {
            if (str_starts_with($secret, $candidate)) {
                $prefix = $candidate;
                break;
            }
        }

        return $prefix.'****'.substr($secret, -4);
    }
}
