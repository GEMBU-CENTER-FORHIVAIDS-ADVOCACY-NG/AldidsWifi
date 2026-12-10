import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import {
    Area,
    AreaChart,
    CartesianGrid,
    Legend,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type RouterInfo = {
    id: number;
    name: string | null;
    host: string;
    port: number;
    driver: string;
    username: string;
    useSsl: boolean;
    hotspotDnsName: string | null;
    status: string;
    version: string | null;
    identity: string | null;
    lastSeenAt: string | null;
    disconnectedAt?: string | null;
} | null;

type Component = {
    key: string;
    status: string;
    lastCheckedAt: string | null;
    lastError: string | null;
};

type UserManager = {
    users: number;
    activeUsers: number;
    disabledUsers: number;
    activeSessions: number;
    profiles: {
        name: string;
        price: string;
        validity: string;
        shared: string;
    }[];
};

type ActiveSession = {
    username: string;
    source: string;
    sessionId: string | null;
    ip: string | null;
    mac: string | null;
    uptime: string | null;
    bytesIn: string | null;
    bytesOut: string | null;
};

type Snapshot = {
    id: number;
    type: string;
    takenAt: string | null;
    createdAt: string | null;
    canRollback: boolean;
};

type Props = {
    router: RouterInfo;
    components: Component[];
    canManage: boolean;
    canApply: boolean;
    userManager?: UserManager | null;
    activeSessions?: ActiveSession[];
    snapshots?: Snapshot[];
    supportedComponents?: string[];
    metrics?: {
        at: string | null;
        cpu: number | null;
        memory: number | null;
        rxMbps: number | null;
        txMbps: number | null;
    }[];
    routerSettings?: {
        bridge_name?: string;
        lan_ip?: string;
        lan_ports?: string[];
        wan_interface?: string;
        hotspot_profile_name?: string;
        hotspot_server_name?: string;
        hotspot_dns?: string;
        dhcp_range?: string;
        app_server_ip?: string;
    };
};

export default function RouterIndex({
    router: routerInfo,
    components,
    canManage,
    canApply,
    userManager,
    activeSessions = [],
    snapshots = [],
    supportedComponents = [],
    metrics = [],
    routerSettings,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const confirm = useConfirm();
    const flash = page.props as {
        flash?: {
            bootstrap?: { script: string; password: string; username: string };
            diff?: Record<string, unknown>;
            success?: string;
            toast?: { type: string; message: string };
        };
        errors?: { router?: string };
    };

    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;
    const statusError =
        flash.flash?.toast?.type === 'error'
            ? statusMessage
            : flash.errors?.router;

    const form = useForm({
        name: routerInfo?.name ?? '',
        host: routerInfo?.host ?? '',
        port: routerInfo?.port?.toString() ?? '443',
        driver: routerInfo?.driver ?? 'rest',
        username: routerInfo?.username ?? 'app-api',
        password: '',
        use_ssl: routerInfo?.useSsl ?? true,
        hotspot_dns_name: routerInfo?.hotspotDnsName ?? '',
    });

    const bootstrapForm = useForm({
        app_server_ip: '',
        username: 'app-api',
        identity: '',
        timezone: '',
    });
    const [portalBaseUrl, setPortalBaseUrl] = useState('');

    const [network, setNetwork] = useState({
        bridge_name: routerSettings?.bridge_name ?? '',
        lan_ip: routerSettings?.lan_ip ?? '',
        lan_ports: routerSettings?.lan_ports?.join(',') ?? '',
        wan_interface: routerSettings?.wan_interface ?? '',
        hotspot_profile_name: routerSettings?.hotspot_profile_name ?? '',
        hotspot_server_name: routerSettings?.hotspot_server_name ?? '',
        hotspot_dns: routerSettings?.hotspot_dns ?? '',
        dhcp_range: routerSettings?.dhcp_range ?? '',
        app_server_ip: routerSettings?.app_server_ip ?? '',
    });

    const networkPayload = (dryRun: boolean) => {
        const payload: {
            dry_run: boolean;
            bridge_name?: string;
            lan_ip?: string;
            lan_ports?: string[];
            wan_interface?: string;
            hotspot_profile_name?: string;
            hotspot_server_name?: string;
            hotspot_dns?: string;
            dhcp_range?: string;
            app_server_ip?: string;
        } = { dry_run: dryRun };
        if (network.bridge_name.trim())
            payload.bridge_name = network.bridge_name.trim();
        if (network.lan_ip.trim()) payload.lan_ip = network.lan_ip.trim();
        const ports = network.lan_ports
            .split(',')
            .map((s) => s.trim())
            .filter(Boolean);
        if (ports.length > 0) payload.lan_ports = ports;
        if (network.wan_interface.trim())
            payload.wan_interface = network.wan_interface.trim();
        if (network.hotspot_profile_name.trim())
            payload.hotspot_profile_name = network.hotspot_profile_name.trim();
        if (network.hotspot_server_name.trim())
            payload.hotspot_server_name = network.hotspot_server_name.trim();
        if (network.hotspot_dns.trim())
            payload.hotspot_dns = network.hotspot_dns.trim();
        if (network.dhcp_range.trim())
            payload.dhcp_range = network.dhcp_range.trim();
        if (network.app_server_ip.trim())
            payload.app_server_ip = network.app_server_ip.trim();
        return payload;
    };

    const formatAxisTime = (v: unknown): string =>
        typeof v === 'string' && v
            ? new Date(v).toLocaleTimeString([], {
                  hour: '2-digit',
                  minute: '2-digit',
              })
            : '';

    const formatTooltipLabel = (v: unknown): string =>
        typeof v === 'string' && v ? new Date(v).toLocaleString() : '';

    const badgeVariant = (status: string) =>
        status === 'ok'
            ? 'default'
            : status === 'missing'
              ? 'destructive'
              : 'secondary';

    const formatBytes = (value: string | null) => {
        if (value === null || value === '') return '—';
        const bytes = Number(value);
        if (!Number.isFinite(bytes)) return value;
        if (bytes < 1024) return `${bytes} B`;
        const units = ['KB', 'MB', 'GB', 'TB'];
        let size = bytes / 1024;
        let unit = units[0];
        for (let i = 1; i < units.length && size >= 1024; i++) {
            size /= 1024;
            unit = units[i];
        }
        return `${size.toFixed(1)} ${unit}`;
    };

    const kickSession = async (session: ActiveSession) => {
        const message =
            session.source === 'userman'
                ? `Disable User Manager user ${session.username}? This kicks the session and disables the account until it is re-enabled on the router.`
                : `Kick ${session.username} off the hotspot now?`;
        if (
            !(await confirm({
                message,
                confirmLabel: 'Kick session',
                destructive: session.source === 'userman',
            }))
        ) {
            return;
        }
        router.post(
            `/${slug}/router/sessions/kick`,
            {
                source: session.source,
                session_id: session.sessionId,
                username: session.username,
            },
            { preserveScroll: true },
        );
    };

    return (
        <>
            <Head title="Router" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="MikroTik Router"
                    description="Connect this tenant's router (1 tenant = 1 router). Passwords are encrypted and never shown."
                />

                {statusError ? (
                    <div
                        role="alert"
                        className="rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive"
                    >
                        <strong>Failed:</strong> {statusError}
                    </div>
                ) : statusMessage ? (
                    <div
                        role="status"
                        className="rounded-lg border border-green-500/40 bg-green-500/10 p-4 text-sm text-green-700 dark:text-green-300"
                    >
                        <strong>Success:</strong> {statusMessage}
                    </div>
                ) : null}

                {routerInfo ? (
                    <div className="flex flex-wrap items-center gap-3 rounded-lg border bg-card p-4 text-sm">
                        <Badge
                            variant={badgeVariant(
                                routerInfo.status === 'online'
                                    ? 'ok'
                                    : routerInfo.status,
                            )}
                        >
                            {routerInfo.status}
                        </Badge>
                        {routerInfo.disconnectedAt ? (
                            <Badge variant="destructive">disconnected</Badge>
                        ) : null}
                        <span className="font-medium">
                            {routerInfo.identity ?? routerInfo.host}
                        </span>
                        <span className="text-muted-foreground">
                            {routerInfo.host}:{routerInfo.port} · RouterOS{' '}
                            {routerInfo.version ?? '?'}
                            {routerInfo.lastSeenAt
                                ? ` · seen ${new Date(routerInfo.lastSeenAt).toLocaleString()}`
                                : ''}
                        </span>
                    </div>
                ) : (
                    <p className="rounded-lg border bg-card p-4 text-sm text-muted-foreground">
                        No router connected yet. Add one below, run the
                        bootstrap snippet on the router, then test & scan.
                    </p>
                )}

                {canManage ? (
                    <form
                        className="grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(`/${slug}/router`);
                        }}
                    >
                        <h2 className="font-medium md:col-span-3">
                            {routerInfo ? 'Update router' : 'Add router'}
                        </h2>
                        <div>
                            <Label>Host / IP</Label>
                            <Input
                                value={form.data.host}
                                onChange={(e) =>
                                    form.setData('host', e.target.value)
                                }
                                placeholder="192.168.88.1"
                            />
                            <InputError message={form.errors.host} />
                        </div>
                        <div>
                            <Label>Port</Label>
                            <Input
                                type="number"
                                value={form.data.port}
                                onChange={(e) =>
                                    form.setData('port', e.target.value)
                                }
                            />
                        </div>
                        <div>
                            <Label>Driver</Label>
                            <select
                                className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                                value={form.data.driver}
                                onChange={(e) =>
                                    form.setData('driver', e.target.value)
                                }
                            >
                                <option value="rest">REST (RouterOS v7)</option>
                                <option value="binary_api">
                                    Binary API (v6)
                                </option>
                                <option value="fake">Fake (testing)</option>
                            </select>
                        </div>
                        <div>
                            <Label>Username</Label>
                            <Input
                                value={form.data.username}
                                onChange={(e) =>
                                    form.setData('username', e.target.value)
                                }
                            />
                        </div>
                        <div>
                            <Label>
                                Password{' '}
                                {routerInfo ? '(leave blank to keep)' : ''}
                            </Label>
                            <PasswordInput
                                value={form.data.password}
                                onChange={(e) =>
                                    form.setData('password', e.target.value)
                                }
                                autoComplete="new-password"
                            />
                        </div>
                        <div>
                            <Label>Hotspot DNS name</Label>
                            <Input
                                value={form.data.hotspot_dns_name}
                                onChange={(e) =>
                                    form.setData(
                                        'hotspot_dns_name',
                                        e.target.value,
                                    )
                                }
                                placeholder="hotspot.example.com"
                            />
                        </div>
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={form.data.use_ssl}
                                onChange={(e) =>
                                    form.setData('use_ssl', e.target.checked)
                                }
                            />
                            Use SSL (HTTPS REST)
                        </label>
                        <div>
                            <Button type="submit" disabled={form.processing}>
                                Save router
                            </Button>
                        </div>
                    </form>
                ) : null}

                {routerInfo && canApply ? (
                    <div className="space-y-3 rounded-lg border bg-card p-4">
                        <h2 className="font-medium">
                            Fresh-router network (optional)
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            For a new/blank MikroTik, fill these in before
                            Dry-run apply: the app then creates the bridge,
                            assigns LAN ports to it, sets the LAN IP, DHCP
                            server/network, NAT, and the hotspot server/profile.
                            Leave blank on already-configured routers — only
                            pool, DNS, profiles and walled garden are managed
                            then, and existing objects are flagged as conflicts,
                            never overwritten.
                        </p>
                        <div className="grid gap-3 md:grid-cols-3">
                            {(
                                [
                                    ['bridge_name', 'Bridge name', 'bridge1'],
                                    [
                                        'lan_ip',
                                        'LAN IP/CIDR',
                                        '192.168.88.1/24',
                                    ],
                                    [
                                        'lan_ports',
                                        'LAN ports (comma)',
                                        'ether2,ether3,ether4,ether5,wlan1',
                                    ],
                                    [
                                        'wan_interface',
                                        'WAN interface',
                                        'ether1',
                                    ],
                                    [
                                        'hotspot_profile_name',
                                        'Hotspot profile',
                                        'hotspot-profile',
                                    ],
                                    [
                                        'hotspot_server_name',
                                        'Hotspot server',
                                        'hotspot1',
                                    ],
                                    [
                                        'hotspot_dns',
                                        'Hotspot DNS name',
                                        'hotspot.local',
                                    ],
                                    [
                                        'dhcp_range',
                                        'DHCP range',
                                        '192.168.88.100-192.168.88.200',
                                    ],
                                    [
                                        'app_server_ip',
                                        'App server IP',
                                        '192.168.88.10',
                                    ],
                                ] as const
                            ).map(([key, label, placeholder]) => (
                                <div key={key}>
                                    <Label>{label}</Label>
                                    <Input
                                        value={network[key]}
                                        onChange={(e) =>
                                            setNetwork((current) => ({
                                                ...current,
                                                [key]: e.target.value,
                                            }))
                                        }
                                        placeholder={placeholder}
                                    />
                                </div>
                            ))}
                        </div>
                    </div>
                ) : null}

                {routerInfo ? (
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="outline"
                            onClick={() => router.post(`/${slug}/router/test`)}
                        >
                            Test connection
                        </Button>
                        <Button
                            variant="outline"
                            onClick={() => router.post(`/${slug}/router/scan`)}
                        >
                            Scan config
                        </Button>
                        {canManage ? (
                            <Button
                                variant="outline"
                                onClick={() =>
                                    router.post(`/${slug}/router/resync`)
                                }
                            >
                                Resync now
                            </Button>
                        ) : null}
                        {canManage ? (
                            <Button
                                variant="outline"
                                onClick={() =>
                                    router.post(`/${slug}/router/import`)
                                }
                            >
                                Import existing profiles &amp; users
                            </Button>
                        ) : null}
                        {canManage &&
                            (routerInfo.disconnectedAt ? (
                                <Button
                                    onClick={() =>
                                        router.post(
                                            `/${slug}/router/reconnect`,
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Reconnect router
                                </Button>
                            ) : (
                                <Button
                                    variant="outline"
                                    onClick={async () => {
                                        if (
                                            await confirm({
                                                title: 'Disconnect router',
                                                message:
                                                    'Disconnect this router? Health checks, session sync and provisioning pause until you reconnect. The MikroTik configuration is not changed.',
                                                confirmLabel:
                                                    'Disconnect router',
                                                destructive: true,
                                            })
                                        ) {
                                            router.post(
                                                `/${slug}/router/disconnect`,
                                                {},
                                                { preserveScroll: true },
                                            );
                                        }
                                    }}
                                >
                                    Disconnect router
                                </Button>
                            ))}
                        {canManage ? (
                            <Button
                                variant="ghost"
                                className="text-destructive"
                                onClick={async () => {
                                    if (
                                        await confirm({
                                            title: 'Remove router',
                                            message:
                                                'Remove this router AND delete all of this tenant’s records (plans, vouchers, sales, customers, payments, print data, settings)? The tenant will be left empty. The MikroTik configuration itself is NOT changed and existing users keep working on the device. Use Disconnect instead to just pause.',
                                            confirmLabel: 'Remove router',
                                            destructive: true,
                                        })
                                    ) {
                                        router.delete(`/${slug}/router`, {
                                            preserveScroll: true,
                                        });
                                    }
                                }}
                            >
                                Remove router
                            </Button>
                        ) : null}
                        {canApply ? (
                            <>
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        router.post(
                                            `/${slug}/router/apply`,
                                            networkPayload(true),
                                        )
                                    }
                                >
                                    Dry-run apply
                                </Button>
                                <Button
                                    onClick={async () => {
                                        if (
                                            await confirm({
                                                title: 'Apply config',
                                                message:
                                                    'Apply managed MikroTik config? A snapshot is taken first.',
                                                confirmLabel: 'Apply config',
                                            })
                                        ) {
                                            router.post(
                                                `/${slug}/router/apply`,
                                                networkPayload(false),
                                            );
                                        }
                                    }}
                                >
                                    Apply config
                                </Button>
                            </>
                        ) : null}
                    </div>
                ) : null}

                {flash.flash?.diff ? (
                    <pre className="overflow-auto rounded-lg border bg-card p-4 text-xs">
                        {JSON.stringify(flash.flash.diff, null, 2)}
                    </pre>
                ) : null}

                <div className="space-y-2">
                    <h2 className="font-medium">Health checklist</h2>
                    {components.map((component) => (
                        <div
                            key={component.key}
                            className="flex items-center justify-between gap-4 rounded-lg border bg-card p-3 text-sm"
                        >
                            <span className="font-medium">
                                {component.key}
                                {component.lastCheckedAt ? (
                                    <span className="ml-2 text-xs font-normal text-muted-foreground">
                                        checked{' '}
                                        {new Date(
                                            component.lastCheckedAt,
                                        ).toLocaleString()}
                                    </span>
                                ) : null}
                            </span>
                            <span className="flex items-center gap-2">
                                {component.lastError ? (
                                    <span className="text-xs text-muted-foreground">
                                        {component.lastError}
                                    </span>
                                ) : null}
                                <Badge variant={badgeVariant(component.status)}>
                                    {component.status}
                                </Badge>
                                {canApply &&
                                supportedComponents.includes(component.key) ? (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={async () => {
                                            if (
                                                await confirm({
                                                    title: 'Repair component',
                                                    message: `Repair component “${component.key}”? A snapshot is taken first, then only this component is re-applied (unmanaged objects are left untouched).`,
                                                    confirmLabel: 'Repair',
                                                })
                                            ) {
                                                router.post(
                                                    `/${slug}/router/repair`,
                                                    {
                                                        component:
                                                            component.key,
                                                    },
                                                    { preserveScroll: true },
                                                );
                                            }
                                        }}
                                    >
                                        Repair
                                    </Button>
                                ) : null}
                            </span>
                        </div>
                    ))}
                    {components.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Run a scan to populate the checklist.
                        </p>
                    ) : null}
                </div>

                {routerInfo ? (
                    <div className="corner-frame space-y-3 rounded-lg border bg-card p-4">
                        <div>
                            <h2 className="font-medium">
                                Snapshots &amp; rollback
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Every apply/repair saves a full export plus a
                                state snapshot of the managed components.
                                Rolling back restores managed objects to a state
                                snapshot (current state is snapshotted first, so
                                it is reversible); export snapshots are
                                download-only for manual WebFig restores.
                            </p>
                            {canManage || canApply ? (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="mt-2"
                                    asChild
                                >
                                    <a href={`/${slug}/router/runs`}>
                                        Config-run history
                                    </a>
                                </Button>
                            ) : null}
                        </div>
                        {snapshots.length > 0 ? (
                            <div className="space-y-2">
                                {snapshots.map((snapshot) => (
                                    <div
                                        key={snapshot.id}
                                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-background p-3 text-sm"
                                    >
                                        <span className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium">
                                                #{snapshot.id}
                                            </span>
                                            <Badge
                                                variant={
                                                    snapshot.canRollback
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {snapshot.type}
                                            </Badge>
                                            <span className="text-muted-foreground">
                                                {snapshot.takenAt ||
                                                snapshot.createdAt
                                                    ? new Date(
                                                          snapshot.takenAt ??
                                                              snapshot.createdAt ??
                                                              '',
                                                      ).toLocaleString()
                                                    : ''}
                                            </span>
                                            {!snapshot.canRollback ? (
                                                <span className="text-xs text-muted-foreground">
                                                    download-only backup
                                                </span>
                                            ) : null}
                                        </span>
                                        <span className="flex gap-2">
                                            {canApply &&
                                            snapshot.canRollback ? (
                                                <Button
                                                    variant="destructive"
                                                    size="sm"
                                                    onClick={async () => {
                                                        if (
                                                            await confirm({
                                                                title: 'Roll back config',
                                                                message: `Roll back managed config to snapshot #${snapshot.id}? Managed objects created since will be deleted, updated ones restored. The current state is snapshotted first.`,
                                                                confirmLabel:
                                                                    'Roll back',
                                                                destructive: true,
                                                            })
                                                        ) {
                                                            router.post(
                                                                `/${slug}/router/rollback/${snapshot.id}`,
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            );
                                                        }
                                                    }}
                                                >
                                                    Rollback
                                                </Button>
                                            ) : null}
                                            {canManage ? (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <a
                                                        href={`/${slug}/router/snapshots/${snapshot.id}/download`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                    >
                                                        Download
                                                    </a>
                                                </Button>
                                            ) : null}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                No snapshots yet — they are taken automatically
                                before every apply or repair.
                            </p>
                        )}
                    </div>
                ) : null}

                {routerInfo ? (
                    <div className="grid gap-4 xl:grid-cols-2">
                        <div className="corner-frame rounded-lg border bg-card p-4">
                            <h2 className="font-medium">
                                Router load (last 24h)
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                CPU and memory % from the per-minute health
                                check.
                            </p>
                            {metrics.length > 1 ? (
                                <ResponsiveContainer width="100%" height={220}>
                                    <LineChart data={metrics}>
                                        <CartesianGrid strokeDasharray="3 3" />
                                        <XAxis
                                            dataKey="at"
                                            tickFormatter={formatAxisTime}
                                            fontSize={11}
                                        />
                                        <YAxis
                                            domain={[0, 100]}
                                            fontSize={11}
                                        />
                                        <Tooltip
                                            labelFormatter={formatTooltipLabel}
                                        />
                                        <Legend />
                                        <Line
                                            type="monotone"
                                            dataKey="cpu"
                                            name="CPU %"
                                            stroke="#b08d3e"
                                            dot={false}
                                            connectNulls
                                        />
                                        <Line
                                            type="monotone"
                                            dataKey="memory"
                                            name="Memory %"
                                            stroke="#5b7a99"
                                            dot={false}
                                            connectNulls
                                        />
                                    </LineChart>
                                </ResponsiveContainer>
                            ) : (
                                <p className="py-8 text-center text-sm text-muted-foreground">
                                    Load history builds up from health checks
                                    (one sample per minute) — charts appear
                                    after a few minutes.
                                </p>
                            )}
                        </div>
                        <div className="corner-frame rounded-lg border bg-card p-4">
                            <h2 className="font-medium">Traffic (last 24h)</h2>
                            <p className="text-xs text-muted-foreground">
                                Ethernet throughput in Mbps, summed across
                                ports.
                            </p>
                            {metrics.length > 1 ? (
                                <ResponsiveContainer width="100%" height={220}>
                                    <AreaChart data={metrics}>
                                        <CartesianGrid strokeDasharray="3 3" />
                                        <XAxis
                                            dataKey="at"
                                            tickFormatter={formatAxisTime}
                                            fontSize={11}
                                        />
                                        <YAxis fontSize={11} />
                                        <Tooltip
                                            labelFormatter={formatTooltipLabel}
                                        />
                                        <Legend />
                                        <Area
                                            type="monotone"
                                            dataKey="rxMbps"
                                            name="Down (Mbps)"
                                            stroke="#b08d3e"
                                            fill="#b08d3e"
                                            fillOpacity={0.25}
                                            connectNulls
                                        />
                                        <Area
                                            type="monotone"
                                            dataKey="txMbps"
                                            name="Up (Mbps)"
                                            stroke="#5b7a99"
                                            fill="#5b7a99"
                                            fillOpacity={0.25}
                                            connectNulls
                                        />
                                    </AreaChart>
                                </ResponsiveContainer>
                            ) : (
                                <p className="py-8 text-center text-sm text-muted-foreground">
                                    Traffic history builds up from health checks
                                    (one sample per minute).
                                </p>
                            )}
                        </div>
                    </div>
                ) : null}

                {userManager ? (
                    <div className="space-y-3 rounded-lg border bg-card p-4">
                        <h2 className="font-medium">User Manager (RADIUS)</h2>
                        <div className="flex flex-wrap gap-2 text-sm">
                            <Badge variant="secondary">
                                {userManager.users} users
                            </Badge>
                            <Badge variant="secondary">
                                {userManager.activeUsers} active now
                            </Badge>
                            <Badge variant="secondary">
                                {userManager.disabledUsers} disabled
                            </Badge>
                            <Badge variant="secondary">
                                {userManager.activeSessions} active sessions
                            </Badge>
                        </div>
                        {userManager.profiles.length > 0 ? (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-muted-foreground">
                                        <th className="py-1 pr-4 font-medium">
                                            Package
                                        </th>
                                        <th className="py-1 pr-4 font-medium">
                                            Price
                                        </th>
                                        <th className="py-1 pr-4 font-medium">
                                            Validity
                                        </th>
                                        <th className="py-1 font-medium">
                                            Shared
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {userManager.profiles.map((profile) => (
                                        <tr
                                            key={profile.name}
                                            className="border-b last:border-0"
                                        >
                                            <td className="py-1 pr-4">
                                                {profile.name}
                                            </td>
                                            <td className="py-1 pr-4">
                                                {profile.price}
                                            </td>
                                            <td className="py-1 pr-4">
                                                {profile.validity}
                                            </td>
                                            <td className="py-1">
                                                {profile.shared}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        ) : null}
                        <p className="text-xs text-muted-foreground">
                            Import turns these profiles into priced plans and
                            its users into vouchers. New sales are also
                            provisioned into User Manager when present.
                        </p>
                    </div>
                ) : null}

                {routerInfo ? (
                    <div className="corner-frame space-y-3 overflow-hidden rounded-lg border bg-card p-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="font-medium">Active sessions</h2>
                            <Badge variant="secondary">
                                {activeSessions.length}
                            </Badge>
                            <span className="text-xs text-muted-foreground">
                                Live from the router — reload the page to
                                refresh. Kicking a User Manager session disables
                                that account.
                            </span>
                        </div>
                        {activeSessions.length > 0 ? (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b bg-muted/50 text-left">
                                            <th className="px-3 py-2 font-medium">
                                                Username
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Source
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                IP
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                MAC
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Uptime
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Data in / out
                                            </th>
                                            {canManage ? (
                                                <th className="px-3 py-2 font-medium">
                                                    Action
                                                </th>
                                            ) : null}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {activeSessions.map(
                                            (session, index) => (
                                                <tr
                                                    key={`${session.source}-${session.sessionId ?? session.username}-${index}`}
                                                    className="border-b last:border-0"
                                                >
                                                    <td className="px-3 py-2 font-medium">
                                                        {session.username}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <Badge variant="secondary">
                                                            {session.source ===
                                                            'userman'
                                                                ? 'User Manager'
                                                                : 'Hotspot'}
                                                        </Badge>
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {session.ip ?? '—'}
                                                    </td>
                                                    <td className="px-3 py-2 font-mono text-xs">
                                                        {session.mac ?? '—'}
                                                    </td>
                                                    <td className="px-3 py-2 whitespace-nowrap">
                                                        {session.uptime ?? '—'}
                                                    </td>
                                                    <td className="px-3 py-2 whitespace-nowrap">
                                                        {formatBytes(
                                                            session.bytesIn,
                                                        )}{' '}
                                                        /{' '}
                                                        {formatBytes(
                                                            session.bytesOut,
                                                        )}
                                                    </td>
                                                    {canManage ? (
                                                        <td className="px-3 py-2">
                                                            <Button
                                                                variant="destructive"
                                                                size="sm"
                                                                onClick={() =>
                                                                    kickSession(
                                                                        session,
                                                                    )
                                                                }
                                                            >
                                                                Kick
                                                            </Button>
                                                        </td>
                                                    ) : null}
                                                </tr>
                                            ),
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                {routerInfo.status === 'online'
                                    ? 'No active sessions right now.'
                                    : 'Live sessions are unavailable while the router is offline.'}
                            </p>
                        )}
                    </div>
                ) : null}

                <div className="grid gap-4 xl:grid-cols-2">
                    <div className="corner-frame rounded-lg border bg-card p-4">
                        <h2 className="font-medium">
                            New MikroTik (fresh out of the box)
                        </h2>
                        <ol className="mt-2 list-decimal space-y-1.5 pl-5 text-sm text-muted-foreground">
                            <li>
                                Power on and connect a PC to a LAN port. Open{' '}
                                <code className="text-foreground">
                                    http://192.168.88.1
                                </code>{' '}
                                — user{' '}
                                <code className="text-foreground">admin</code>,
                                password blank (newer models: password on the
                                sticker). Change the admin password immediately.
                            </li>
                            <li>
                                Below, generate the bootstrap snippet with the{' '}
                                <strong className="text-foreground">
                                    app server IP
                                </strong>{' '}
                                plus identity/timezone, paste it into the router
                                Terminal (on RouterOS v6 delete the rest/api-ssl
                                lines), then save that generated{' '}
                                <code className="text-foreground">app-api</code>{' '}
                                password in the router form above — not the
                                admin one.
                            </li>
                            <li>
                                Choose the driver by version:{' '}
                                <strong className="text-foreground">
                                    v7 → REST, port 443, SSL on
                                </strong>
                                ;{' '}
                                <strong className="text-foreground">
                                    v6 → Binary API, port 8728, SSL off
                                </strong>
                                . Your WAN/LAN cabling must already give the
                                router DHCP or a static IP.
                            </li>
                            <li>
                                <strong className="text-foreground">
                                    Test connection
                                </strong>{' '}
                                →{' '}
                                <strong className="text-foreground">
                                    Scan config
                                </strong>{' '}
                                →{' '}
                                <strong className="text-foreground">
                                    Dry-run apply
                                </strong>{' '}
                                → review the diff →{' '}
                                <strong className="text-foreground">
                                    Apply config
                                </strong>{' '}
                                (creates pool, hotspot profiles/server, walled
                                garden).
                            </li>
                            <li>
                                Download{' '}
                                <code className="text-foreground">
                                    login.html
                                </code>{' '}
                                below and upload it to the hotspot folder
                                (WebFig → Files), and allow the app-server IP in
                                the walled garden.
                            </li>
                            <li>
                                Create plans, generate/print vouchers, then
                                test: connect a phone to the SSID and open any
                                HTTP site — the plan advert portal should
                                appear.
                            </li>
                        </ol>
                    </div>

                    <div className="corner-frame rounded-lg border bg-card p-4">
                        <h2 className="font-medium">
                            Already-configured MikroTik (adopt existing)
                        </h2>
                        <ol className="mt-2 list-decimal space-y-1.5 pl-5 text-sm text-muted-foreground">
                            <li>
                                <strong className="text-foreground">
                                    Do not factory reset.
                                </strong>{' '}
                                Your working hotspot/User Manager setup stays
                                untouched.
                            </li>
                            <li>
                                Generate the bootstrap snippet with the app
                                server IP and run it in a terminal — it only
                                adds a least-privilege{' '}
                                <code className="text-foreground">app-api</code>{' '}
                                user restricted to the app server. Save that
                                password here and stop using the full admin
                                credentials in this app.
                            </li>
                            <li>
                                Pick the driver by version (
                                <strong className="text-foreground">
                                    v6 Binary API 8728
                                </strong>{' '}
                                /{' '}
                                <strong className="text-foreground">
                                    v7 REST 443 SSL
                                </strong>
                                ), then{' '}
                                <strong className="text-foreground">
                                    Test connection
                                </strong>{' '}
                                and{' '}
                                <strong className="text-foreground">
                                    Scan config
                                </strong>{' '}
                                to review the health checklist.
                            </li>
                            <li>
                                <strong className="text-foreground">
                                    Import existing profiles &amp; users
                                </strong>{' '}
                                — hotspot profiles/users and User Manager
                                profiles/users become plans/vouchers. Set prices
                                on imported plans, then activate them.
                            </li>
                            <li>
                                Use{' '}
                                <strong className="text-foreground">
                                    Dry-run apply
                                </strong>{' '}
                                only to fill gaps: existing objects not created
                                by this app are flagged as{' '}
                                <strong className="text-foreground">
                                    conflicts
                                </strong>{' '}
                                and are never overwritten.
                            </li>
                            <li>
                                Optional: back up the current{' '}
                                <code className="text-foreground">
                                    hotspot/login.html
                                </code>
                                , upload the generated one for the plan-advert
                                portal, and allow the app-server IP in the
                                walled garden. Existing voucher login
                                (local/RADIUS) keeps working.
                            </li>
                        </ol>
                    </div>
                </div>

                {canManage ? (
                    <form
                        className="space-y-3 rounded-lg border bg-card p-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            bootstrapForm.post(`/${slug}/router/bootstrap`);
                        }}
                    >
                        <h2 className="font-medium">
                            Bootstrap snippet (run on the router once)
                        </h2>
                        <div className="flex flex-wrap items-end gap-2">
                            <div>
                                <Label>App server IP</Label>
                                <Input
                                    value={bootstrapForm.data.app_server_ip}
                                    onChange={(e) =>
                                        bootstrapForm.setData(
                                            'app_server_ip',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="192.168.88.10"
                                />
                                <InputError
                                    message={bootstrapForm.errors.app_server_ip}
                                />
                            </div>
                            <div>
                                <Label>Identity (fresh routers)</Label>
                                <Input
                                    value={bootstrapForm.data.identity}
                                    onChange={(e) =>
                                        bootstrapForm.setData(
                                            'identity',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="GECHAAN NETWORK"
                                />
                            </div>
                            <div>
                                <Label>Timezone (fresh routers)</Label>
                                <Input
                                    value={bootstrapForm.data.timezone}
                                    onChange={(e) =>
                                        bootstrapForm.setData(
                                            'timezone',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Africa/Lagos"
                                />
                            </div>
                            <Button type="submit" variant="outline">
                                Generate snippet
                            </Button>
                        </div>
                        {flash.flash?.bootstrap ? (
                            <div className="space-y-2">
                                <p className="text-sm text-muted-foreground">
                                    Save this password in the router form above,
                                    then discard the admin password used to
                                    paste the script.
                                </p>
                                <pre className="overflow-auto rounded-md bg-muted p-3 text-xs">
                                    {flash.flash.bootstrap.script}
                                </pre>
                            </div>
                        ) : null}

                        <div className="border-t pt-4">
                            <h3 className="font-medium">
                                Hotspot login page (plan advert portal)
                            </h3>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Download login.html, back up the router's
                                current hotspot/login.html, then upload this
                                file in its place (WebFig → Files). Phones
                                connecting to the hotspot will be redirected to
                                the portal below, which shows your plans. Use
                                the app-server LAN IP reachable from hotspot
                                clients (not a .test name).
                            </p>
                            <div className="mt-2 flex flex-wrap items-end gap-2">
                                <div>
                                    <Label>Portal base URL</Label>
                                    <Input
                                        value={portalBaseUrl}
                                        onChange={(e) =>
                                            setPortalBaseUrl(e.target.value)
                                        }
                                        placeholder="http://10.100.88.10:8000"
                                    />
                                </div>
                                <Button variant="outline" asChild>
                                    <a
                                        href={`/${slug}/router/login-page${portalBaseUrl ? `?base_url=${encodeURIComponent(portalBaseUrl)}` : ''}`}
                                    >
                                        Download login.html
                                    </a>
                                </Button>
                                <Button variant="outline" asChild>
                                    <a
                                        href={`/${slug}/router/login-page?preview=1${portalBaseUrl ? `&base_url=${encodeURIComponent(portalBaseUrl)}` : ''}`}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Preview in browser
                                    </a>
                                </Button>
                            </div>
                            <div className="mt-4 border-t pt-4">
                                <h3 className="font-medium">
                                    Router-hosted fallback pages (works when
                                    this app server is down)
                                </h3>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    Download the ZIP (login, status, logout,
                                    alogin, error) and upload all files into the
                                    hotspot folder. Use this bundle’s login.html{' '}
                                    <em>instead of</em> the redirect version
                                    above when you want the router itself to
                                    serve the login form — voucher login then
                                    works with no app server. Online sales/plans
                                    still need this app.
                                </p>
                                <div className="mt-2 flex flex-wrap gap-2">
                                    <Button variant="outline" asChild>
                                        <a
                                            href={`/${slug}/router/fallback-pages`}
                                        >
                                            Download fallback pages (.zip)
                                        </a>
                                    </Button>
                                    <Button variant="ghost" size="sm" asChild>
                                        <a
                                            href={`/${slug}/router/fallback-pages?preview=login.html`}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            Preview login page
                                        </a>
                                    </Button>
                                    <Button variant="ghost" size="sm" asChild>
                                        <a
                                            href={`/${slug}/router/fallback-pages?preview=status.html`}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            Preview status page
                                        </a>
                                    </Button>
                                </div>
                            </div>
                        </div>
                    </form>
                ) : null}
            </div>
        </>
    );
}
