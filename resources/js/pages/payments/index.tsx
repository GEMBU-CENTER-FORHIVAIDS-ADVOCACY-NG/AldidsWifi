import { Head, router, useForm, usePage } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type PaymentRow = {
    id: number;
    date: string | null;
    receiptNo: string | null;
    channel: string | null;
    saleId: number;
    saleStatus: string | null;
    status: string;
    method: string;
    amount: string;
    fee: string;
    reference: string | null;
    gatewayRef: string | null;
    plans: string;
    voucherCodes: string[];
    voucherIds: number[];
    canReverify: boolean;
    canMarkPaid: boolean;
};

type Props = {
    payments: {
        data: PaymentRow[];
        links: { url: string | null; label: string; active: boolean }[];
    };
    summary: {
        gross: string;
        discounts: string;
        tax: string;
        fees: string;
        net: string;
        count: number;
        average_ticket: string;
    };
    currency: string;
    filters?: Record<string, string>;
    canManageGateway: boolean;
    canPrint: boolean;
};

export default function PaymentsIndex({
    payments,
    summary,
    currency,
    canManageGateway,
    canPrint,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;

    const flash = page.props as {
        flash?: {
            success?: string;
            toast?: { type: string; message: string };
        };
        errors?: { payment?: string };
    };
    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;
    const statusError =
        flash.flash?.toast?.type === 'error'
            ? statusMessage
            : flash.errors?.payment;

    const form = useForm({
        q: '',
        range: '30d',
        from: '',
        to: '',
        channel: '',
        method: '',
        status: '',
    });

    const money = (value: string | number) =>
        `${currency} ${Number(value).toFixed(2)}`;

    const markPaid = (row: PaymentRow) => {
        const reason = window.prompt(
            'Reason for manually marking this sale as paid (recorded in the audit log):',
        );
        if (!reason || reason.trim().length < 3) {
            return;
        }
        router.post(`/${slug}/payments/${row.saleId}/mark-paid`, {
            reason: reason.trim(),
        });
    };

    const select = (
        label: string,
        name: 'channel' | 'method' | 'status' | 'range',
        options: [string, string][],
    ) => (
        <div>
            <Label>{label}</Label>
            <select
                className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                value={form.data[name]}
                onChange={(e) => form.setData(name, e.target.value)}
            >
                {options.map(([value, text]) => (
                    <option key={value} value={value}>
                        {text}
                    </option>
                ))}
            </select>
        </div>
    );

    return (
        <>
            <Head title="Payments" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Payments"
                    description="Every sale payment — online gateways and offline methods — with re-verification and manual mark-paid tools."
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

                <form
                    className="grid gap-3 rounded-lg border bg-card p-4 md:grid-cols-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get(`/${slug}/payments`, form.data, {
                            preserveState: true,
                        });
                    }}
                >
                    <div>
                        <Label>Search</Label>
                        <Input
                            value={form.data.q}
                            onChange={(e) => form.setData('q', e.target.value)}
                            placeholder="Reference, receipt, voucher code"
                        />
                    </div>
                    {select('Range', 'range', [
                        ['today', 'Today'],
                        ['7d', 'Last 7 days'],
                        ['30d', 'Last 30 days'],
                        ['custom', 'Custom'],
                    ])}
                    {select('Channel', 'channel', [
                        ['', 'All'],
                        ['portal', 'Portal (online)'],
                        ['pos', 'POS'],
                        ['reseller', 'Reseller'],
                    ])}
                    {select('Method', 'method', [
                        ['', 'All'],
                        ['paystack', 'Paystack'],
                        ['flutterwave', 'Flutterwave'],
                        ['cash', 'Cash'],
                        ['bank_transfer', 'Bank transfer'],
                        ['pos_terminal', 'POS terminal'],
                        ['other', 'Other'],
                    ])}
                    {select('Status', 'status', [
                        ['', 'All'],
                        ['pending', 'Pending'],
                        ['pending_confirmation', 'Pending confirmation'],
                        ['confirmed', 'Confirmed'],
                        ['failed', 'Failed'],
                        ['reversed', 'Reversed'],
                    ])}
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
                    <div className="flex items-end">
                        <Button type="submit">Apply</Button>
                    </div>
                </form>

                <div className="grid gap-4 md:grid-cols-4">
                    {[
                        ['Gross (paid sales)', summary.gross],
                        ['Gateway fees', summary.fees],
                        ['Net', summary.net],
                        ['Sales count', String(summary.count)],
                    ].map(([label, value]) => (
                        <div
                            key={label}
                            className="corner-frame rounded-lg border bg-card p-4"
                        >
                            <p className="text-sm text-muted-foreground">
                                {label}
                            </p>
                            <p className="mt-1 text-2xl font-semibold">
                                {label === 'Sales count' ? value : money(value)}
                            </p>
                        </div>
                    ))}
                </div>

                <div className="corner-frame overflow-x-auto rounded-lg border bg-card">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b bg-muted/50 text-left">
                                <th className="px-3 py-2 font-medium">Date</th>
                                <th className="px-3 py-2 font-medium">
                                    Receipt
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Channel
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Plan / Voucher
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Method
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Amount
                                </th>
                                <th className="px-3 py-2 font-medium">Fee</th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Reference
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {payments.data.map((row) => (
                                <tr
                                    key={row.id}
                                    className="border-b last:border-0"
                                >
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {row.date
                                            ? new Date(
                                                  row.date,
                                              ).toLocaleString()
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {row.receiptNo ?? '—'}
                                    </td>
                                    <td className="px-3 py-2 capitalize">
                                        {row.channel ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {row.plans}
                                        {row.voucherCodes.length > 0 ? (
                                            <span className="block font-mono text-xs text-muted-foreground">
                                                {row.voucherCodes.join(', ')}
                                            </span>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2 capitalize">
                                        {row.method.replace('_', ' ')}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {money(row.amount)}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {money(row.fee)}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge variant="secondary">
                                            {row.status}
                                        </Badge>
                                        {row.saleStatus &&
                                        row.saleStatus !== 'paid' ? (
                                            <span className="ml-1 text-xs text-muted-foreground">
                                                ({row.saleStatus})
                                            </span>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2 font-mono text-xs">
                                        {row.reference ?? row.gatewayRef ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <div className="flex gap-1">
                                            {canManageGateway &&
                                            row.canReverify ? (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        router.post(
                                                            `/${slug}/payments/${row.id}/reverify`,
                                                        )
                                                    }
                                                >
                                                    Re-verify
                                                </Button>
                                            ) : null}
                                            {canManageGateway &&
                                            row.canMarkPaid ? (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        markPaid(row)
                                                    }
                                                >
                                                    Mark paid
                                                </Button>
                                            ) : null}
                                            {canPrint &&
                                            row.voucherIds.length > 0 ? (
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    asChild
                                                >
                                                    <a
                                                        href={`/${slug}/vouchers/print?ids=${row.voucherIds.join(',')}`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                    >
                                                        Print ticket
                                                    </a>
                                                </Button>
                                            ) : null}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                            {payments.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={10}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No payments match these filters.
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                </div>

                <div className="flex gap-1">
                    {payments.links.map((link, index) =>
                        link.url ? (
                            <Button
                                key={index}
                                size="sm"
                                variant={link.active ? 'default' : 'outline'}
                                asChild
                            >
                                <a
                                    href={link.url}
                                    dangerouslySetInnerHTML={{
                                        __html: link.label,
                                    }}
                                />
                            </Button>
                        ) : null,
                    )}
                </div>
            </div>
        </>
    );
}
