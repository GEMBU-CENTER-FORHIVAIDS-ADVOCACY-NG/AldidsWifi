import { Head, useForm } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export default function PlatformOnboard() {
    const form = useForm({
        tenant_name: '',
        status: 'trial',
        currency: 'NGN',
        timezone: 'Africa/Lagos',
        owner_name: '',
        owner_email: '',
        owner_password: '',
        router_host: '',
        router_port: '',
        router_driver: 'binary_api',
        router_username: '',
        router_password: '',
        router_use_ssl: false,
        plan_name: '',
        plan_price: '',
        plan_rate: '',
        paystack_secret: '',
    });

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

    const section = (
        step: string,
        title: string,
        hint: string,
        children: React.ReactNode,
    ) => (
        <section className="rounded-lg border bg-card p-4">
            <h2 className="font-medium">
                <span className="text-muted-foreground">{step}</span> {title}
            </h2>
            <p className="mb-3 text-sm text-muted-foreground">{hint}</p>
            <div className="grid gap-3 md:grid-cols-3">{children}</div>
        </section>
    );

    return (
        <>
            <Head title="New tenant" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Onboard a new tenant"
                    description="Create the business, its owner login, and optionally its MikroTik router, first plan, and Paystack key — the owner finishes router auto-config from the Router page."
                />

                <form
                    className="flex flex-col space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/platform/tenants');
                    }}
                >
                    {section(
                        'Step 1',
                        'Tenant',
                        'The business/site. Status starts as trial unless you set it live.',
                        <>
                            {field('Business name', 'tenant_name', {
                                required: true,
                            })}
                            <div>
                                <Label>Status</Label>
                                <select
                                    className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                                    value={form.data.status}
                                    onChange={(e) =>
                                        form.setData('status', e.target.value)
                                    }
                                >
                                    <option value="trial">Trial</option>
                                    <option value="active">Active</option>
                                    <option value="suspended">Suspended</option>
                                </select>
                            </div>
                            {field('Currency', 'currency')}
                            {field('Timezone', 'timezone')}
                        </>,
                    )}

                    {section(
                        'Step 2',
                        'Owner account',
                        'The tenant owner login. Share these credentials with the customer; they can change the password after first login.',
                        <>
                            {field('Owner name', 'owner_name', {
                                required: true,
                            })}
                            {field('Owner email', 'owner_email', {
                                required: true,
                                type: 'email',
                            })}
                            {field('Owner password', 'owner_password', {
                                required: true,
                                type: 'password',
                                autoComplete: 'new-password',
                            })}
                        </>,
                    )}

                    {section(
                        'Step 3 (optional)',
                        'MikroTik router',
                        'Leave blank to let the owner add it later from the Router page. v6 → Binary API port 8728; v7 → REST port 443 with SSL. Use the least-privilege app-api account, not the admin password.',
                        <>
                            {field('Router host/IP', 'router_host')}
                            {field('Port', 'router_port', {
                                type: 'number',
                            })}
                            <div>
                                <Label>Driver</Label>
                                <select
                                    className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                                    value={form.data.router_driver}
                                    onChange={(e) =>
                                        form.setData(
                                            'router_driver',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="binary_api">
                                        Binary API (RouterOS v6)
                                    </option>
                                    <option value="rest">
                                        REST (RouterOS v7)
                                    </option>
                                </select>
                            </div>
                            {field('Router username', 'router_username')}
                            {field('Router password', 'router_password', {
                                type: 'password',
                                autoComplete: 'new-password',
                            })}
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={form.data.router_use_ssl}
                                    onChange={(e) =>
                                        form.setData(
                                            'router_use_ssl',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Use SSL (REST)
                            </label>
                        </>,
                    )}

                    {section(
                        'Step 4 (optional)',
                        'First plan',
                        'One starter plan; more can be added on the Plans page.',
                        <>
                            {field('Plan name', 'plan_name')}
                            {field('Price', 'plan_price', {
                                type: 'number',
                                step: '0.01',
                            })}
                            {field('Rate limit', 'plan_rate', {
                                placeholder: '512K/512K',
                            })}
                        </>,
                    )}

                    {section(
                        'Step 5 (optional)',
                        'Paystack (tenant’s own key)',
                        'Stored encrypted, masked in the UI. Test keys start with sk_test_, live keys with sk_live_.',
                        <>
                            {field('Paystack secret key', 'paystack_secret', {
                                type: 'password',
                                autoComplete: 'new-password',
                            })}
                        </>,
                    )}

                    <div>
                        <Button type="submit" disabled={form.processing}>
                            Create tenant
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}
