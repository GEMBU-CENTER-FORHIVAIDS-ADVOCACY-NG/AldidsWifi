import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Summary = {
    gross: string;
    discounts: string;
    tax: string;
    fees: string;
    net: string;
    count: number;
    average_ticket: string;
};

type Props = {
    summary: Summary;
    byMethod: {
        method: string;
        amount: string;
        fee: string;
        net: string;
        count: number;
    }[];
    byPlan: {
        plan_id: number | null;
        plan_name: string | null;
        qty: number;
        revenue: string;
    }[];
    byCashier: {
        cashier_id: number | null;
        cashier_name: string | null;
        total: string;
        count: number;
    }[];
    voucherInventory: Record<string, number>;
    voided?: Record<string, string | null>[];
    shifts?: Record<string, string | number>[];
    customers?: {
        name: string;
        phone: string;
        purchases: number;
        spent: string;
    }[];
    usage?: {
        code: string;
        plan: string;
        status: string;
        data_used: string;
        time_used: string;
        mac: string;
    }[];
    tax?: {
        period: string;
        count: number;
        gross: string;
        tax: string;
        net_excl_tax: string;
    }[];
    profit?: { item: string; amount: string }[];
    plans: { id: number; name: string }[];
    cashiers?: { id: number; name: string }[];
    resellers?: { id: number; name: string }[];
    presets?: {
        name: string;
        filters: Record<string, string>;
    }[];
    filters?: {
        range?: string;
        from?: string;
        to?: string;
        channel?: string;
        method?: string;
        plan_id?: string | number;
        cashier_id?: string | number;
        reseller_id?: string | number;
        status?: string;
    };
    currency: string;
    canExport: boolean;
    reportEmail?: { enabled: boolean; recipients: string };
    canManageEmailReports?: boolean;
};

export default function ReportsIndex({
    summary,
    byMethod,
    byPlan,
    byCashier,
    voucherInventory,
    voided = [],
    shifts = [],
    customers = [],
    usage = [],
    tax = [],
    profit = [],
    plans,
    cashiers = [],
    resellers = [],
    presets = [],
    filters,
    currency,
    canExport,
    reportEmail,
    canManageEmailReports = false,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const confirm = useConfirm();

    const form = useForm({
        range: filters?.range ?? '7d',
        from: filters?.from ?? '',
        to: filters?.to ?? '',
        channel: filters?.channel ?? '',
        method: filters?.method ?? '',
        plan_id: filters?.plan_id ? String(filters.plan_id) : '',
        cashier_id: filters?.cashier_id ? String(filters.cashier_id) : '',
        reseller_id: filters?.reseller_id ? String(filters.reseller_id) : '',
        status: filters?.status ?? '',
    });

    const [presetName, setPresetName] = useState('');
    const [emailEnabled, setEmailEnabled] = useState(
        reportEmail?.enabled ?? false,
    );
    const [emailRecipients, setEmailRecipients] = useState(
        reportEmail?.recipients ?? '',
    );

    const applyPreset = (name: string) => {
        setPresetName(name);
        const preset = presets.find((p) => p.name === name);
        if (!preset) return;
        const data = {
            range: '7d',
            from: '',
            to: '',
            channel: '',
            method: '',
            plan_id: '',
            cashier_id: '',
            reseller_id: '',
            status: '',
            ...preset.filters,
        };
        form.setData(data);
        router.get(`/${slug}/reports`, data, { preserveState: true });
    };

    const savePreset = () => {
        const name = window.prompt('Preset name (e.g. “POS cash last 30d”):');
        if (!name?.trim()) return;
        router.post(
            `/${slug}/reports/presets`,
            { name: name.trim(), filters: form.data },
            { preserveScroll: true },
        );
    };

    const money = (value: string) => `${currency} ${value}`;

    const queryString = () =>
        new URLSearchParams(
            Object.entries(form.data).filter(([, value]) => value !== '') as [
                string,
                string,
            ][],
        ).toString();

    const exportButtons = (report: string) => (
        <div className="flex gap-1">
            {canExport ? (
                <>
                    <Button size="sm" variant="outline" asChild>
                        <a
                            href={`/${slug}/reports/${report}/export?format=csv&${queryString()}`}
                        >
                            CSV
                        </a>
                    </Button>
                    <Button size="sm" variant="outline" asChild>
                        <a
                            href={`/${slug}/reports/${report}/export?format=pdf&${queryString()}`}
                        >
                            PDF
                        </a>
                    </Button>
                    <Button size="sm" variant="outline" asChild>
                        <a
                            href={`/${slug}/reports/${report}/export?format=xlsx&${queryString()}`}
                        >
                            XLSX
                        </a>
                    </Button>
                </>
            ) : null}
            <Button size="sm" variant="outline" asChild>
                <a
                    href={`/${slug}/reports/${report}/print?${queryString()}`}
                    target="_blank"
                    rel="noreferrer"
                >
                    Print
                </a>
            </Button>
        </div>
    );

    const table = (
        title: string,
        headers: string[],
        rows: string[][],
        report?: string,
    ) => (
        <div className="corner-frame rounded-lg border bg-card p-4">
            <div className="mb-3 flex items-center justify-between gap-2">
                <h2 className="font-medium">{title}</h2>
                {report ? exportButtons(report) : null}
            </div>
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b text-left text-muted-foreground">
                        {headers.map((header) => (
                            <th key={header} className="py-2 pr-4 font-medium">
                                {header}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, index) => (
                        <tr key={index} className="border-b last:border-0">
                            {row.map((cell, cellIndex) => (
                                <td key={cellIndex} className="py-2 pr-4">
                                    {cell}
                                </td>
                            ))}
                        </tr>
                    ))}
                    {rows.length === 0 ? (
                        <tr>
                            <td
                                colSpan={headers.length}
                                className="py-4 text-muted-foreground"
                            >
                                No data for this range.
                            </td>
                        </tr>
                    ) : null}
                </tbody>
            </table>
        </div>
    );

    return (
        <>
            <Head title="Reports" />
            <div className="flex flex-col space-y-6 p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h1 className="text-xl font-semibold">Sales reports</h1>
                    <div className="flex items-center gap-2">
                        <span className="text-sm text-muted-foreground">
                            Sales ledger:
                        </span>
                        {exportButtons('sales')}
                    </div>
                </div>

                <form
                    className="grid gap-3 rounded-lg border bg-card p-4 md:grid-cols-6"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get(`/${slug}/reports`, form.data, {
                            preserveState: true,
                        });
                    }}
                >
                    <div>
                        <Label>Range</Label>
                        <select
                            className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                            value={form.data.range}
                            onChange={(e) =>
                                form.setData('range', e.target.value)
                            }
                        >
                            <option value="today">Today</option>
                            <option value="yesterday">Yesterday</option>
                            <option value="7d">Last 7 days</option>
                            <option value="30d">Last 30 days</option>
                            <option value="month">This month</option>
                            <option value="custom">Custom</option>
                        </select>
                    </div>
                    <div>
                        <Label>From</Label>
                        <Input
                            type="date"
                            value={form.data.from}
                            onChange={(e) =>
                                form.setData('from', e.target.value)
                            }
                        />
                    </div>
                    <div>
                        <Label>To</Label>
                        <Input
                            type="date"
                            value={form.data.to}
                            onChange={(e) => form.setData('to', e.target.value)}
                        />
                    </div>
                    <div>
                        <Label>Channel</Label>
                        <select
                            className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                            value={form.data.channel}
                            onChange={(e) =>
                                form.setData('channel', e.target.value)
                            }
                        >
                            <option value="">All</option>
                            <option value="pos">POS</option>
                            <option value="portal">Portal</option>
                            <option value="reseller">Reseller</option>
                        </select>
                    </div>
                    <div>
                        <Label>Method</Label>
                        <select
                            className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                            value={form.data.method}
                            onChange={(e) =>
                                form.setData('method', e.target.value)
                            }
                        >
                            <option value="">All</option>
                            <option value="cash">Cash</option>
                            <option value="bank_transfer">Bank transfer</option>
                            <option value="pos_terminal">POS terminal</option>
                            <option value="paystack">Paystack</option>
                            <option value="flutterwave">Flutterwave</option>
                        </select>
                    </div>
                    <div>
                        <Label>Plan</Label>
                        <select
                            className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                            value={form.data.plan_id}
                            onChange={(e) =>
                                form.setData('plan_id', e.target.value)
                            }
                        >
                            <option value="">All</option>
                            {plans.map((plan) => (
                                <option key={plan.id} value={plan.id}>
                                    {plan.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <Label>Cashier</Label>
                        <select
                            className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                            value={form.data.cashier_id}
                            onChange={(e) =>
                                form.setData('cashier_id', e.target.value)
                            }
                        >
                            <option value="">All</option>
                            {cashiers.map((cashier) => (
                                <option key={cashier.id} value={cashier.id}>
                                    {cashier.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <Label>Reseller</Label>
                        <select
                            className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                            value={form.data.reseller_id}
                            onChange={(e) =>
                                form.setData('reseller_id', e.target.value)
                            }
                        >
                            <option value="">All</option>
                            {resellers.map((reseller) => (
                                <option key={reseller.id} value={reseller.id}>
                                    {reseller.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <Label>Status</Label>
                        <select
                            className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                            value={form.data.status}
                            onChange={(e) =>
                                form.setData('status', e.target.value)
                            }
                        >
                            <option value="">All</option>
                            <option value="paid">Paid</option>
                            <option value="pending">Pending</option>
                            <option value="partial">Partial</option>
                            <option value="void">Void</option>
                            <option value="refunded">Refunded</option>
                            <option value="failed">Failed</option>
                        </select>
                    </div>
                    <Button type="submit">Apply</Button>
                </form>

                <div className="flex flex-wrap items-end gap-2">
                    <div>
                        <Label>Saved presets</Label>
                        <select
                            className="flex h-9 rounded-md border bg-card px-3 text-sm"
                            value={presetName}
                            onChange={(e) => applyPreset(e.target.value)}
                        >
                            <option value="">Choose a preset…</option>
                            {presets.map((preset) => (
                                <option key={preset.name} value={preset.name}>
                                    {preset.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <Button variant="outline" onClick={savePreset}>
                        Save current filters as preset
                    </Button>
                    {presetName ? (
                        <Button
                            variant="ghost"
                            className="text-destructive"
                            onClick={async () => {
                                if (
                                    !(await confirm({
                                        message: `Delete preset “${presetName}”?`,
                                        confirmLabel: 'Delete preset',
                                        destructive: true,
                                    }))
                                ) {
                                    return;
                                }
                                router.delete(
                                    `/${slug}/reports/presets/${encodeURIComponent(presetName)}`,
                                    { preserveScroll: true },
                                );
                                setPresetName('');
                            }}
                        >
                            Delete preset
                        </Button>
                    ) : null}
                </div>

                {canManageEmailReports ? (
                    <div className="flex flex-wrap items-end gap-2 rounded-lg border bg-card p-4">
                        <label className="flex items-center gap-2 pb-2 text-sm">
                            <input
                                type="checkbox"
                                checked={emailEnabled}
                                onChange={(e) =>
                                    setEmailEnabled(e.target.checked)
                                }
                            />
                            Daily summary email
                        </label>
                        <div className="min-w-64 flex-1">
                            <Label>Recipients (comma-separated)</Label>
                            <Input
                                placeholder="owner@example.com, manager@example.com"
                                value={emailRecipients}
                                onChange={(e) =>
                                    setEmailRecipients(e.target.value)
                                }
                            />
                        </div>
                        <Button
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    `/${slug}/reports/email-settings`,
                                    {
                                        enabled: emailEnabled,
                                        recipients: emailRecipients,
                                    },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Save email settings
                        </Button>
                    </div>
                ) : null}

                <div className="flex items-center justify-between gap-2">
                    <h2 className="font-medium">Sales summary</h2>
                    {exportButtons('summary')}
                </div>
                <div className="grid gap-4 md:grid-cols-4">
                    {[
                        ['Gross', summary.gross],
                        ['Discounts', summary.discounts],
                        ['Gateway fees', summary.fees],
                        ['Net', summary.net],
                    ].map(([label, value]) => (
                        <div
                            key={label}
                            className="corner-frame rounded-lg border bg-card p-4"
                        >
                            <p className="text-sm text-muted-foreground">
                                {label}
                            </p>
                            <p className="mt-1 text-2xl font-semibold">
                                {money(value)}
                            </p>
                        </div>
                    ))}
                </div>
                <p className="text-sm text-muted-foreground">
                    {summary.count} sales · average ticket{' '}
                    {money(summary.average_ticket)} · tax {money(summary.tax)}
                </p>

                {table(
                    'By payment method',
                    ['Method', 'Amount', 'Fees', 'Net', 'Count'],
                    byMethod.map((row) => [
                        row.method.replace('_', ' '),
                        money(row.amount),
                        money(row.fee),
                        money(row.net),
                        String(row.count),
                    ]),
                    'by-method',
                )}
                {table(
                    'By plan',
                    ['Plan', 'Qty', 'Revenue'],
                    byPlan.map((row) => [
                        row.plan_name ?? '—',
                        String(row.qty),
                        money(row.revenue),
                    ]),
                    'by-plan',
                )}
                {table(
                    'By cashier',
                    ['Cashier', 'Sales', 'Total'],
                    byCashier.map((row) => [
                        row.cashier_name ?? 'Online / system',
                        String(row.count),
                        money(row.total),
                    ]),
                    'by-cashier',
                )}
                {table(
                    'Voucher inventory',
                    ['Status', 'Count'],
                    Object.entries(voucherInventory).map(([status, count]) => [
                        status,
                        String(count),
                    ]),
                    'voucher-inventory',
                )}
                {table(
                    'Voided / refunded sales',
                    [
                        'Receipt',
                        'Date',
                        'Status',
                        'Total',
                        'Discount',
                        'Voided by',
                        'Voided at',
                        'Reason',
                    ],
                    voided.map((r) => [
                        String(r.receipt_no ?? '—'),
                        String(r.created_at ?? '—'),
                        String(r.status ?? '—'),
                        money(String(r.total ?? '0')),
                        money(String(r.discount ?? '0')),
                        String(r.voided_by ?? '—'),
                        String(r.voided_at ?? '—'),
                        String(r.reason ?? '—'),
                    ]),
                    'voided',
                )}
                {table(
                    'Shift reconciliation',
                    [
                        'Shift',
                        'Cashier',
                        'Opened',
                        'Closed',
                        'Float',
                        'Expected',
                        'Counted',
                        'Variance',
                        'Paid sales',
                    ],
                    shifts.map((r) => [
                        String(r.shift ?? '—'),
                        String(r.cashier ?? '—'),
                        String(r.opened_at ?? '—'),
                        String(r.closed_at ?? '—'),
                        money(String(r.opening_float ?? '0')),
                        String(r.expected ?? '—'),
                        String(r.counted ?? '—'),
                        String(r.variance ?? '—'),
                        String(r.sales_count ?? 0),
                    ]),
                    'shifts',
                )}
                {table(
                    'Top customers',
                    ['Name', 'Phone', 'Purchases', 'Spent'],
                    customers.map((r) => [
                        r.name,
                        r.phone,
                        String(r.purchases),
                        money(r.spent),
                    ]),
                    'customers',
                )}
                {table(
                    'Usage analytics (top vouchers)',
                    ['Code', 'Plan', 'Status', 'Data used', 'Time used', 'MAC'],
                    usage.map((r) => [
                        r.code,
                        r.plan,
                        r.status,
                        r.data_used,
                        r.time_used,
                        r.mac,
                    ]),
                    'usage',
                )}
                {table(
                    'Tax / VAT by month',
                    ['Period', 'Sales', 'Gross', 'Tax', 'Net excl. tax'],
                    tax.map((r) => [
                        r.period,
                        String(r.count),
                        money(r.gross),
                        money(r.tax),
                        money(r.net_excl_tax),
                    ]),
                    'tax',
                )}
                {table(
                    'Profit',
                    ['Item', 'Amount'],
                    profit.map((r) => [r.item, r.amount]),
                    'profit',
                )}
            </div>
        </>
    );
}
