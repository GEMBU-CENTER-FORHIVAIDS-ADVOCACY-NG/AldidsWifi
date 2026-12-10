<?php

namespace App\Services;

use App\Models\Router;
use App\Models\Team;

/**
 * Generates the MikroTik hotspot `login.html` (strategy A): when a
 * client hits the captive portal, the router serves this page and it
 * immediately redirects to the tenant portal with the RouterOS
 * variables substituted (mac/ip/link-login/link-orig/error).
 *
 * Upload the generated file to the router hotspot html directory
 * (WebFig → Files → hotspot/login.html, or FTP) — back up the
 * original first. The portal base URL must be reachable from
 * hotspot clients (LAN/VPN IP of the app server, in the walled
 * garden), not a developer hostname like `.test`.
 */
class HotspotLoginPageService
{
    public function generate(Team $team, Router $router, string $portalBaseUrl): string
    {
        $portalUrl = rtrim($portalBaseUrl, '/').'/p/'.$team->slug;
        $title = htmlspecialchars($team->name, ENT_QUOTES);

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>{$title} Wi-Fi</title>
<meta http-equiv="Cache-Control" content="no-cache">
<script>
var portal = '{$portalUrl}'
    + '?mac=' + encodeURIComponent('\$(mac)')
    + '&ip=' + encodeURIComponent('\$(ip)')
    + '&link-login=' + encodeURIComponent('\$(link-login)')
    + '&link-orig=' + encodeURIComponent('\$(link-orig)')
    + '&error=' + encodeURIComponent('\$(error)');
location.href = portal;
</script>
<noscript><meta http-equiv="refresh" content="0;url={$portalUrl}?mac=\$(mac)&ip=\$(ip)&link-login=\$(link-login)&link-orig=\$(link-orig)"></noscript>
</head>
<body>
<p>Connecting to {$title} Wi-Fi… <a href="{$portalUrl}">Continue</a></p>
</body>
</html>
HTML;
    }
}
