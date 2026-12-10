import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Plan = {
    id: number;
    name: string;
    price: string;
    currency: string;
    durationMinutes: number | null;
    dataLimitBytes: number | null;
    rateLimit: string | null;
    sharedUsers: number;
    validityDays: number | null;
    routerProfileName: string;
    active: boolean;
    unusedVouchers: number;
    source?: string;
};

type Props = {
    plans: Plan[];
    canManage: boolean;
};

export default function PlansIndex({ plans, canManage }: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const [editing, setEditing] = useState<Plan | null>(null);

    const form = useForm({
        name: '',
        price: '',
        duration_minutes: '',
        validity_days: '',
        data_limit_mb: '',
        upload_rate: '',
        download_rate: '',
        shared_users: '1',
        router_profile_name: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (editing) {
            form.patch(`/${slug}/plans/${editing.id}`, {
                onSuccess: () => {
                    form.reset();
                    setEditing(null);
                },
            });
        } else {
            form.post(`/${slug}/plans`, {
                onSuccess: () => form.reset(),
            });
        }
    };

    const startEdit = (plan: Plan) => {
        setEditing(plan);
        // Pre-fill upload/download from the stored rate limit
        // (e.g. "512K/512K") so saving an edit never blanks the rate.
        const [uploadRate = '', downloadRate = ''] =
            plan.rateLimit?.split('/') ?? [];
        form.setData({
            name: plan.name,
            price: plan.price,
            duration_minutes: plan.durationMinutes?.toString() ?? '',
            validity_days: plan.validityDays?.toString() ?? '',
            data_limit_mb: plan.dataLimitBytes
                ? Math.round(plan.dataLimitBytes / 1048576).toString()
                : '',
            upload_rate: uploadRate,
            download_rate: downloadRate,
            shared_users: plan.sharedUsers.toString(),
            router_profile_name: plan.routerProfileName,
        });
    };

    const field = (
        label: string,
        name: keyof typeof form.data,
        props: Record<string, unknown> = {},
    ) => (
        <div>
            <Label htmlFor={name}>{label}</Label>
            <Input
                id={name}
                value={String(form.data[name] ?? '')}
                onChange={(e) => form.setData(name, e.target.value)}
                {...props}
            />
            <InputError message={form.errors[name]} />
        </div>
    );

    return (
        <>
            <Head title="Plans" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Plans"
                    description="Ticket plans sold on the portal and at the POS. Each plan maps to a MikroTik hotspot user profile."
                />

                <div className="corner-frame overflow-x-auto rounded-lg border bg-card">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b bg-muted/50 text-left">
                                <th className="px-3 py-2 font-medium">Name</th>
                                <th className="px-3 py-2 font-medium">Price</th>
                                <th className="px-3 py-2 font-medium">
                                    Duration
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Data limit
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Rate limit
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Shared
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Validity
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Router profile
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Source
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Unused
                                </th>
                                {canManage ? (
                                    <th className="px-3 py-2 font-medium">
                                        Action
                                    </th>
                                ) : null}
                            </tr>
                        </thead>
                        <tbody>
                            {plans.map((plan) => (
                                <tr
                                    key={plan.id}
                                    className="border-b last:border-0"
                                >
                                    <td className="px-3 py-2 font-medium">
                                        {plan.name}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {plan.currency} {plan.price}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {plan.durationMinutes
                                            ? plan.durationMinutes % 1440 === 0
                                                ? `${plan.durationMinutes / 1440}d`
                                                : plan.durationMinutes % 60 ===
                                                    0
                                                  ? `${plan.durationMinutes / 60}h`
                                                  : `${plan.durationMinutes} min`
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {plan.dataLimitBytes
                                            ? `${Math.round(plan.dataLimitBytes / 1048576)} MB`
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {plan.rateLimit ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {plan.sharedUsers}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {plan.validityDays
                                            ? `${plan.validityDays}d`
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {plan.routerProfileName}
                                    </td>
                                    <td className="px-3 py-2">
                                        {plan.source &&
                                        plan.source !== 'app' ? (
                                            <Badge variant="outline">
                                                {plan.source}
                                            </Badge>
                                        ) : (
                                            'app'
                                        )}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge
                                            variant={
                                                plan.active
                                                    ? 'default'
                                                    : 'secondary'
                                            }
                                        >
                                            {plan.active
                                                ? 'Active'
                                                : 'Inactive'}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2">
                                        {plan.unusedVouchers}
                                    </td>
                                    {canManage ? (
                                        <td className="px-3 py-2">
                                            <div className="flex gap-2">
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => {
                                                        startEdit(plan);
                                                        document
                                                            .getElementById(
                                                                'plan-form',
                                                            )
                                                            ?.scrollIntoView({
                                                                behavior:
                                                                    'smooth',
                                                            });
                                                    }}
                                                >
                                                    Edit
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        router.delete(
                                                            `/${slug}/plans/${plan.id}`,
                                                        )
                                                    }
                                                >
                                                    Deactivate
                                                </Button>
                                            </div>
                                        </td>
                                    ) : null}
                                </tr>
                            ))}
                            {plans.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={canManage ? 12 : 11}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No plans yet.
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                </div>

                {canManage ? (
                    <form
                        id="plan-form"
                        onSubmit={submit}
                        className="grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-3"
                    >
                        <h2 className="font-medium md:col-span-3">
                            {editing ? 'Edit plan' : 'New plan'}
                        </h2>
                        {field('Name', 'name', { required: true })}
                        {field('Price', 'price', {
                            required: true,
                            inputMode: 'decimal',
                        })}
                        {field('Duration (minutes)', 'duration_minutes')}
                        {field('Validity (days)', 'validity_days')}
                        {field('Data limit (MB)', 'data_limit_mb', {
                            placeholder: '3072 = 3GB',
                        })}
                        {field('Upload rate (e.g. 1M)', 'upload_rate')}
                        {field('Download rate (e.g. 5M)', 'download_rate')}
                        {field('Shared users', 'shared_users')}
                        {field('Router profile name', 'router_profile_name', {
                            placeholder: 'auto from name',
                        })}
                        <div className="flex items-end gap-2">
                            <Button type="submit" disabled={form.processing}>
                                {editing ? 'Save plan' : 'Create plan'}
                            </Button>
                            {editing ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => {
                                        setEditing(null);
                                        form.reset();
                                    }}
                                >
                                    Cancel
                                </Button>
                            ) : null}
                        </div>
                    </form>
                ) : null}
            </div>
        </>
    );
}
