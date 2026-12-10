import { Head } from '@inertiajs/react';
import { useEffect } from 'react';

type Props = {
    tenantName: string;
    currency: string;
    shift: {
        id: number;
        cashierName: string;
        openedAt: string;
        closedAt: string | null;
        isOpen: boolean;
        openingFloat: string;
        expectedCash: string;
        countedCash: string | null;
        variance: string | null;
    };
    summary: {
        salesCount: number;
        gross: string;
        discounts: string;
        voidsCount: number;
        voidsAmount: string;
    };
    byMethod: { method: string; amount: string; fee: string; count: number }[];
    byPlan: { plan: string; qty: number; revenue: string }[];
    movements: {
        type: string;
        amount: string;
        reason: string | null;
        at: string | null;
    }[];
};

export default function ShiftReport({
    tenantName,
    currency,
    shift,
    summary,
    byMethod,
    byPlan,
    movements,
}: Props) {
    useEffect(() => {
        const timer = setTimeout(() => window.print(), 350);
        return () => clearTimeout(timer);
    }, []);

    const money = (v: string | number) => `${currency} ${Number(v).toFixed(2)}`;
    const variance = shift.variance ? Number(shift.variance) : null;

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
            <Head title="Shift Z-report" />
            <style>{`
                @media print {
                    .no-print { display: none !important; }
                    @page { size: A4 portrait; margin: 12mm; }
                }
            `}</style>
            <div className="mx-auto max-w-3xl p-4 text-black print:p-0">
                <div className="no-print mb-4 flex items-center justify-between">
                    <h1 className="text-lg font-semibold">
                        Z-report — Shift #{shift.id}
                    </h1>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground"
                    >
                        Print
                    </button>
                </div>

                <h1 className="text-xl font-bold">{tenantName} — Z-Report</h1>
                <p className="mb-4 text-sm text-neutral-600">
                    Cashier: {shift.cashierName} · Opened{' '}
                    {new Date(shift.openedAt).toLocaleString()}
                    {shift.closedAt
                        ? ` · Closed ${new Date(shift.closedAt).toLocaleString()}`
                        : ' · Open (preview)'}
                </p>

                {section(
                    'Summary',
                    ['Item', 'Amount'],
                    [
                        ['Opening float', money(shift.openingFloat)],
                        ['Paid sales (count)', String(summary.salesCount)],
                        ['Gross sales', money(summary.gross)],
                        ['Discounts given', money(summary.discounts)],
                        [
                            'Voided sales',
                            `${summary.voidsCount} (${money(summary.voidsAmount)})`,
                        ],
                        ['Expected cash', money(shift.expectedCash)],
                        [
                            'Counted cash',
                            shift.countedCash
                                ? money(shift.countedCash)
                                : '— (shift open)',
                        ],
                        [
                            'Variance (counted − expected)',
                            variance !== null
                                ? `${variance >= 0 ? '+' : ''}${money(variance)}`
                                : '— (shift open)',
                        ],
                    ],
                )}

                {section(
                    'By payment method',
                    ['Method', 'Amount', 'Fees', 'Count'],
                    byMethod.map((r) => [
                        r.method.replace('_', ' '),
                        money(r.amount),
                        money(r.fee),
                        String(r.count),
                    ]),
                )}

                {section(
                    'By plan',
                    ['Plan', 'Qty', 'Revenue'],
                    byPlan.map((r) => [
                        r.plan,
                        String(r.qty),
                        money(r.revenue),
                    ]),
                )}

                {section(
                    'Cash movements',
                    ['Type', 'Amount', 'Reason', 'At'],
                    movements.map((m) => [
                        m.type,
                        money(m.amount),
                        m.reason ?? '—',
                        m.at ? new Date(m.at).toLocaleString() : '—',
                    ]),
                )}
            </div>
        </>
    );
}
