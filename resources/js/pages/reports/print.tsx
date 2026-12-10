import { Head } from '@inertiajs/react';
import { useEffect } from 'react';

type Props = {
    title: string;
    subtitle: string;
    headers: string[];
    rows: string[][];
    currency?: string;
    generatedAt: string;
};

export default function ReportPrint({
    title,
    subtitle,
    headers,
    rows,
    generatedAt,
}: Props) {
    useEffect(() => {
        const timer = setTimeout(() => window.print(), 350);
        return () => clearTimeout(timer);
    }, []);

    return (
        <>
            <Head title={title} />
            <style>{`
                @media print {
                    .no-print { display: none !important; }
                    @page { size: A4 landscape; margin: 12mm; }
                }
            `}</style>
            <div className="mx-auto max-w-6xl p-4 text-black print:p-0">
                <div className="no-print mb-4 flex items-center justify-between">
                    <h1 className="text-lg font-semibold">{title}</h1>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground"
                    >
                        Print
                    </button>
                </div>
                <h1 className="text-xl font-bold">{title}</h1>
                <p className="mb-4 text-sm text-neutral-600">{subtitle}</p>
                <table className="w-full border-collapse text-sm">
                    <thead>
                        <tr>
                            {headers.map((header) => (
                                <th
                                    key={header}
                                    className="border border-neutral-400 bg-neutral-100 px-2 py-1.5 text-left"
                                >
                                    {header}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row, rowIndex) => (
                            <tr key={rowIndex}>
                                {row.map((cell, cellIndex) => (
                                    <td
                                        key={cellIndex}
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
                                    No data for this report.
                                </td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
                <p className="mt-4 text-xs text-neutral-500">
                    Generated {generatedAt} · AldidsWifi
                </p>
            </div>
        </>
    );
}
