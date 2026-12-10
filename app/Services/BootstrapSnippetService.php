<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Generates the copy-paste RouterOS bootstrap script: enables REST/API
 * restricted to the app server, and creates a least-privilege API user.
 * The admin can then discard the (full-admin) credentials used to paste it.
 */
class BootstrapSnippetService
{
    /**
     * @return array{script: string, password: string, username: string}
     */
    public function generate(string $appServerIp, string $username = 'app-api', ?string $password = null, ?string $identity = null, ?string $timezone = null): array
    {
        $password ??= Str::random(24);

        $identityLine = $identity ? "/system identity set name=\"{$identity}\"\n" : '';
        $timezoneLines = $timezone
            ? "/system clock set time-zone-name={$timezone}\n"
            ."# NTP (time sync is critical for voucher expiry):\n"
            ."# RouterOS v7:  /system ntp client set enabled=yes  then add pool.ntp.org as a server\n"
            ."# RouterOS v6:  /system ntp client set enabled=yes primary-ntp=pool.ntp.org\n"
            : '';

        $script = <<<ROS
# AldidsWifi bootstrap — restricts RouterOS API to the app server ({$appServerIp})
# Run in a terminal on the router. Objects are tagged managed-by:aldidswifi.
# Fresh router: also set identity/timezone below. Existing router: skip those lines.
# RouterOS v6 has no 'rest' service — delete the rest/api-ssl lines there.

{$identityLine}{$timezoneLines}/ip service set [find name=rest] disabled=no address={$appServerIp}/32
/ip service set [find name=api-ssl] disabled=no address={$appServerIp}/32
/ip service set [find name=api] disabled=no address={$appServerIp}/32

/user group add name={$username}-group policy=api,rest,read,write,test,hotspot comment=managed-by:aldidswifi
/user add name={$username} group={$username}-group password="{$password}" comment=managed-by:aldidswifi

/ip firewall filter add chain=input src-address={$appServerIp}/32 protocol=tcp dst-port=443 action=accept comment=managed-by:aldidswifi
/ip firewall filter add chain=input src-address={$appServerIp}/32 protocol=tcp dst-port=8729 action=accept comment=managed-by:aldidswifi
ROS;

        return ['script' => $script, 'password' => $password, 'username' => $username];
    }
}
