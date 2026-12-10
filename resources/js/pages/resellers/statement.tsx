import { Head } from '@inertiajs/react';
import { useEffect } from 'react';

type Props = {
    tenantName: string;
    currency: string;
    reseller: {
        name: string;
        phone: string | null;
        discountPct: string;
        commissionPct: string;
        walletBalance: string;
        creditLimit: string;
        status: string;
    };
    transactions: {
        type: string;
        amount: string;
        balanceAfter: string | null;
        reference: string | null;
        notes: string | null;
        at: string | null;
    }[];
    sales: {
        receiptNo: string | null;
        status: string;
        total: string;
        discount: string;
        codes: string[];
        at: string | null;
    }[];
};

export default function ResellerStatement({
    tenantName,
    currency,
    reseller,
    transactions,
    sales,
}: Props) {
    useEffect(() => {
        const timer = setTimeout(() => window.print(), 350);
        return () => clearTimeout(timer);
    }, []);

    const money = (v: string | number) => `${currency} ${Number(v).toFixed(2)}`;

    const section = (title: string, headers: string[], rows: string[][]) => (
        <div className="mb-6">
            <h2 className="mb-2 font-semibold">{title}</h2>
            <table className="w-full border-collapse text-sm">
                <thead>
                    <tr>
                        {headers.map((h) => (
                            <th
                                key={h}
                                className="border border-neutral-400 bg-neutral-100 px-2 py-1.5 text-left"
                            >
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, i) => (
                        <tr key={i}>
                            {row.map((cell, j) => (
                                <td
                                    key={j}
                                    className="border border-neutral-300 px-2 py-1.5"
                                >
                                    {cell}
                                </td>
                            ))}
                        </tr>
                    ))}
                    {rows.length === 0 ? (
                        <tr>
                            <td
                                colSpan={headers.length}
                                className="border border-neutral-300 px-2 py-3 text-center text-neutral-500"
                            >
                                None
                            </td>
                        </tr>
                    ) : null}
                </tbody>
            </table>
        </div>
    );

    return (
        <>
            <Head title={`Statement — ${reseller.name}`} />
            <style>{`
                @media print {
                    .no-print { display: none !important; }
                    @page { size: A4 portrait; margin: 12mm; }
                }
            `}</style>
            <div className="mx-auto max-w-3xl p-4 text-black print:p-0">
                <div className="no-print mb-4 flex items-center justify-between">
                    <h1 className="text-lg font-semibold">
                        Statement — {reseller.name}
                    </h1>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground"
                    >
                        Print
                    </button>
                </div>

                <h1 className="text-xl font-bold">
                    {tenantName} — Reseller Statement
                </h1>
                <p className="mb-4 text-sm text-neutral-600">
                    {reseller.name}
                    {reseller.phone ? ` · ${reseller.phone}` : ''} · Discount{' '}
                    {reseller.discountPct}% · Commission{' '}
                    {reseller.commissionPct}% · Status {reseller.status}
                    <br />
                    Wallet balance: {money(reseller.walletBalance)} · Credit
                    limit: {money(reseller.creditLimit)}
                </p>

                {section(
                    'Wallet transactions',
                    [
                        'Type',
                        'Amount',
                        'Balance after',
                        'Reference',
                        'Notes',
                        'At',
                    ],
                    transactions.map((t) => [
                        t.type,
                        money(t.amount),
                        t.balanceAfter ? money(t.balanceAfter) : '—',
                        t.reference ?? '—',
                        t.notes ?? '—',
                        t.at ? new Date(t.at).toLocaleString() : '—',
                    ]),
                )}

                {section(
                    'Sales',
                    [
                        'Receipt',
                        'Status',
                        'Total',
                        'Discount',
                        'Voucher codes',
                        'At',
                    ],
                    sales.map((s) => [
                        s.receiptNo ?? '—',
                        s.status,
                        money(s.total),
                        money(s.discount),
                        s.codes.join(', ') || '—',
                        s.at ? new Date(s.at).toLocaleString() : '—',
                    ]),
                )}
            </div>
        </>
    );
}
