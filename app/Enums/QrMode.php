<?php

namespace App\Enums;

enum QrMode: string
{
    case AutoLogin = 'auto_login';
    case PlainCode = 'plain_code';
    case WifiJoin = 'wifi_join';
    case PortalLink = 'portal_link';
}
