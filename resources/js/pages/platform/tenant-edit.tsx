import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useConfirm } from '@/components/confirm-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Props = {
    tenant: {
        id: number;
        name: string;
        slug: string;
        status: string;
        currency: string;
        timezone: string;
        locale: string;
        isPersonal: boolean;
        maxStaff: number | null;
        maxVouchers: number | null;
        membersCount: number;
        plansCount: number;
        routerStatus: string | null;
        routerHost: string | null;
    };
    timezones: string[];
};

export default function PlatformTenantEdit({ tenant, timezones }: Props) {
    const confirm = useConfirm();
    const page = usePage();
    const flash = page.props as {
        flash?: { toast?: { type: string; message: string }; success?: string };
        errors?: { tenant?: string };
    };
    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;
    const statusError =
        flash.flash?.toast?.type === 'error'
            ? statusMessage
            : flash.errors?.tenant;

    const form = useForm({
        name: tenant.name,
        currency: tenant.currency,
        timezone: tenant.timezone,
        locale: tenant.locale,
        max_staff: tenant.maxStaff !== null ? String(tenant.maxStaff) : '',
        max_vouchers:
            tenant.maxVouchers !== null ? String(tenant.maxVouchers) : '',
    });

    const selectClass =
        'h-9 w-full rounded-md border bg-background px-3 text-sm';

    return (
        <>
            <Head title={`Edit ${tenant.name}`} />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title={`Edit tenant: ${tenant.name}`}
                    description={`/${tenant.slug} · ${tenant.membersCount} members · ${tenant.plansCount} plans · router: ${tenant.routerStatus ?? 'none'}${tenant.routerHost ? ` (${tenant.routerHost})` : ''}`}
                />

                <Link
                    href="/platform/tenants"
                    className="text-sm text-primary underline"
                >
                    Back to tenants
                </Link>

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

                <div className="flex gap-2">
                    <Badge
                        variant={
                            tenant.status === 'suspended'
                                ? 'destructive'
                                : 'secondary'
                        }
                    >
                        {tenant.status}
                    </Badge>
                    {tenant.isPersonal ? (
                        <Badge variant="outline">personal team</Badge>
                    ) : null}
                </div>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.patch(`/platform/tenants/${tenant.id}/details`);
                    }}
                    className="grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-2"
                >
                    <div className="space-y-1.5 md:col-span-2">
                        <Label htmlFor="name">Tenant name</Label>
                        <Input
                            id="name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <p className="text-xs text-muted-foreground">
                            Renaming regenerates the URL slug.
                        </p>
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="currency">Currency</Label>
                        <Input
                            id="currency"
                            maxLength={3}
                            value={form.data.currency}
                            onChange={(e) =>
                                form.setData(
                                    'currency',
                                    e.target.value.toUpperCase(),
                                )
                            }
                        />
                        <InputError message={form.errors.currency} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="timezone">Timezone</Label>
                        <select
                            id="timezone"
                            className={selectClass}
                            value={form.data.timezone}
                            onChange={(e) =>
                                form.setData('timezone', e.target.value)
                            }
                        >
                            {timezones.map((tz) => (
                                <option key={tz} value={tz}>
                                    {tz}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.timezone} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="locale">Locale</Label>
                        <Input
                            id="locale"
                            maxLength={16}
                            value={form.data.locale}
                            onChange={(e) =>
                                form.setData('locale', e.target.value)
                            }
                        />
                        <InputError message={form.errors.locale} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="max_staff">
                            Max staff (blank = unlimited)
                        </Label>
                        <Input
                            id="max_staff"
                            type="number"
                            min={0}
                            value={form.data.max_staff}
                            onChange={(e) =>
                                form.setData('max_staff', e.target.value)
                            }
                        />
                        <InputError message={form.errors.max_staff} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="max_vouchers">
                            Max vouchers (blank = unlimited)
                        </Label>
                        <Input
                            id="max_vouchers"
                            type="number"
                            min={0}
                            value={form.data.max_vouchers}
                            onChange={(e) =>
                                form.setData('max_vouchers', e.target.value)
                            }
                        />
                        <InputError message={form.errors.max_vouchers} />
                    </div>
                    <div className="md:col-span-2">
                        <Button type="submit" disabled={form.processing}>
                            Save tenant
                        </Button>
                    </div>
                </form>

                <div className="space-y-3 rounded-lg border border-destructive/40 bg-destructive/10 p-4">
                    <h2 className="font-medium text-destructive">
                        Delete tenant
                    </h2>
                    <p className="text-sm">
                        Soft-deletes the tenant (members lose access
                        immediately; data is retained and can be restored from
                        the database if needed).
                    </p>
                    <Button
                        variant="destructive"
                        onClick={async () => {
                            if (
                                await confirm({
                                    title: 'Delete tenant',
                                    message: `Delete tenant “${tenant.name}” (/​${tenant.slug})? This is audit-logged and members lose access immediately.`,
                                    confirmLabel: 'Delete tenant',
                                    destructive: true,
                                })
                            ) {
                                router.delete(`/platform/tenants/${tenant.id}`);
                            }
                        }}
                    >
                        Delete tenant
                    </Button>
                </div>
            </div>
        </>
    );
}
