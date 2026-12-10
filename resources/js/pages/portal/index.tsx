import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';

type Plan = {
    id: number;
    name: string;
    price: string;
    currency: string;
    durationMinutes: number | null;
    dataLimitBytes: number | null;
    rateLimit: string | null;
    validityDays: number | null;
};

type Props = {
    tenant: {
        name: string;
        slug: string;
        currency: string;
        suspended: boolean;
        welcomeText?: string | null;
        supportPhone?: string | null;
        footer?: string | null;
        offlinePaymentEnabled: boolean;
        bankDetails?: string | null;
    };
    plans: Plan[];
    gateways: string[];
    linkLogin?: string | null;
    linkOrig?: string | null;
    mac?: string | null;
    ip?: string | null;
    portalToken?: string | null;
    tokenValid: boolean;
    linkLoginValid: boolean;
    error?: string | null;
    hotspotDns?: string | null;
};

export default function PortalIndex({
    tenant,
    plans,
    gateways,
    linkLogin,
    mac,
    ip,
    portalToken,
    error,
}: Props) {
    const [planId, setPlanId] = useState(plans[0]?.id?.toString() ?? '');
    const [tab, setTab] = useState<'buy' | 'login' | 'recover'>('buy');

    const buy = useForm({
        plan_id: planId,
        provider: gateways[0] ?? 'paystack',
        name: '',
        phone: '',
        email: '',
        mac: mac ?? undefined,
        ip: ip ?? undefined,
        portal_token: portalToken ?? undefined,
    });

    const recover = useForm({ phone: '', email: '', reference: '' });

    const selected = plans.find((plan) => plan.id === Number(planId));

    return (
        <>
            <Head title={tenant.name} />
            <main className="mx-auto min-h-screen w-full max-w-md bg-background p-4 text-foreground">
                <header className="py-6 text-center">
                    <h1 className="text-2xl font-bold">{tenant.name}</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {tenant.welcomeText ??
                            'Welcome — choose a ticket below.'}
                    </p>
                </header>

                {tenant.suspended ? (
                    <div className="rounded-lg border border-amber-500/50 bg-amber-500/10 p-4 text-center text-sm">
                        This hotspot is temporarily unavailable. Please try
                        again later or contact the attendant.
                    </div>
                ) : (
                    <>
                        {error ? (
                            <p className="mb-3 rounded-md bg-destructive/10 p-3 text-sm text-destructive">
                                {error}
                            </p>
                        ) : null}

                        <div className="mb-4 grid grid-cols-3 gap-1 rounded-lg bg-muted p-1 text-sm">
                            {(
                                [
                                    ['buy', 'Buy ticket'],
                                    ['login', 'I have a voucher'],
                                    ['recover', 'Recover ticket'],
                                ] as const
                            ).map(([value, label]) => (
                                <button
                                    key={value}
                                    type="button"
                                    onClick={() => setTab(value)}
                                    className={`rounded-md px-2 py-2 ${
                                        tab === value
                                            ? 'bg-background font-medium shadow-sm'
                                            : 'text-muted-foreground'
                                    }`}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>

                        {tab === 'login' ? (
                            <form
                                className="space-y-3"
                                method="post"
                                action={linkLogin ?? undefined}
                            >
                                <div>
                                    <label className="text-sm font-medium">
                                        Voucher code
                                    </label>
                                    <input
                                        name="username"
                                        required
                                        className="mt-1 w-full rounded-md border bg-card px-3 py-3 font-mono text-lg"
                                        placeholder="e.g. AB12CD34"
                                        autoComplete="off"
                                    />
                                </div>
                                <div>
                                    <label className="text-sm font-medium">
                                        Password (if printed)
                                    </label>
                                    <input
                                        name="password"
                                        className="mt-1 w-full rounded-md border bg-card px-3 py-3 font-mono"
                                        autoComplete="off"
                                    />
                                </div>
                                <button
                                    type="submit"
                                    disabled={!linkLogin}
                                    className="w-full rounded-md bg-primary py-3 font-medium text-primary-foreground disabled:opacity-50"
                                >
                                    Connect to Wi-Fi
                                </button>
                                {!linkLogin ? (
                                    <p className="text-center text-xs text-muted-foreground">
                                        Open this page from the Wi-Fi login
                                        screen to connect with a voucher.
                                    </p>
                                ) : null}
                            </form>
                        ) : null}

                        {tab === 'buy' ? (
                            <form
                                className="space-y-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    buy.setData('plan_id', planId);
                                    buy.transform((data) => ({
                                        ...data,
                                        plan_id: planId,
                                    }));
                                    buy.post(`/p/${tenant.slug}/purchase`);
                                }}
                            >
                                <div className="space-y-2">
                                    {plans.map((plan) => (
                                        <button
                                            key={plan.id}
                                            type="button"
                                            onClick={() =>
                                                setPlanId(plan.id.toString())
                                            }
                                            className={`flex w-full items-center justify-between rounded-lg border bg-card p-3 text-left ${
                                                planId === plan.id.toString()
                                                    ? 'border-primary ring-1 ring-primary'
                                                    : ''
                                            }`}
                                        >
                                            <span>
                                                <span className="font-medium">
                                                    {plan.name}
                                                </span>
                                                <span className="block text-xs text-muted-foreground">
                                                    {plan.durationMinutes
                                                        ? `${plan.durationMinutes} min`
                                                        : ''}
                                                    {plan.dataLimitBytes
                                                        ? ` · ${Math.round(plan.dataLimitBytes / 1048576)} MB`
                                                        : ''}
                                                    {plan.rateLimit
                                                        ? ` · ${plan.rateLimit}`
                                                        : ''}
                                                </span>
                                            </span>
                                            <span className="font-semibold">
                                                {plan.currency} {plan.price}
                                            </span>
                                        </button>
                                    ))}
                                    {plans.length === 0 ? (
                                        <p className="text-center text-sm text-muted-foreground">
                                            No tickets are on sale right now.
                                        </p>
                                    ) : null}
                                </div>

                                <input
                                    className="w-full rounded-md border bg-card px-3 py-2.5"
                                    placeholder="Phone number"
                                    value={buy.data.phone}
                                    onChange={(e) =>
                                        buy.setData('phone', e.target.value)
                                    }
                                />
                                <input
                                    className="w-full rounded-md border bg-card px-3 py-2.5"
                                    placeholder="Email (for receipt)"
                                    type="email"
                                    value={buy.data.email}
                                    onChange={(e) =>
                                        buy.setData('email', e.target.value)
                                    }
                                />
                                {gateways.length > 0 ? (
                                    <select
                                        className="w-full rounded-md border bg-card px-3 py-2.5"
                                        value={buy.data.provider}
                                        onChange={(e) =>
                                            buy.setData(
                                                'provider',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {gateways.map((gateway) => (
                                            <option
                                                key={gateway}
                                                value={gateway}
                                            >
                                                Pay with {gateway}
                                            </option>
                                        ))}
                                    </select>
                                ) : null}
                                {buy.errors.provider ||
                                buy.errors.plan_id ||
                                buy.errors.email ? (
                                    <p
                                        role="alert"
                                        className="rounded-md bg-destructive/10 p-3 text-sm text-destructive"
                                    >
                                        {buy.errors.provider ??
                                            buy.errors.plan_id ??
                                            buy.errors.email}
                                    </p>
                                ) : null}
                                <button
                                    type="submit"
                                    disabled={
                                        buy.processing ||
                                        plans.length === 0 ||
                                        gateways.length === 0
                                    }
                                    className="w-full rounded-md bg-primary py-3 font-medium text-primary-foreground disabled:opacity-50"
                                >
                                    {selected
                                        ? `Pay ${selected.currency} ${selected.price}`
                                        : 'Buy ticket'}
                                </button>
                                {gateways.length === 0 ? (
                                    <p className="text-center text-xs text-muted-foreground">
                                        Online payment is not enabled yet.
                                        {tenant.offlinePaymentEnabled
                                            ? ' Pay cash or transfer to the attendant/cashier and use your voucher.'
                                            : ''}
                                    </p>
                                ) : null}
                                {tenant.offlinePaymentEnabled &&
                                tenant.bankDetails ? (
                                    <pre className="rounded-md bg-muted p-3 text-xs whitespace-pre-wrap">
                                        {tenant.bankDetails}
                                    </pre>
                                ) : null}
                            </form>
                        ) : null}

                        {tab === 'recover' ? (
                            <form
                                className="space-y-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    recover.post(`/p/${tenant.slug}/recover`);
                                }}
                            >
                                <input
                                    className="w-full rounded-md border bg-card px-3 py-2.5"
                                    placeholder="Phone number used at purchase"
                                    value={recover.data.phone}
                                    onChange={(e) =>
                                        recover.setData('phone', e.target.value)
                                    }
                                />
                                <input
                                    className="w-full rounded-md border bg-card px-3 py-2.5"
                                    placeholder="Payment reference"
                                    value={recover.data.reference}
                                    onChange={(e) =>
                                        recover.setData(
                                            'reference',
                                            e.target.value,
                                        )
                                    }
                                />
                                <button
                                    type="submit"
                                    className="w-full rounded-md bg-primary py-3 font-medium text-primary-foreground"
                                >
                                    Find my ticket
                                </button>
                            </form>
                        ) : null}
                    </>
                )}

                <footer className="py-8 text-center text-xs text-muted-foreground">
                    <a
                        href={`/p/${tenant.slug}/status`}
                        className="text-primary underline"
                    >
                        Check ticket status
                    </a>
                    <br />
                    {tenant.supportPhone
                        ? `Support: ${tenant.supportPhone} · `
                        : ''}
                    {tenant.footer ?? tenant.name}
                </footer>
            </main>
        </>
    );
}
