<?php

namespace App\Services;

use App\Enums\ConfigComponentStatus;
use App\Enums\ConfigRunType;
use App\Models\ConfigComponent;
use App\Models\ConfigRun;
use App\Models\Router;
use App\Models\User;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Router\RouterException;
use App\Support\ActivityLogger;

/**
 * Read-only scanner: reports each config component as ok|missing|drifted.
 * Never writes to the router. Conflicts are flagged, never overwritten.
 */
class RouterScanner
{
    /** Component keys in dependency order. */
    public const COMPONENTS = [
        'system-time',
        'ntp',
        'services',
        'bridge',
        'bridge-ports',
        'lan-address',
        'wan',
        'vlans',
        'dns',
        'ip-pool',
        'dhcp-server',
        'dhcp-network',
        'nat',
        'hotspot-server-profile',
        'hotspot-html-directory',
        'hotspot-user-profiles',
        'hotspot-server',
        'hotspot-users',
        'active-sessions',
        'walled-garden',
        'firewall',
        'firewall-app-server',
        'radius',
        'user-manager',
        'scheduler',
        'logging',
    ];

    public function __construct(
        protected RouterClientFactory $factory,
        protected ActivityLogger $activity,
    ) {}

    public function scan(Router $router, ?User $actor = null, ?RouterClient $client = null): ConfigRun
    {
        if ($router->isDisconnected()) {
            throw new RouterException('Router is disconnected. Reconnect it before scanning.');
        }

        $client ??= $this->factory->make($router);
        $diff = [];

        foreach (self::COMPONENTS as $key) {
            [$status, $error] = $this->detect($key, $client, $router);
            $diff[$key] = ['status' => $status->value, 'error' => $error];

            ConfigComponent::updateOrCreate(
                ['router_id' => $router->id, 'key' => $key],
                [
                    'team_id' => $router->team_id,
                    'status' => $status,
                    'last_checked_at' => now(),
                    'last_error' => $error,
                    'desired' => $this->desired($key, $router),
                ],
            );
        }

        $run = ConfigRun::create([
            'team_id' => $router->team_id,
            'router_id' => $router->id,
            'type' => ConfigRunType::Scan,
            'dry_run' => true,
            'diff' => $diff,
            'result' => 'Scan complete.',
            'user_id' => $actor?->id,
        ]);

        $this->activity->log('router.scanned', $router->tenant, $actor, $router);

        return $run;
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function detect(string $key, RouterClient $client, Router $router): array
    {
        try {
            return match ($key) {
                'system-time' => $this->nonEmpty($client, '/system/clock'),
                'ntp' => $this->ntpAndTimezone($client),
                'services' => $this->servicesEnabled($client),
                'bridge' => $this->hasAny($client, '/interface/bridge'),
                'bridge-ports' => $this->hasAny($client, '/interface/bridge/port'),
                'lan-address' => $this->hasAny($client, '/ip/address'),
                'wan' => $this->wanType($client, $router),
                'vlans' => $this->countInfo($client, '/interface/vlan', 'VLAN interface(s)', zeroOk: true),
                'dns' => $this->dnsAllowsRemote($client),
                'ip-pool' => $this->hasNamed($client, '/ip/pool', 'hotspot-pool'),
                'dhcp-server' => $this->hasAny($client, '/ip/dhcp-server'),
                'dhcp-network' => $this->hasAny($client, '/ip/dhcp-server/network'),
                'nat' => $this->natPresent($client),
                'hotspot-server-profile' => $this->hasAny($client, '/ip/hotspot/profile'),
                'hotspot-html-directory' => $this->hotspotHtmlDirectory($client),
                'hotspot-user-profiles' => $this->hasAny($client, '/ip/hotspot/user-profile'),
                'hotspot-server' => $this->hotspotServer($client),
                'hotspot-users' => $this->countInfo($client, '/ip/hotspot/user', 'hotspot user(s) (import candidates)', zeroOk: true),
                'active-sessions' => $this->countInfo($client, '/ip/hotspot/active', 'active hotspot session(s)', zeroOk: true),
                'walled-garden' => $this->hasAny($client, '/ip/hotspot/walled-garden'),
                'firewall' => $this->hasAny($client, '/ip/firewall/filter'),
                'firewall-app-server' => $this->firewallAppServer($client, $router),
                'radius' => $this->hasAny($client, '/radius'),
                'user-manager' => $this->userManager($client),
                'scheduler' => $this->schedulerAndScripts($client),
                'logging' => $this->countInfo($client, '/system/logging', 'logging topic(s)', zeroOk: true),
            };
        } catch (\Throwable $e) {
            return [ConfigComponentStatus::Error, $e->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function desired(string $key, Router $router): ?array
    {
        $settings = $router->tenant?->setting('router', []) ?? [];

        return match ($key) {
            'ip-pool' => ['name' => 'hotspot-pool', 'ranges' => $settings['dhcp_range'] ?? null],
            'dns' => ['allow-remote-requests' => 'yes'],
            'walled-garden' => ['hosts' => $this->walledGardenHosts($router)],
            'wan' => ['type' => 'dhcp-client|pppoe-client|static', 'interface' => $settings['wan_interface'] ?? 'ether1'],
            'hotspot-html-directory' => ['html-directory' => 'hotspot'],
            'ntp' => ['enabled' => 'yes', 'time-zone-name' => $settings['timezone'] ?? null],
            'firewall-app-server' => ['action' => 'accept', 'src-address' => $settings['app_server_ip'] ?? null],
            default => null,
        };
    }

    /**
     * @return array<int, string>
     */
    public function walledGardenHosts(Router $router): array
    {
        $extras = $router->tenant?->setting('walled_garden_extra_hosts', []) ?? [];
        $appIp = config('app.url');

        return array_values(array_filter(array_merge([
            $appIp,
            '*.paystack.co',
            '*.paystack.com',
            '*.flutterwave.com',
            '*.flutterwave.co',
        ], is_array($extras) ? $extras : [])));
    }

    /**
     * On RouterOS v6 (binary API) an unconfigured hotspot server
     * answers "no such command prefix" — that means missing, not error.
     *
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function hotspotServer(RouterClient $client): array
    {
        try {
            return $this->hasAny($client, '/ip/hotspot/server');
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'no such command prefix')) {
                return [ConfigComponentStatus::Missing, 'No hotspot server configured.'];
            }

            throw $e;
        }
    }

    /**
     * User Manager (RouterOS v6 tool package / v7 /user-manager).
     * Absence is reported as missing, never an error.
     *
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function userManager(RouterClient $client): array
    {
        foreach (['/tool/user-manager/user', '/user-manager/user'] as $path) {
            try {
                $result = $client->get($path);
                $count = is_array($result) ? count($result) : 0;

                if ($count > 0) {
                    return [ConfigComponentStatus::Ok, null];
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return [ConfigComponentStatus::Missing, 'User Manager not found/empty on this router.'];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function nonEmpty(RouterClient $client, string $path): array
    {
        $result = $client->get($path);

        return (! empty($result))
            ? [ConfigComponentStatus::Ok, null]
            : [ConfigComponentStatus::Missing, 'No data returned.'];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function hasAny(RouterClient $client, string $path): array
    {
        $result = $client->get($path);
        $count = is_array($result) ? count($result) : 0;

        return $count > 0
            ? [ConfigComponentStatus::Ok, null]
            : [ConfigComponentStatus::Missing, "Nothing found at {$path}."];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function hasNamed(RouterClient $client, string $path, string $name): array
    {
        $result = $client->get($path);

        if (is_array($result)) {
            foreach ($result as $row) {
                if (is_array($row) && ($row['name'] ?? null) === $name) {
                    return [ConfigComponentStatus::Ok, null];
                }
            }
        }

        return [ConfigComponentStatus::Missing, "No entry named {$name}."];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function servicesEnabled(RouterClient $client): array
    {
        $services = $client->get('/ip/service');

        if (! is_array($services)) {
            return [ConfigComponentStatus::Missing, 'Could not read services.'];
        }

        $enabled = collect($services)->mapWithKeys(fn ($row) => [
            $row['name'] ?? '' => ($row['disabled'] ?? 'true') !== 'true',
        ]);

        return ($enabled->get('rest') || $enabled->get('api-ssl'))
            ? [ConfigComponentStatus::Ok, null]
            : [ConfigComponentStatus::Missing, 'REST/API services are disabled. Run the bootstrap snippet.'];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function dnsAllowsRemote(RouterClient $client): array
    {
        $dns = $client->get('/ip/dns');
        $row = is_array($dns) ? ($dns[0] ?? $dns) : [];

        return (($row['allow-remote-requests'] ?? null) === 'yes')
            ? [ConfigComponentStatus::Ok, null]
            : [ConfigComponentStatus::Drifted, 'DNS allow-remote-requests is not enabled.'];
    }

    /**
     * WAN uplink type: DHCP client (bound), PPPoE client, or a static
     * address on a non-LAN interface. Informational detail is returned
     * in the error slot (shown as the component note).
     *
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function wanType(RouterClient $client, Router $router): array
    {
        $dhcp = $client->get('/ip/dhcp-client');
        if (is_array($dhcp)) {
            foreach ($dhcp as $row) {
                if (is_array($row) && (($row['disabled'] ?? 'false') !== 'true')) {
                    $status = (string) ($row['status'] ?? '');

                    return [ConfigComponentStatus::Ok, 'WAN via DHCP client'.($status !== '' ? " ({$status})" : '').': '.($row['interface'] ?? '?')];
                }
            }
        }

        $pppoe = $client->get('/interface/pppoe-client');
        if (is_array($pppoe) && $pppoe !== []) {
            foreach ($pppoe as $row) {
                if (is_array($row) && (($row['disabled'] ?? 'false') !== 'true')) {
                    return [ConfigComponentStatus::Ok, 'WAN via PPPoE client: '.($row['name'] ?? '?')];
                }
            }
        }

        $settings = $router->tenant?->setting('router', []);
        $bridge = is_array($settings) ? ($settings['bridge_name'] ?? 'bridge1') : 'bridge1';
        $addresses = $client->get('/ip/address');

        if (is_array($addresses)) {
            foreach ($addresses as $row) {
                if (is_array($row) && ($row['interface'] ?? null) && $row['interface'] !== $bridge && ! str_contains((string) ($row['address'] ?? ''), '192.168.88.')) {
                    return [ConfigComponentStatus::Ok, 'WAN via static address '.($row['address'] ?? '?').' on '.$row['interface']];
                }
            }
        }

        return [ConfigComponentStatus::Missing, 'No WAN uplink detected (DHCP client, PPPoE client or static WAN address).'];
    }

    /**
     * Informational count components (VLANs, hotspot users, sessions,
     * logging topics): always Ok unless the read itself fails, with
     * the count as the note. Zero is a valid state for these.
     *
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function countInfo(RouterClient $client, string $path, string $label, bool $zeroOk = true): array
    {
        $result = $client->get($path);
        $count = is_array($result) ? count($result) : 0;

        if ($count === 0 && ! $zeroOk) {
            return [ConfigComponentStatus::Missing, "No {$label} found."];
        }

        return [ConfigComponentStatus::Ok, "{$count} {$label}."];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function hotspotHtmlDirectory(RouterClient $client): array
    {
        $profiles = $client->get('/ip/hotspot/profile');

        if (! is_array($profiles) || $profiles === []) {
            return [ConfigComponentStatus::Missing, 'No hotspot server profile.'];
        }

        foreach ($profiles as $row) {
            if (is_array($row) && ($row['html-directory'] ?? null) === 'hotspot') {
                return [ConfigComponentStatus::Ok, null];
            }
        }

        return [ConfigComponentStatus::Drifted, 'Hotspot profile html-directory is not "hotspot" (custom captive HTML may be in use).'];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function ntpAndTimezone(RouterClient $client): array
    {
        $clock = $client->get('/system/clock');
        $clockRow = is_array($clock) ? ($clock[0] ?? $clock) : null;
        $timezone = is_array($clockRow) ? (string) ($clockRow['time-zone-name'] ?? '') : '';

        $ntp = $client->get('/system/ntp/client');
        $ntpRows = is_array($ntp) ? (array_is_list($ntp) ? $ntp : [$ntp]) : [];
        $ntpEnabled = collect($ntpRows)->contains(
            fn ($row) => is_array($row) && ! in_array((string) ($row['enabled'] ?? $row['disabled'] ?? ''), ['no', 'true'], true) && ($row['enabled'] ?? null) !== 'no'
        );

        if ($timezone === '') {
            return [ConfigComponentStatus::Drifted, 'Router timezone is not set (expiry times may drift).'];
        }

        if (! $ntpEnabled) {
            return [ConfigComponentStatus::Drifted, 'NTP client is not enabled (timezone '.$timezone.').'];
        }

        return [ConfigComponentStatus::Ok, 'NTP enabled, timezone '.$timezone];
    }

    /**
     * Firewall allows the app server to reach the router API when an
     * app-server IP is known (team router settings or an IP APP_URL).
     *
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function firewallAppServer(RouterClient $client, Router $router): array
    {
        $settings = $router->tenant?->setting('router', []);
        $appIp = is_array($settings) ? ($settings['app_server_ip'] ?? null) : null;

        if (! is_string($appIp) || filter_var($appIp, FILTER_VALIDATE_IP) === false) {
            $host = parse_url((string) config('app.url'), PHP_URL_HOST);
            $appIp = is_string($host) && filter_var($host, FILTER_VALIDATE_IP) ? $host : null;
        }

        if ($appIp === null) {
            return [ConfigComponentStatus::Ok, 'App server IP not configured — firewall rule check skipped.'];
        }

        $rules = $client->get('/ip/firewall/filter');

        if (! is_array($rules) || $rules === []) {
            return [ConfigComponentStatus::Missing, 'No firewall filter rules.'];
        }

        foreach ($rules as $row) {
            if (! is_array($row)) {
                continue;
            }
            $src = (string) ($row['src-address'] ?? '');
            $action = (string) ($row['action'] ?? '');

            if (str_contains($action, 'accept') && ($src === $appIp || str_contains($src, $appIp))) {
                return [ConfigComponentStatus::Ok, null];
            }
        }

        return [ConfigComponentStatus::Drifted, "No accept rule for app server {$appIp} in /ip/firewall/filter."];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function schedulerAndScripts(RouterClient $client): array
    {
        $schedulers = $client->get('/system/scheduler');
        $scripts = $client->get('/system/script');
        $schedulerCount = is_array($schedulers) ? count($schedulers) : 0;
        $scriptCount = is_array($scripts) ? count($scripts) : 0;

        return [
            ConfigComponentStatus::Ok,
            "{$schedulerCount} scheduler entrie(s), {$scriptCount} script(s) on this router.",
        ];
    }

    /**
     * @return array{0: ConfigComponentStatus, 1: ?string}
     */
    protected function natPresent(RouterClient $client): array
    {
        $nat = $client->get('/ip/firewall/nat');

        if (is_array($nat)) {
            foreach ($nat as $row) {
                if (is_array($row) && str_contains((string) ($row['action'] ?? ''), 'masquerade')) {
                    return [ConfigComponentStatus::Ok, null];
                }
            }
        }

        return [ConfigComponentStatus::Missing, 'No NAT masquerade rule found.'];
    }
}
