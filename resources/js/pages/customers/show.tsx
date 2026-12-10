import { Head, Link, usePage } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';

type Props = {
    customer: {
        id: number;
        name: string | null;
        phone: string | null;
        email: string | null;
        notes: string | null;
        blacklisted: boolean;
        blacklistReason: string | null;
    };
    sales: {
        receiptNo: string | null;
        channel: string;
        status: string;
        total: string;
        at: string | null;
        items: { plan: string | null; code: string | null; qty: number }[];
    }[];
    currency: string;
};

export default function CustomerShow({ customer, sales, currency }: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;

    return (
        <>
            <Head title={customer.name ?? 'Customer'} />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title={customer.name ?? 'Customer'}
                    description={[
                        customer.phone,
                        customer.email,
                        customer.blacklisted
                            ? `Blacklisted${customer.blacklistReason ? `: ${customer.blacklistReason}` : ''}`
                            : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                />

                <div className="flex items-center gap-2">
                    <Badge
                        variant={
                            customer.blacklisted ? 'destructive' : 'secondary'
                        }
                    >
                        {customer.blacklisted ? 'Blacklisted' : 'Active'}
                    </Badge>
                    <Link
                        href={`/${slug}/customers`}
                        className="text-sm text-primary underline"
                    >
                        Back to customers
                    </Link>
                </div>

                {customer.notes ? (
                    <p className="rounded-lg border bg-card p-4 text-sm">
                        {customer.notes}
                    </p>
                ) : null}

                <div className="corner-frame overflow-x-auto rounded-lg border bg-card">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b bg-muted/50 text-left">
                                <th className="px-3 py-2 font-medium">
                                    Receipt
                                </th>
                                <th className="px-3 py-2 font-medium">Date</th>
                                <th className="px-3 py-2 font-medium">
                                    Channel
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">Total</th>
                                <th className="px-3 py-2 font-medium">Items</th>
                            </tr>
                        </thead>
                        <tbody>
                            {sales.map((sale, i) => (
                                <tr key={i} className="border-b last:border-0">
                                    <td className="px-3 py-2">
                                        {sale.receiptNo ?? '—'}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {sale.at
                                            ? new Date(sale.at).toLocaleString()
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2 capitalize">
                                        {sale.channel}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge variant="secondary">
                                            {sale.status}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {currency} {sale.total}
                                    </td>
                                    <td className="px-3 py-2">
                                        {sale.items
                                            .map(
                                                (item) =>
                                                    `${item.plan ?? '—'} ×${item.qty}${item.code ? ` (${item.code})` : ''}`,
                                            )
                                            .join(', ')}
                                    </td>
                                </tr>
                            ))}
                            {sales.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No purchases yet.
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                </div>
            </div>
        </>
    );
}
