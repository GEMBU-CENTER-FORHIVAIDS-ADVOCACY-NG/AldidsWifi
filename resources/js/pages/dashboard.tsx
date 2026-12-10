import { Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    Area,
    AreaChart,
    Bar,
    BarChart,
    CartesianGrid,
    Cell,
    Legend,
    Pie,
    PieChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import PendingInvitationsModal from '@/components/pending-invitations-modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';
import type { DashboardInvitation } from '@/types';

type Summary = {
    gross: string;
    discounts: string;
    tax: string;
    fees: string;
    net: string;
    count: number;
    average_ticket: string;
};

type Stats = {
    today?: Summary;
    byMethod?: {
        method: string;
        amount: string;
        fee: string;
        net: string;
        count: number;
    }[];
    month?: Summary;
    monthChangePct?: number | null;
    byMethod30?: {
        method: string;
        amount: string;
        fee: string;
        net: string;
        count: number;
    }[];
    byChannel30?: { channel: string; total: string; count: number }[];
    byPlan30?: {
        plan_id: number | null;
        plan_name: string | null;
        qty: number;
        revenue: string;
    }[];
    trend14?: { date: string; gross: string; count: number }[];
    peakHours?: { hour: number; label: string; peak: number }[];
    sessionTrend?: { label: string; peak: number }[];
    voucherInventory?: Record<string, number>;
    lowStock?: boolean;
    activeUsers?: number;
    lastSyncAt?: string | null;
    alerts?: { type: string; message: string }[];
    drift?: {
        problems: number;
        components: string[];
        checkedAt: string | null;
    };
    voucherUnused?: number;
    voucherActive?: number;
    pendingTransfers?: number;
    router?: {
        status: string;
        identity: string | null;
        version: string | null;
        lastSeenAt: string | null;
    } | null;
    openShift?: boolean;
    currency?: string;
    suspended?: boolean;
};

type Props = {
    pendingInvitations?: DashboardInvitation[];
    stats?: Stats;
};

const COLORS = [
    '#a8872a',
    '#635d52',
    '#c4a94d',
    '#8e7222',
    '#3a362e',
    '#9c958a',
];

export default function Dashboard({ pendingInvitations = [], stats }: Props) {
    const [showInvitations, setShowInvitations] = useState(
        pendingInvitations.length > 0,
    );
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string | undefined;

    const currency = stats?.currency ?? '';
    const money = (value?: string | number) =>
        `${currency} ${Number(value ?? 0).toFixed(2)}`.trim();

    const trendData = (stats?.trend14 ?? []).map((row) => ({
        date: row.date.slice(5),
        gross: Number(row.gross),
        count: row.count,
    }));
    const methodData = (stats?.byMethod30 ?? []).map((row) => ({
        name: row.method.replace('_', ' '),
        value: Number(row.amount),
    }));
    const channelData = (stats?.byChannel30 ?? []).map((row) => ({
        name: row.channel,
        value: Number(row.total),
    }));
    const planData = (stats?.byPlan30 ?? []).map((row) => ({
        name: row.plan_name ?? '—',
        revenue: Number(row.revenue),
        qty: row.qty,
    }));
    const voucherData = Object.entries(stats?.voucherInventory ?? {})
        .filter(([, count]) => count > 0)
        .map(([status, count]) => ({ name: status, value: count }));

    const change = stats?.monthChangePct;
    const hasSales = (stats?.month?.count ?? 0) > 0;

    const kpis: { label: string; value: string; hint?: string }[] = [
        {
            label: "Today's gross",
            value: money(stats?.today?.gross),
            hint: `${stats?.today?.count ?? 0} sales · avg ${money(stats?.today?.average_ticket)}`,
        },
        {
            label: "Today's net",
            value: money(stats?.today?.net),
            hint: `fees ${money(stats?.today?.fees)} · tax ${money(stats?.today?.tax)}`,
        },
        {
            label: 'Last 30 days',
            value: money(stats?.month?.gross),
            hint:
                change === null || change === undefined
                    ? `${stats?.month?.count ?? 0} sales`
                    : `${change >= 0 ? '+' : ''}${change}% vs previous 30 days`,
        },
        {
            label: 'Unused vouchers',
            value: String(stats?.voucherUnused ?? 0),
            hint: stats?.lowStock
                ? 'Low stock — generate more'
                : `${stats?.voucherActive ?? 0} active`,
        },
        {
            label: 'Active users',
            value: String(stats?.activeUsers ?? 0),
            hint: stats?.lastSyncAt
                ? `last synced ${new Date(stats.lastSyncAt).toLocaleString()}`
                : 'run a resync on the Router page',
        },
        {
            label: 'Pending transfers',
            value: String(stats?.pendingTransfers ?? 0),
            hint: 'awaiting confirmation at POS',
        },
        {
            label: 'Router',
            value: stats?.router ? stats.router.status : 'not connected',
            hint: stats?.router
                ? `${stats.router.identity ?? ''} ${stats.router.version ?? ''}`.trim()
                : 'add a router to go live',
        },
    ];

    const chartCard = (
        title: string,
        chart: React.ReactNode,
        empty: boolean,
    ) => (
        <div className="corner-frame rounded-xl border border-sidebar-border/70 bg-card p-4 dark:border-sidebar-border">
            <h2 className="mb-3 font-medium">{title}</h2>
            {empty ? (
                <p className="py-10 text-center text-sm text-muted-foreground">
                    No sales data yet — charts will appear after the first
                    sales.
                </p>
            ) : (
                chart
            )}
        </div>
    );

    const doughnut = (data: { name: string; value: number }[]) => (
        <ResponsiveContainer width="100%" height={240}>
            <PieChart>
                <Tooltip
                    formatter={(value) =>
                        typeof value === 'number' ? money(value) : String(value)
                    }
                />
                <Legend />
                <Pie
                    data={data}
                    dataKey="value"
                    nameKey="name"
                    innerRadius={55}
                    outerRadius={85}
                    paddingAngle={2}
                >
                    {data.map((entry, index) => (
                        <Cell
                            key={entry.name}
                            fill={COLORS[index % COLORS.length]}
                        />
                    ))}
                </Pie>
            </PieChart>
        </ResponsiveContainer>
    );

    return (
        <>
            <Head title="Dashboard" />
            <PendingInvitationsModal
                invitations={pendingInvitations}
                open={pendingInvitations.length > 0 && showInvitations}
                onOpenChange={setShowInvitations}
            />
            <div className="flex h-full flex-1 flex-col gap-4 overflow-x-auto rounded-xl p-4">
                {stats?.suspended ? (
                    <div className="rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm">
                        This tenant is <strong>suspended</strong> by the
                        platform. Admin is read-only.
                    </div>
                ) : null}

                {stats?.alerts && stats.alerts.length > 0 ? (
                    <div className="rounded-lg border border-destructive/40 bg-destructive/10 p-4">
                        <h2 className="mb-2 font-medium text-destructive">
                            Attention needed
                        </h2>
                        <ul className="list-disc space-y-1 pl-5 text-sm">
                            {stats.alerts.map((alert) => (
                                <li key={alert.type}>{alert.message}</li>
                            ))}
                        </ul>
                    </div>
                ) : null}

                {stats?.drift && stats.drift.problems > 0 ? (
                    <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
                        Router config drift detected: {stats.drift.problems}{' '}
                        component(s) not OK ({stats.drift.components.join(', ')}
                        )
                        {slug ? (
                            <>
                                {' '}
                                <Link
                                    href={`/${slug}/router`}
                                    className="font-medium underline"
                                >
                                    Review on Router page
                                </Link>
                            </>
                        ) : null}
                    </div>
                ) : null}

                {stats?.lowStock ? (
                    <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
                        Low voucher stock: only {stats?.voucherUnused ?? 0}{' '}
                        unused vouchers left.
                    </div>
                ) : null}

                <div className="grid auto-rows-min gap-4 md:grid-cols-3 xl:grid-cols-7">
                    {kpis.map((kpi) => (
                        <div
                            key={kpi.label}
                            className="corner-frame rounded-xl border border-sidebar-border/70 bg-card p-4 dark:border-sidebar-border"
                        >
                            <p className="text-sm text-muted-foreground">
                                {kpi.label}
                            </p>
                            <p className="mt-1 truncate text-xl font-semibold capitalize">
                                {kpi.value}
                            </p>
                            {kpi.hint ? (
                                <p className="mt-1 truncate text-xs text-muted-foreground">
                                    {kpi.hint}
                                </p>
                            ) : null}
                        </div>
                    ))}
                </div>

                <div className="grid gap-4 xl:grid-cols-2">
                    {chartCard(
                        'Revenue — last 14 days',
                        <ResponsiveContainer width="100%" height={240}>
                            <AreaChart data={trendData}>
                                <CartesianGrid strokeDasharray="3 3" />
                                <XAxis dataKey="date" />
                                <YAxis />
                                <Tooltip
                                    formatter={(value) =>
                                        typeof value === 'number'
                                            ? money(value)
                                            : String(value)
                                    }
                                />
                                <Area
                                    type="monotone"
                                    dataKey="gross"
                                    stroke="#a8872a"
                                    fill="#a8872a"
                                    fillOpacity={0.25}
                                />
                            </AreaChart>
                        </ResponsiveContainer>,
                        !hasSales,
                    )}
                    {chartCard(
                        'Revenue by payment method (30 days)',
                        doughnut(methodData),
                        methodData.length === 0,
                    )}
                    {chartCard(
                        'Revenue by channel (30 days)',
                        doughnut(channelData),
                        channelData.length === 0,
                    )}
                    {chartCard(
                        'Voucher inventory',
                        doughnut(voucherData),
                        voucherData.length === 0,
                    )}
                    {chartCard(
                        'Peak hours — active sessions (7 days)',
                        <ResponsiveContainer width="100%" height={240}>
                            <BarChart data={stats?.peakHours ?? []}>
                                <CartesianGrid strokeDasharray="3 3" />
                                <XAxis dataKey="label" fontSize={10} />
                                <YAxis allowDecimals={false} />
                                <Tooltip
                                    formatter={(value) =>
                                        typeof value === 'number'
                                            ? `${value} sessions`
                                            : String(value)
                                    }
                                />
                                <Bar dataKey="peak" fill="#5b7a99" />
                            </BarChart>
                        </ResponsiveContainer>,
                        (stats?.peakHours ?? []).every(
                            (point) => point.peak === 0,
                        ),
                    )}
                    {chartCard(
                        'Active sessions (last 24h)',
                        <ResponsiveContainer width="100%" height={240}>
                            <AreaChart data={stats?.sessionTrend ?? []}>
                                <CartesianGrid strokeDasharray="3 3" />
                                <XAxis dataKey="label" fontSize={10} />
                                <YAxis allowDecimals={false} />
                                <Tooltip
                                    formatter={(value) =>
                                        typeof value === 'number'
                                            ? `${value} sessions`
                                            : String(value)
                                    }
                                />
                                <Area
                                    type="monotone"
                                    dataKey="peak"
                                    name="Peak sessions"
                                    stroke="#5b7a99"
                                    fill="#5b7a99"
                                    fillOpacity={0.25}
                                />
                            </AreaChart>
                        </ResponsiveContainer>,
                        (stats?.sessionTrend ?? []).every(
                            (point) => point.peak === 0,
                        ),
                    )}
                    {chartCard(
                        'Top plans by revenue (30 days)',
                        <ResponsiveContainer width="100%" height={240}>
                            <BarChart data={planData}>
                                <CartesianGrid strokeDasharray="3 3" />
                                <XAxis dataKey="name" />
                                <YAxis />
                                <Tooltip
                                    formatter={(value) =>
                                        typeof value === 'number'
                                            ? money(value)
                                            : String(value)
                                    }
                                />
                                <Bar dataKey="revenue" fill="#a8872a" />
                            </BarChart>
                        </ResponsiveContainer>,
                        planData.length === 0,
                    )}
                    <div className="corner-frame rounded-xl border border-sidebar-border/70 bg-card p-4 dark:border-sidebar-border">
                        <h2 className="mb-3 font-medium">
                            Today by payment method
                        </h2>
                        {stats?.byMethod && stats.byMethod.length > 0 ? (
                            <ul className="space-y-1 text-sm">
                                {stats.byMethod.map((row) => (
                                    <li
                                        key={row.method}
                                        className="flex justify-between"
                                    >
                                        <span className="capitalize">
                                            {row.method.replace('_', ' ')}
                                        </span>
                                        <span>
                                            {money(row.amount)} · net{' '}
                                            {money(row.net)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <p className="py-6 text-sm text-muted-foreground">
                                No sales today yet.
                            </p>
                        )}
                        <div className="mt-4 flex flex-wrap gap-2">
                            {slug ? (
                                <>
                                    <Button asChild>
                                        <Link href={`/${slug}/pos`}>
                                            Open POS
                                        </Link>
                                    </Button>
                                    <Button variant="outline" asChild>
                                        <Link href={`/${slug}/vouchers`}>
                                            Vouchers
                                        </Link>
                                    </Button>
                                    <Button variant="outline" asChild>
                                        <Link href={`/${slug}/router`}>
                                            Router
                                        </Link>
                                    </Button>
                                </>
                            ) : null}
                        </div>
                        {stats?.router ? (
                            <p className="mt-3">
                                <Badge
                                    variant={
                                        stats.router.status === 'online'
                                            ? 'default'
                                            : 'secondary'
                                    }
                                >
                                    router {stats.router.status}
                                </Badge>
                            </p>
                        ) : null}
                    </div>
                </div>
            </div>
        </>
    );
}

Dashboard.layout = (props: { currentTeam?: { slug: string } | null }) => ({
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: props.currentTeam ? dashboard(props.currentTeam.slug) : '/',
        },
    ],
});
