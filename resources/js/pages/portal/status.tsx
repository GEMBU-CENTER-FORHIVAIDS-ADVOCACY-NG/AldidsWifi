import { Head } from '@inertiajs/react';

type Voucher = {
    code: string;
    status: string;
    planName: string | null;
    planPrice: string | null;
    currency: string;
    dataLimitBytes: number | null;
    dataUsedBytes: number;
    durationMinutes: number | null;
    uptimeUsedSeconds: number;
    activatedAt: string | null;
    expiresAt: string | null;
    soldAt: string | null;
    macAddress: string | null;
    receiptNo: string | null;
};

type Props = {
    tenant: {
        name: string;
        slug: string;
        suspended: boolean;
        supportPhone?: string | null;
    };
    found: boolean;
    code: string | null;
    voucher: Voucher | null;
    lastSyncAt: string | null;
};

function formatBytes(bytes: number): string {
    if (bytes >= 1073741824) return `${(bytes / 1073741824).toFixed(2)} GB`;
    if (bytes >= 1048576) return `${(bytes / 1048576).toFixed(1)} MB`;
    if (bytes >= 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${bytes} B`;
}

function formatUptime(seconds: number): string {
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    if (h >= 24) return `${Math.floor(h / 24)}d ${h % 24}h`;
    return h > 0 ? `${h}h ${m}m` : `${m}m`;
}

export default function PortalStatus({
    tenant,
    found,
    code,
    voucher,
    lastSyncAt,
}: Props) {
    const dataPct =
        voucher?.dataLimitBytes && voucher.dataLimitBytes > 0
            ? Math.min(
                  100,
                  Math.round(
                      (voucher.dataUsedBytes / voucher.dataLimitBytes) * 100,
                  ),
              )
            : null;

    return (
        <>
            <Head title="Ticket status" />
            <main className="mx-auto min-h-screen w-full max-w-md bg-background p-4 text-foreground">
                <header className="py-6 text-center">
                    <h1 className="text-2xl font-bold">{tenant.name}</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Check your ticket status
                    </p>
                </header>

                {tenant.suspended ? (
                    <div className="rounded-lg border border-amber-500/50 bg-amber-500/10 p-4 text-center text-sm">
                        This hotspot is temporarily unavailable.
                    </div>
                ) : (
                    <>
                        <form
                            method="get"
                            action={`/p/${tenant.slug}/status`}
                            className="space-y-3"
                        >
                            <input
                                name="code"
                                required
                                defaultValue={code ?? ''}
                                className="w-full rounded-md border bg-card px-3 py-3 font-mono text-lg uppercase"
                                placeholder="Enter voucher code"
                                autoComplete="off"
                                autoCapitalize="characters"
                            />
                            <button
                                type="submit"
                                className="w-full rounded-md bg-primary py-3 font-medium text-primary-foreground"
                            >
                                Check status
                            </button>
                        </form>

                        {code && !found ? (
                            <p className="mt-4 rounded-lg bg-destructive/10 p-3 text-center text-sm text-destructive">
                                No ticket found for code “{code}”.
                                {tenant.supportPhone
                                    ? ` Ask staff or call ${tenant.supportPhone}.`
                                    : ''}
                            </p>
                        ) : null}

                        {voucher ? (
                            <div className="mt-4 space-y-3 rounded-lg border bg-card p-4">
                                <div className="flex items-center justify-between">
                                    <span className="font-mono text-xl font-bold tracking-widest">
                                        {voucher.code}
                                    </span>
                                    <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-medium capitalize">
                                        {voucher.status}
                                    </span>
                                </div>
                                <dl className="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                                    <dt className="text-muted-foreground">
                                        Plan
                                    </dt>
                                    <dd className="text-right font-medium">
                                        {voucher.planName ?? '—'}
                                        {voucher.planPrice
                                            ? ` · ${voucher.currency} ${voucher.planPrice}`
                                            : ''}
                                    </dd>
                                    {voucher.receiptNo ? (
                                        <>
                                            <dt className="text-muted-foreground">
                                                Receipt
                                            </dt>
                                            <dd className="text-right">
                                                {voucher.receiptNo}
                                            </dd>
                                        </>
                                    ) : null}
                                    <dt className="text-muted-foreground">
                                        Data used
                                    </dt>
                                    <dd className="text-right">
                                        {formatBytes(voucher.dataUsedBytes)}
                                        {voucher.dataLimitBytes
                                            ? ` of ${formatBytes(voucher.dataLimitBytes)}`
                                            : ''}
                                    </dd>
                                    <dt className="text-muted-foreground">
                                        Time used
                                    </dt>
                                    <dd className="text-right">
                                        {formatUptime(
                                            voucher.uptimeUsedSeconds,
                                        )}
                                        {voucher.durationMinutes
                                            ? ` of ${Math.round(voucher.durationMinutes / 60)}h`
                                            : ''}
                                    </dd>
                                    {voucher.expiresAt ? (
                                        <>
                                            <dt className="text-muted-foreground">
                                                Expires
                                            </dt>
                                            <dd className="text-right">
                                                {new Date(
                                                    voucher.expiresAt,
                                                ).toLocaleString()}
                                            </dd>
                                        </>
                                    ) : null}
                                    {voucher.macAddress ? (
                                        <>
                                            <dt className="text-muted-foreground">
                                                Device (MAC)
                                            </dt>
                                            <dd className="text-right font-mono text-xs">
                                                {voucher.macAddress}
                                            </dd>
                                        </>
                                    ) : null}
                                </dl>
                                {dataPct !== null ? (
                                    <div>
                                        <div className="h-2 overflow-hidden rounded-full bg-muted">
                                            <div
                                                className="h-full bg-primary"
                                                style={{ width: `${dataPct}%` }}
                                            />
                                        </div>
                                        <p className="mt-1 text-right text-xs text-muted-foreground">
                                            {dataPct}% of data used
                                        </p>
                                    </div>
                                ) : null}
                                {lastSyncAt ? (
                                    <p className="text-xs text-muted-foreground">
                                        Usage figures updated{' '}
                                        {new Date(lastSyncAt).toLocaleString()}
                                    </p>
                                ) : null}
                            </div>
                        ) : null}

                        <p className="mt-6 text-center text-sm">
                            <a
                                href={`/p/${tenant.slug}`}
                                className="text-primary underline"
                            >
                                Back to buy / login
                            </a>
                        </p>
                    </>
                )}

                <footer className="py-8 text-center text-xs text-muted-foreground">
                    {tenant.supportPhone
                        ? `Support: ${tenant.supportPhone}`
                        : tenant.name}
                </footer>
            </main>
        </>
    );
}
