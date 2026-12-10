<?php

namespace App\Support;

use App\Models\Plan;

class RateLimitBuilder
{
    /**
     * Build a MikroTik rate-limit string ("upload/download"-style is
     * "rx/tx" on RouterOS hotspot profiles: actually `rate-limit`
     * for hotspot user profiles is "upload/download").
     * Examples: 512k/1M, 5M/10M, 1M/1M.
     */
    public function build(?int $uploadBps, ?int $downloadBps): ?string
    {
        if ($uploadBps === null && $downloadBps === null) {
            return null;
        }

        $upload = $uploadBps !== null ? $this->format($uploadBps) : '';
        $download = $downloadBps !== null ? $this->format($downloadBps) : '';

        return "{$upload}/{$download}";
    }

    public function forPlan(Plan $plan): ?string
    {
        return $plan->rate_limit ?: null;
    }

    public function format(int $bps): string
    {
        if ($bps >= 1_000_000_000) {
            return rtrim(rtrim(number_format($bps / 1_000_000_000, 1, '.', ''), '0'), '.').'G';
        }

        if ($bps >= 1_000_000) {
            return rtrim(rtrim(number_format($bps / 1_000_000, 1, '.', ''), '0'), '.').'M';
        }

        if ($bps >= 1_000) {
            return rtrim(rtrim(number_format($bps / 1_000, 1, '.', ''), '0'), '.').'k';
        }

        return (string) $bps;
    }

    /**
     * RouterOS uptime/duration syntax from minutes: 45 -> 45m,
     * 90 -> 1h30m, 1440 -> 1d, 10080 -> 1w.
     */
    public function duration(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0m';
        }

        $weeks = intdiv($minutes, 10080);
        $minutes %= 10080;
        $days = intdiv($minutes, 1440);
        $minutes %= 1440;
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        $out = '';
        if ($weeks > 0) {
            $out .= "{$weeks}w";
        }
        if ($days > 0) {
            $out .= "{$days}d";
        }
        if ($hours > 0) {
            $out .= "{$hours}h";
        }
        if ($mins > 0 || $out === '') {
            $out .= "{$mins}m";
        }

        return $out;
    }

    /**
     * Parse a RouterOS duration ("1w2d3h4m", "45m", "none") to minutes.
     */
    public function parseDuration(string $value): ?int
    {
        $value = trim($value);

        if ($value === '' || strtolower($value) === 'none') {
            return null;
        }

        if (! preg_match_all('/(\d+)\s*(w|d|h|m|s)/', $value, $matches, PREG_SET_ORDER)) {
            return null;
        }

        $minutes = 0;

        foreach ($matches as $match) {
            $minutes += ((int) $match[1]) * match ($match[2]) {
                'w' => 10080,
                'd' => 1440,
                'h' => 60,
                'm' => 1,
                default => 0, // seconds alone do not make a minute
            };
        }

        return $minutes > 0 ? $minutes : null;
    }

    /**
     * Parse a user-entered rate like "512k", "5M", "1G", "512000" to bps.
     */
    public function parse(string $value): ?int
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (! preg_match('/^(\d+(?:\.\d+)?)\s*([kKmMgG]?)$/', $value, $m)) {
            return null;
        }

        $multiplier = match (strtolower($m[2])) {
            'k' => 1_000,
            'm' => 1_000_000,
            'g' => 1_000_000_000,
            default => 1,
        };

        return (int) round(((float) $m[1]) * $multiplier);
    }
}
