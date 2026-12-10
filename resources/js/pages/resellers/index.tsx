import { Head, router, useForm, usePage } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Reseller = {
    id: number;
    name: string;
    phone: string | null;
    email: string | null;
    hasLogin: boolean;
    discountPct: string;
    commissionPct: string;
    walletBalance: string;
    creditLimit: string;
    status: string;
    transactionsCount: number;
    salesCount: number;
};

type Props = {
    resellers: Reseller[];
    currency: string;
};

export default function ResellersIndex({ resellers, currency }: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;

    const flash = page.props as {
        flash?: { toast?: { type: string; message: string }; success?: string };
        errors?: { reseller?: string; amount?: string };
    };
    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;
    const statusError =
        flash.flash?.toast?.type === 'error'
            ? statusMessage
            : (flash.errors?.reseller ?? flash.errors?.amount);

    const form = useForm({
        name: '',
        phone: '',
        email: '',
        password: '',
        discount_pct: '0',
        commission_pct: '0',
        credit_limit: '0',
        status: 'active',
    });

    const money = (v: string | number) => `${currency} ${Number(v).toFixed(2)}`;

    const promptAmount = (title: string) => {
        const raw = window.prompt(title);
        if (!raw) return null;
        const amount = Number(raw);
        return Number.isFinite(amount) && amount > 0 ? amount : null;
    };

    return (
        <>
            <Head title="Resellers" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Resellers"
                    description="Agents who buy vouchers from a prepaid wallet (with optional credit limit). Reseller logins land on their own wallet portal."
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

                <div className="corner-frame overflow-x-auto rounded-lg border bg-card">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b bg-muted/50 text-left">
                                <th className="px-3 py-2 font-medium">Name</th>
                                <th className="px-3 py-2 font-medium">
                                    Contact
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Discount
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Wallet
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Credit
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">Sales</th>
                                <th className="px-3 py-2 font-medium">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {resellers.map((r) => (
                                <tr
                                    key={r.id}
                                    className="border-b last:border-0"
                                >
                                    <td className="px-3 py-2 font-medium">
                                        {r.name}
                                        {r.hasLogin ? (
                                            <span className="ml-2 text-xs text-muted-foreground">
                                                (login linked)
                                            </span>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2">
                                        {r.phone ?? r.email ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {r.discountPct}%
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {money(r.walletBalance)}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {money(r.creditLimit)}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge
                                            variant={
                                                r.status === 'active'
                                                    ? 'default'
                                                    : 'secondary'
                                            }
                                        >
                                            {r.status}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2">
                                        {r.salesCount}
                                    </td>
                                    <td className="px-3 py-2">
                                        <div className="flex flex-wrap gap-1">
                                            <Button
                                                size="sm"
                                                onClick={() => {
                                                    const amount = promptAmount(
                                                        `Top up ${r.name} — amount (${currency}):`,
                                                    );
                                                    if (amount) {
                                                        router.post(
                                                            `/${slug}/resellers/${r.id}/topup`,
                                                            { amount },
                                                        );
                                                    }
                                                }}
                                            >
                                                Top up
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => {
                                                    const amount = promptAmount(
                                                        `Pay out ${r.name} — amount (${currency}):`,
                                                    );
                                                    if (amount) {
                                                        router.post(
                                                            `/${slug}/resellers/${r.id}/payout`,
                                                            { amount },
                                                        );
                                                    }
                                                }}
                                            >
                                                Payout
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                asChild
                                            >
                                                <a
                                                    href={`/${slug}/resellers/${r.id}/statement`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                >
                                                    Statement
                                                </a>
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                            {resellers.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={8}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No resellers yet.
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                </div>

                <form
                    className="grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(`/${slug}/resellers`, {
                            onSuccess: () => form.reset(),
                        });
                    }}
                >
                    <h2 className="font-medium md:col-span-3">New reseller</h2>
                    <div>
                        <Label>Name</Label>
                        <Input
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div>
                        <Label>Phone</Label>
                        <Input
                            value={form.data.phone}
                            onChange={(e) =>
                                form.setData('phone', e.target.value)
                            }
                        />
                    </div>
                    <div>
                        <Label>Login email (optional)</Label>
                        <Input
                            type="email"
                            value={form.data.email}
                            onChange={(e) =>
                                form.setData('email', e.target.value)
                            }
                        />
                        <InputError message={form.errors.email} />
                    </div>
                    <div>
                        <Label>Login password (if email set)</Label>
                        <Input
                            type="password"
                            value={form.data.password}
                            onChange={(e) =>
                                form.setData('password', e.target.value)
                            }
                        />
                        <InputError message={form.errors.password} />
                    </div>
                    <div>
                        <Label>Discount %</Label>
                        <Input
                            type="number"
                            step="0.01"
                            value={form.data.discount_pct}
                            onChange={(e) =>
                                form.setData('discount_pct', e.target.value)
                            }
                        />
                    </div>
                    <div>
                        <Label>Commission %</Label>
                        <Input
                            type="number"
                            step="0.01"
                            value={form.data.commission_pct}
                            onChange={(e) =>
                                form.setData('commission_pct', e.target.value)
                            }
                        />
                    </div>
                    <div>
                        <Label>Credit limit ({currency})</Label>
                        <Input
                            type="number"
                            step="0.01"
                            value={form.data.credit_limit}
                            onChange={(e) =>
                                form.setData('credit_limit', e.target.value)
                            }
                        />
                    </div>
                    <div className="flex items-end">
                        <Button type="submit" disabled={form.processing}>
                            Create reseller
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}
