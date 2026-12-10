<?php

namespace App\Support;

/**
 * Strips sensitive keys from gateway payloads before they are
 * stored on payments.raw (or logged). Drops authorization objects
 * (card tokens/bin/last4), secrets, passwords, tokens and API keys
 * at any nesting depth; keeps references, amounts and statuses.
 */
class PayloadSanitizer
{
    public static function sanitize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $clean = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && self::isSensitive($key)) {
                continue;
            }

            $clean[$key] = self::sanitize($item);
        }

        return $clean;
    }

    protected static function isSensitive(string $key): bool
    {
        $key = strtolower($key);

        foreach (['secret', 'password', 'passwd', 'token', 'authorization', 'api_key', 'apikey', 'credential', 'signature', 'private_key'] as $needle) {
            if (str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }
}
