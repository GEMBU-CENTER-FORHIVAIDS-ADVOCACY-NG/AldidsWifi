import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Plan = { id: number; name: string; price: string; currency: string };

type Props = {
    plans: Plan[];
    currency: string;
    taxPct: number;
    enabledMethods: string[];
    openShift: { id: number; openingFloat: string; openedAt: string } | null;
    pendingTransfers: {
        id: number;
        amount: string;
        bankName: string | null;
        depositorName: string | null;
        saleReceipt: string | null;
        hasProof?: boolean;
    }[];
    recentShifts?: {
        id: number;
        closedAt: string | null;
        variance: string | null;
    }[];
    canCreateSales: boolean;
    canDiscount: boolean;
    canVoid: boolean;
    requireShift: boolean;
    autoPrint?: string;
    escposEnabled?: boolean;
};

export default function PosIndex({
    plans,
    currency,
    taxPct,
    enabledMethods,
    openShift,
    pendingTransfers,
    recentShifts = [],
    canCreateSales,
    canDiscount,
    requireShift,
    autoPrint = 'none',
    escposEnabled = false,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const flashSale = (
        page.props as { flash?: { sale?: Record<string, unknown> } }
    ).flash?.sale;

    const saleId =
        typeof flashSale?.saleId === 'number' ? flashSale.saleId : null;
    const saleVoucherIds = Array.isArray(flashSale?.voucherIds)
        ? (flashSale.voucherIds as number[])
        : [];
    const flashChangeDue =
        typeof flashSale?.changeDue === 'string' ? flashSale.changeDue : '0.00';
    const comboPrintUrl = saleId
        ? `/${slug}/pos/sales/${saleId}/print?format=thermal&change_due=${flashChangeDue}`
        : null;
    const receiptPrintUrl = comboPrintUrl
        ? `${comboPrintUrl}&include_vouchers=0`
        : null;
    const ticketsPrintUrl =
        saleVoucherIds.length > 0
            ? `/${slug}/vouchers/print?ids=${saleVoucherIds.join(',')}`
            : null;

    const autoPrintedFor = useRef<string | null>(null);
    useEffect(() => {
        if (!saleId || autoPrint === 'none') return;
        const key = `${saleId}-${autoPrint}`;
        if (autoPrintedFor.current === key) return;
        autoPrintedFor.current = key;
        const url =
            autoPrint === 'combo'
                ? comboPrintUrl
                : autoPrint === 'receipt'
                  ? receiptPrintUrl
                  : ticketsPrintUrl;
        if (url) window.open(url, '_blank');
    }, [saleId, autoPrint, comboPrintUrl, receiptPrintUrl, ticketsPrintUrl]);

    const [quantities, setQuantities] = useState<Record<number, number>>({});
    const [method, setMethod] = useState(enabledMethods[0] ?? 'cash');
    const [secondMethod, setSecondMethod] = useState('');
    const [secondAmount, setSecondAmount] = useState('');
    const [lastSaleHint, setLastSaleHint] = useState<string | null>(null);

    const items = useMemo(
        () =>
            Object.entries(quantities)
                .filter(([, qty]) => qty > 0)
                .map(([planId, qty]) => ({ plan_id: Number(planId), qty })),
        [quantities],
    );

    const subtotal = items.reduce((sum, item) => {
        const plan = plans.find((p) => p.id === item.plan_id);
        return sum + (plan ? Number(plan.price) * item.qty : 0);
    }, 0);

    const lookupCustomer = async (phone: string) => {
        if (phone.trim().length < 7) {
            return;
        }
        try {
            const res = await fetch(
                `/${slug}/pos/customers/lookup?phone=${encodeURIComponent(phone.trim())}`,
                { headers: { Accept: 'application/json' } },
            );
            if (!res.ok) return;
            const data = (await res.json()) as {
                found: boolean;
                blacklisted?: boolean;
                blacklistReason?: string | null;
                name?: string | null;
                planId?: number | null;
                planName?: string | null;
                qty?: number;
            };
            if (data.blacklisted) {
                setLastSaleHint(
                    `This customer is blacklisted${data.blacklistReason ? ` (${data.blacklistReason})` : ''} — the sale will be blocked. Ask a manager to review Customers.`,
                );
                return;
            }
            if (data.found && data.planId) {
                if (data.name) {
                    form.setData('customer_name', data.name);
                }
                setQuantities({ [data.planId]: data.qty ?? 1 });
                setLastSaleHint(
                    `Last purchase: ${data.planName ?? 'plan'} ×${data.qty ?? 1} — quantity pre-filled, adjust if needed.`,
                );
            }
        } catch {
            // Lookup is a convenience only; ignore failures.
        }
    };

    const form = useForm({
        items: [] as { plan_id: number; qty: number }[],
        payments: [] as {
            method: string;
            amount: number;
            tendered?: number;
            bank_name?: string;
            depositor_name?: string;
        }[],
        discount: 0,
        discount_reason: '',
        customer_name: '',
        customer_phone: '',
        shift_id: openShift?.id ?? '',
        proof_file: null as File | null,
        bank_name: '',
        depositor_name: '',
    });

    const shiftForm = useForm({ opening_float: '0' });
    const closeForm = useForm({ counted_cash: '', notes: '' });

    const submitSale = (e: React.FormEvent) => {
        e.preventDefault();
        const taxable = Math.max(0, subtotal - Number(form.data.discount || 0));
        const tax = Math.round(taxable * taxPct) / 100;
        const total = Math.round((taxable + tax) * 100) / 100;

        const payments: typeof form.data.payments = [];
        if (secondMethod && secondAmount) {
            const second = Number(secondAmount);
            payments.push({
                method,
                amount: Math.round((total - second) * 100) / 100,
                ...(method === 'cash' ? { tendered: total - second } : {}),
                bank_name: form.data.bank_name || undefined,
                depositor_name: form.data.depositor_name || undefined,
            });
            payments.push({ method: secondMethod, amount: second });
        } else {
            const tenderedValue = (
                document.getElementById('tendered') as HTMLInputElement | null
            )?.value;
            payments.push({
                method,
                amount: total,
                tendered:
                    method === 'cash' && tenderedValue
                        ? Number(tenderedValue)
                        : undefined,
                bank_name: form.data.bank_name || undefined,
                depositor_name: form.data.depositor_name || undefined,
            });
        }

        form.transform((data) => ({ ...data, items, payments }));
        form.post(`/${slug}/pos/sales`, {
            onSuccess: () => setQuantities({}),
        });
    };

    return (
        <>
            <Head title="POS" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Point of Sale"
                    description="Sell tickets for cash, bank transfer or card terminal. Works fully offline."
                />

                {(page.props as { errors?: { escpos?: string } }).errors
                    ?.escpos ? (
                    <div
                        role="alert"
                        className="rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive"
                    >
                        <strong>Thermal print failed:</strong>{' '}
                        {
                            (page.props as { errors?: { escpos?: string } })
                                .errors?.escpos
                        }
                    </div>
                ) : null}

                {flashSale ? (
                    <div className="rounded-lg border border-green-500/40 bg-green-500/10 p-4 text-sm">
                        <p className="font-medium">
                            Sale complete — receipt{' '}
                            {String(flashSale.receiptNo)}
                        </p>
                        <p>
                            Total {currency} {String(flashSale.total)} · Change
                            due {currency} {String(flashSale.changeDue)}
                        </p>
                        <p className="mt-1 font-mono">
                            {(flashSale.voucherCodes as string[])?.join(', ')}
                        </p>
                        {comboPrintUrl ? (
                            <div className="mt-2 flex flex-wrap gap-2">
                                <Button size="sm" asChild>
                                    <a
                                        href={comboPrintUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Print receipt + tickets
                                    </a>
                                </Button>
                                {receiptPrintUrl ? (
                                    <Button size="sm" variant="outline" asChild>
                                        <a
                                            href={receiptPrintUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            Receipt only
                                        </a>
                                    </Button>
                                ) : null}
                                {ticketsPrintUrl ? (
                                    <Button size="sm" variant="outline" asChild>
                                        <a
                                            href={ticketsPrintUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            Tickets only
                                        </a>
                                    </Button>
                                ) : null}
                                {escposEnabled ? (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            router.post(
                                                `/${slug}/pos/sales/${saleId}/escpos-print`,
                                                { change_due: flashChangeDue },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Thermal print
                                    </Button>
                                ) : null}
                            </div>
                        ) : null}
                    </div>
                ) : null}

                <div className="grid gap-4 rounded-lg border bg-card p-4">
                    <h2 className="font-medium">Cashier shift</h2>
                    {openShift ? (
                        <form
                            className="flex flex-wrap items-end gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                closeForm.post(
                                    `/${slug}/pos/shifts/${openShift.id}/close`,
                                    { onSuccess: () => closeForm.reset() },
                                );
                            }}
                        >
                            <p className="w-full text-sm text-muted-foreground">
                                Shift open since{' '}
                                {new Date(openShift.openedAt).toLocaleString()}{' '}
                                · float {currency} {openShift.openingFloat}
                            </p>
                            <div>
                                <Label>Counted cash</Label>
                                <Input
                                    type="number"
                                    step="0.01"
                                    value={closeForm.data.counted_cash}
                                    onChange={(e) =>
                                        closeForm.setData(
                                            'counted_cash',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={closeForm.errors.counted_cash}
                                />
                            </div>
                            <Button type="submit">
                                Close shift (Z-report)
                            </Button>
                            <Button variant="outline" asChild>
                                <a
                                    href={`/${slug}/pos/shifts/${openShift.id}/report`}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    Z-report preview
                                </a>
                            </Button>
                        </form>
                    ) : (
                        <form
                            className="flex flex-wrap items-end gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                shiftForm.post(`/${slug}/pos/shifts/open`);
                            }}
                        >
                            <div>
                                <Label>Opening float ({currency})</Label>
                                <Input
                                    type="number"
                                    step="0.01"
                                    value={shiftForm.data.opening_float}
                                    onChange={(e) =>
                                        shiftForm.setData(
                                            'opening_float',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <Button type="submit">Open shift</Button>
                            {requireShift ? (
                                <span className="text-sm text-muted-foreground">
                                    Required before selling.
                                </span>
                            ) : null}
                        </form>
                    )}
                </div>

                {recentShifts.length > 0 ? (
                    <div className="space-y-2 rounded-lg border bg-card p-4">
                        <h2 className="font-medium">Recent closed shifts</h2>
                        {recentShifts.map((s) => (
                            <div
                                key={s.id}
                                className="flex items-center justify-between text-sm"
                            >
                                <span>
                                    Closed{' '}
                                    {s.closedAt
                                        ? new Date(s.closedAt).toLocaleString()
                                        : ''}
                                    {s.variance
                                        ? ` · variance ${currency} ${s.variance}`
                                        : ''}
                                </span>
                                <Button variant="outline" size="sm" asChild>
                                    <a
                                        href={`/${slug}/pos/shifts/${s.id}/report`}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Z-report
                                    </a>
                                </Button>
                            </div>
                        ))}
                    </div>
                ) : null}

                {canCreateSales ? (
                    <form
                        onSubmit={submitSale}
                        className="grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-2"
                    >
                        <div className="space-y-2 md:col-span-2">
                            {plans.map((plan) => (
                                <div
                                    key={plan.id}
                                    className="flex items-center justify-between rounded-md border p-3"
                                >
                                    <span>
                                        {plan.name} — {currency} {plan.price}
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
                                                        (current[plan.id] ??
                                                            0) - 1,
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
                                                        (current[plan.id] ??
                                                            0) + 1,
                                                }))
                                            }
                                        >
                                            +
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div>
                            <Label>Payment method</Label>
                            <select
                                className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                                value={method}
                                onChange={(e) => setMethod(e.target.value)}
                            >
                                {enabledMethods.map((m) => (
                                    <option key={m} value={m}>
                                        {m.replace('_', ' ')}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label>Second method (split, optional)</Label>
                            <select
                                className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                                value={secondMethod}
                                onChange={(e) =>
                                    setSecondMethod(e.target.value)
                                }
                            >
                                <option value="">None</option>
                                {enabledMethods.map((m) => (
                                    <option key={m} value={m}>
                                        {m.replace('_', ' ')}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {secondMethod ? (
                            <div>
                                <Label>Second amount</Label>
                                <Input
                                    type="number"
                                    step="0.01"
                                    value={secondAmount}
                                    onChange={(e) =>
                                        setSecondAmount(e.target.value)
                                    }
                                />
                            </div>
                        ) : null}
                        {method === 'cash' && !secondMethod ? (
                            <div>
                                <Label>Amount tendered (change due)</Label>
                                <Input
                                    id="tendered"
                                    type="number"
                                    step="0.01"
                                />
                            </div>
                        ) : null}
                        {method === 'bank_transfer' ? (
                            <>
                                <div>
                                    <Label>Bank name</Label>
                                    <Input
                                        value={form.data.bank_name}
                                        onChange={(e) =>
                                            form.setData(
                                                'bank_name',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Label>Proof screenshot (optional)</Label>
                                    <Input
                                        type="file"
                                        accept="image/*"
                                        onChange={(e) =>
                                            form.setData(
                                                'proof_file',
                                                e.target.files?.[0] ?? null,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={form.errors.proof_file}
                                    />
                                </div>
                                <div>
                                    <Label>Depositor / sender name</Label>
                                    <Input
                                        value={form.data.depositor_name}
                                        onChange={(e) =>
                                            form.setData(
                                                'depositor_name',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </>
                        ) : null}
                        <div>
                            <Label>Customer phone</Label>
                            <Input
                                value={form.data.customer_phone}
                                onChange={(e) =>
                                    form.setData(
                                        'customer_phone',
                                        e.target.value,
                                    )
                                }
                                onBlur={(e) => lookupCustomer(e.target.value)}
                            />
                        </div>
                        <div>
                            <Label>Customer name</Label>
                            <Input
                                value={form.data.customer_name}
                                onChange={(e) =>
                                    form.setData(
                                        'customer_name',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        {lastSaleHint ? (
                            <p className="text-sm text-muted-foreground md:col-span-2">
                                {lastSaleHint}
                            </p>
                        ) : null}
                        {canDiscount ? (
                            <div>
                                <Label>Discount ({currency})</Label>
                                <Input
                                    type="number"
                                    step="0.01"
                                    value={form.data.discount}
                                    onChange={(e) =>
                                        form.setData(
                                            'discount',
                                            Number(e.target.value),
                                        )
                                    }
                                />
                            </div>
                        ) : null}

                        <div className="flex items-center justify-between md:col-span-2">
                            <p className="font-medium">
                                Subtotal {currency} {subtotal.toFixed(2)}
                                {taxPct > 0 ? ` · incl. tax ${taxPct}%` : ''}
                            </p>
                            <Button
                                type="submit"
                                disabled={form.processing || items.length === 0}
                            >
                                Complete sale
                            </Button>
                        </div>
                        <InputError message={form.errors.payments} />
                    </form>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        Your role cannot create POS sales.
                    </p>
                )}

                {pendingTransfers.length > 0 ? (
                    <div className="space-y-2 rounded-lg border bg-card p-4">
                        <h2 className="font-medium">Pending transfers</h2>
                        {pendingTransfers.map((payment) => (
                            <div
                                key={payment.id}
                                className="flex flex-wrap items-center justify-between gap-2 rounded-md border p-3 text-sm"
                            >
                                <span>
                                    {payment.saleReceipt} · {currency}{' '}
                                    {payment.amount} ·{' '}
                                    {payment.depositorName ?? '—'} (
                                    {payment.bankName ?? '—'})
                                </span>
                                <span className="flex gap-2">
                                    <Button
                                        size="sm"
                                        onClick={() =>
                                            router.post(
                                                `/${slug}/pos/payments/${payment.id}/confirm`,
                                            )
                                        }
                                    >
                                        Confirm
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            router.post(
                                                `/${slug}/pos/payments/${payment.id}/reject`,
                                            )
                                        }
                                    >
                                        Reject
                                    </Button>
                                    {payment.hasProof ? (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            asChild
                                        >
                                            <a
                                                href={`/${slug}/pos/proofs/${payment.id}`}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                View proof
                                            </a>
                                        </Button>
                                    ) : null}
                                </span>
                            </div>
                        ))}
                    </div>
                ) : null}
            </div>
        </>
    );
}
