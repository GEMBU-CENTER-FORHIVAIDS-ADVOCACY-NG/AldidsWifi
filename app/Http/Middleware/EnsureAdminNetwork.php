<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional management-network restriction for admin routes.
 * Set ADMIN_ALLOWLIST in .env to a comma-separated list of IPs or
 * CIDRs (e.g. ADMIN_ALLOWLIST=192.168.88.0/24,10.0.0.5). Empty =
 * disabled (everyone allowed). Public portal/webhook routes never
 * carry this middleware.
 */
class EnsureAdminNetwork
{
    public function handle(Request $request, Closure $next): Response
    {
        $allowlist = config('aldidswifi.admin_allowlist', []);

        if ($allowlist === []) {
            return $next($request);
        }

        abort_unless(IpUtils::checkIp($request->ip() ?? '', $allowlist), 403, 'This area is restricted to the management network.');

        return $next($request);
    }
}
