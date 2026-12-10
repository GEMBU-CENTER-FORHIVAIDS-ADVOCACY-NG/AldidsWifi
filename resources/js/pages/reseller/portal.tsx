import { Head, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Plan = {
    id: number;
    name: string;
    price: string;
    currency: string;
    data_limit_bytes: number | null;
    duration_minutes: number | null;
};

type Props = {
    reseller: {
        name: string;
        walletBalance: string;
        creditLimit: string;
        discountPct: string;
        status: string;
    };
    plans: Plan[];
    currency: string;
    recentSales: {
        receiptNo: string | null;
        status: string;
        total: string;
        discount: string;
        codes: string[];
        voucherIds: number[];
        at: string | null;
    }[];
    transactions: {
        type: string;
        amount: string;
        balanceAfter: string | null;
        at: string | null;
    }[];
};

export default function ResellerPortal({
    reseller,
    plans,
    currency,
    recentSales,
    transactions,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const flashSale = (
        page.props as { flash?: { sale?: Record<string, unknown> } }
    ).flash?.sale;

    const flash = page.props as {
        flash?: { toast?: { type: string; message: string }; success?: string };
        errors?: { reseller?: string };
    };
    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;
    const statusError =
        flash.flash?.toast?.type === 'error'
            ? statusMessage
            : flash.errors?.reseller;

    const [quantities, setQuantities] = useState<Record<number, number>>({});
    const form = useForm({
        items: [] as { plan_id: number; qty: number }[],
    });

    const items = Object.entries(quantities)
        .filter(([, qty]) => qty > 0)
        .map(([planId, qty]) => ({ plan_id: Number(planId), qty }));

    const subtotal = items.reduce((sum, item) => {
        const plan = plans.find((p) => p.id === item.plan_id);
        return sum + (plan ? Number(plan.price) * item.qty : 0);
    }, 0);
    const discounted = subtotal * (1 - Number(reseller.discountPct) / 100);

    const buy = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({ ...data, items }));
        form.post(`/${slug}/reseller/sell`, {
            onSuccess: () => setQuantities({}),
        });
    };

    const money = (v: string | number) => `${currency} ${Number(v).toFixed(2)}`;

    return (
        <>
            <Head title="My reseller account" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title={`Reseller account — ${reseller.name}`}
                    description="Buy vouchers from your prepaid wallet at your discount rate."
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

                {flashSale ? (
                    <div className="rounded-lg border border-green-500/40 bg-green-500/10 p-4 text-sm">
                        <p className="font-medium">
                            Purchase complete — receipt{' '}
                            {String(flashSale.receiptNo)}
                        </p>
                        <p className="mt-1 font-mono">
                            {(flashSale.voucherCodes as string[])?.join(', ')}
                        </p>
                        {(flashSale.voucherIds as number[])?.length ? (
                            <p className="mt-2 flex flex-wrap gap-3">
                                <a
                                    href={`/${slug}/vouchers/print?ids=${(flashSale.voucherIds as number[]).join(',')}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="underline"
                                >
                                    Print these tickets
                                </a>
                                {typeof flashSale.saleId === 'number' ? (
                                    <a
                                        href={`/${slug}/pos/sales/${flashSale.saleId}/print?format=thermal`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="underline"
                                    >
                                        Print receipt + tickets
                                    </a>
                                ) : null}
                            </p>
                        ) : null}
                    </div>
                ) : null}

                <div className="grid gap-4 md:grid-cols-3">
                    <div className="corner-frame rounded-lg border bg-card p-4">
                        <p className="text-sm text-muted-foreground">
                            Wallet balance
                        </p>
                        <p className="mt-1 text-2xl font-semibold">
                            {money(reseller.walletBalance)}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            Credit limit {money(reseller.creditLimit)} ·
                            Discount {reseller.discountPct}%
                        </p>
                    </div>
                    <div className="corner-frame rounded-lg border bg-card p-4">
                        <p className="text-sm text-muted-foreground">Status</p>
                        <p className="mt-1">
                            <Badge
                                variant={
                                    reseller.status === 'active'
                                        ? 'default'
                                        : 'secondary'
                                }
                            >
                                {reseller.status}
                            </Badge>
                        </p>
                    </div>
                </div>

                <form
                    onSubmit={buy}
                    className="space-y-3 rounded-lg border bg-card p-4"
                >
                    <h2 className="font-medium">Buy vouchers from wallet</h2>
                    {plans.map((plan) => (
                        <div
                            key={plan.id}
                            className="flex items-center justify-between rounded-md border p-3"
                        >
                            <span>
                                {plan.name} — {money(plan.price)}
                            </span>
                            <div className="flex items-center gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setQuantities((current) => ({
                                            ...current,
                                            [plan.id]: Math.max(
                                                0,
                                                (current[plan.id] ?? 0) - 1,
                                            ),
                                        }))
                                    }
                                >
                                    −
                                </Button>
                                <span className="w-8 text-center">
                                    {quantities[plan.id] ?? 0}
                                </span>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setQuantities((current) => ({
                                            ...current,
                                            [plan.id]:
                                                (current[plan.id] ?? 0) + 1,
                                        }))
                                    }
                                >
                                    +
                                </Button>
                            </div>
                        </div>
                    ))}
                    {plans.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No active plans available right now.
                        </p>
                    ) : null}
                    <div className="flex items-center justify-between">
                        <p className="text-sm">
                            Total after {reseller.discountPct}% discount:{' '}
                            <strong>{money(discounted.toFixed(2))}</strong>
                        </p>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                items.length === 0 ||
                                reseller.status !== 'active'
                            }
                        >
                            Buy from wallet
                        </Button>
                    </div>
                </form>

                <div className="grid gap-4 xl:grid-cols-2">
                    <div className="corner-frame rounded-lg border bg-card p-4">
                        <h2 className="mb-3 font-medium">My recent sales</h2>
                        {recentSales.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No sales yet.
                            </p>
                        ) : (
                            <ul className="space-y-2 text-sm">
                                {recentSales.map((sale, i) => (
                                    <li
                                        key={i}
                                        className="border-b pb-2 last:border-0"
                                    >
                                        <span className="font-medium">
                                            {sale.receiptNo ?? '—'}
                                        </span>{' '}
                                        · {money(sale.total)} · {sale.status}
                                        <span className="block font-mono text-xs text-muted-foreground">
                                            {sale.codes.join(', ')}
                                        </span>
                                        {sale.voucherIds.length > 0 ? (
                                            <a
                                                href={`/${slug}/vouchers/print?ids=${sale.voucherIds.join(',')}`}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="text-xs underline"
                                            >
                                                Print ticket
                                            </a>
                                        ) : null}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    <div className="corner-frame rounded-lg border bg-card p-4">
                        <h2 className="mb-3 font-medium">Wallet history</h2>
                        {transactions.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No transactions yet.
                            </p>
                        ) : (
                            <ul className="space-y-2 text-sm">
                                {transactions.map((t, i) => (
                                    <li
                                        key={i}
                                        className="flex justify-between border-b pb-2 last:border-0"
                                    >
                                        <span className="capitalize">
                                            {t.type}
                                            <span className="block text-xs text-muted-foreground">
                                                {t.at
                                                    ? new Date(
                                                          t.at,
                                                      ).toLocaleString()
                                                    : ''}
                                            </span>
                                        </span>
                                        <span>
                                            {money(t.amount)}
                                            {t.balanceAfter ? (
                                                <span className="block text-right text-xs text-muted-foreground">
                                                    bal {money(t.balanceAfter)}
                                                </span>
                                            ) : null}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}
