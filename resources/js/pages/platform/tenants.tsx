import { Head, Link, router } from '@inertiajs/react';
import { useConfirm } from '@/components/confirm-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Tenant = {
    id: number;
    name: string;
    slug: string;
    status: string;
    currency: string;
    membersCount: number;
    plansCount: number;
    routerStatus: string | null;
    routerHost: string | null;
    activeSessions?: number;
    todayRevenue: string | number;
    ownerId?: number | null;
    ownerName?: string | null;
};

type Props = {
    tenants: Tenant[];
    totals: {
        tenants: number;
        suspended: number;
        routersOnline: number;
        revenueToday: string | number;
        activeSessions?: number;
    };
};

export default function PlatformTenants({ tenants, totals }: Props) {
    const confirm = useConfirm();
    const setStatus = (tenant: Tenant, status: string) =>
        router.patch(`/platform/tenants/${tenant.id}`, { status });

    return (
        <>
            <Head title="Platform tenants" />
            <div className="flex flex-col space-y-6 p-4">
                <div className="flex items-center justify-between gap-2">
                    <div>
                        <h1 className="text-xl font-semibold">Platform</h1>
                        <p className="text-sm text-muted-foreground">
                            All tenants (businesses/sites) on this install.
                        </p>
                    </div>
                    <div className="flex gap-2">
                        <Button variant="outline" asChild>
                            <Link href="/platform/settings">
                                Global settings
                            </Link>
                        </Button>
                        <Button asChild>
                            <Link href="/platform/tenants/create">
                                New tenant
                            </Link>
                        </Button>
                    </div>
                </div>

                <div className="grid gap-4 md:grid-cols-5">
                    {[
                        ['Tenants', totals.tenants],
                        ['Suspended', totals.suspended],
                        ['Routers online', totals.routersOnline],
                        ['Active sessions', totals.activeSessions ?? 0],
                        ['Revenue today', totals.revenueToday],
                    ].map(([label, value]) => (
                        <div
                            key={label}
                            className="rounded-lg border bg-card p-4"
                        >
                            <p className="text-sm text-muted-foreground">
                                {label}
                            </p>
                            <p className="mt-1 text-2xl font-semibold">
                                {value}
                            </p>
                        </div>
                    ))}
                </div>

                <div className="space-y-2">
                    {tenants.map((tenant) => (
                        <div
                            key={tenant.id}
                            className="flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-card p-4"
                        >
                            <div>
                                <div className="flex items-center gap-2">
                                    <span className="font-medium">
                                        {tenant.name}
                                    </span>
                                    <Badge
                                        variant={
                                            tenant.status === 'suspended'
                                                ? 'destructive'
                                                : 'secondary'
                                        }
                                    >
                                        {tenant.status}
                                    </Badge>
                                    <Badge variant="outline">
                                        router: {tenant.routerStatus ?? 'none'}
                                    </Badge>
                                </div>
                                <p className="text-sm text-muted-foreground">
                                    /{tenant.slug} · {tenant.membersCount}{' '}
                                    members · {tenant.plansCount} plans ·{' '}
                                    {tenant.activeSessions ?? 0} active sessions
                                    · {tenant.todayRevenue} today
                                </p>
                            </div>
                            <div className="flex gap-2">
                                <Button size="sm" variant="outline" asChild>
                                    <Link
                                        href={`/platform/tenants/${tenant.id}/edit`}
                                    >
                                        Edit
                                    </Link>
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    className="text-destructive"
                                    onClick={async () => {
                                        if (
                                            await confirm({
                                                title: 'Delete tenant',
                                                message: `Delete tenant “${tenant.name}”? Members lose access immediately (soft delete, audit-logged).`,
                                                confirmLabel: 'Delete tenant',
                                                destructive: true,
                                            })
                                        ) {
                                            router.delete(
                                                `/platform/tenants/${tenant.id}`,
                                            );
                                        }
                                    }}
                                >
                                    Delete
                                </Button>
                                {tenant.ownerId ? (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={async () => {
                                            if (
                                                await confirm({
                                                    title: 'Impersonate user',
                                                    message: `Impersonate ${tenant.ownerName ?? 'the tenant owner'}? This is audit-logged.`,
                                                    confirmLabel: 'Impersonate',
                                                })
                                            ) {
                                                router.post(
                                                    `/platform/impersonate/${tenant.ownerId}`,
                                                );
                                            }
                                        }}
                                    >
                                        Impersonate owner
                                    </Button>
                                ) : null}
                                {tenant.status === 'suspended' ? (
                                    <Button
                                        size="sm"
                                        onClick={() =>
                                            setStatus(tenant, 'active')
                                        }
                                    >
                                        Reactivate
                                    </Button>
                                ) : (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            setStatus(tenant, 'suspended')
                                        }
                                    >
                                        Suspend
                                    </Button>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            </div>
        </>
    );
}
