<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Admin UI network allow-list
    |--------------------------------------------------------------------------
    |
    | Comma-separated IPs/CIDRs allowed to reach admin/management routes
    | (ADMIN_ALLOWLIST=192.168.88.0/24,10.0.0.5). Empty disables the
    | check. Public portal and gateway webhook routes are unaffected.
    |
    */

    'admin_allowlist' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ADMIN_ALLOWLIST', '')),
    ))),
];
