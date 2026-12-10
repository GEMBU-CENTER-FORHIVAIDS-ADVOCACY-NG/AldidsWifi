<?php

namespace App\Support;

use App\Enums\QrMode;
use App\Models\Voucher;

class QrPayloadBuilder
{
    /**
     * Auto-login URL opened by MikroTik hotspot when scanned while
     * connected to the hotspot SSID.
     */
    public function autoLogin(Voucher $voucher, string $hotspotBaseUrl): string
    {
        $password = $voucher->password ?: $voucher->code;

        return rtrim($hotspotBaseUrl, '/').'/login?username='.urlencode($voucher->code)
            .'&password='.urlencode($password);
    }

    public function plainCode(Voucher $voucher): string
    {
        return $voucher->password ? "{$voucher->code}:{$voucher->password}" : $voucher->code;
    }

    /**
     * Wi-Fi join payload: WIFI:T:nopass;S:<ssid>;
     */
    public function wifiJoin(string $ssid, bool $secured = false, ?string $password = null): string
    {
        $escape = fn (string $value): string => str_replace(
            ['\\', ';', ',', ':', '"'],
            ['\\\\', '\\;', '\\,', '\\:', '\\"'],
            $value,
        );

        $type = $secured ? 'WPA' : 'nopass';
        $payload = 'WIFI:T:'.$type.';S:'.$escape($ssid).';';

        if ($secured && $password !== null) {
            $payload .= 'P:'.$escape($password).';';
        }

        return $payload.';';
    }

    public function build(QrMode $mode, Voucher $voucher, string $hotspotBaseUrl, string $ssid, string $portalUrl): string
    {
        return match ($mode) {
            QrMode::AutoLogin => $this->autoLogin($voucher, $hotspotBaseUrl),
            QrMode::PlainCode => $this->plainCode($voucher),
            QrMode::WifiJoin => $this->wifiJoin($ssid),
            QrMode::PortalLink => rtrim($portalUrl, '/'),
        };
    }
}
