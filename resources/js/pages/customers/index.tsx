import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

type Customer = {
    id: number;
    name: string | null;
    phone: string | null;
    email: string | null;
    blacklisted: boolean;
    blacklistReason: string | null;
    purchasesCount: number;
    spent: string;
};

type Props = {
    customers: {
        data: Customer[];
        links: { url: string | null; label: string; active: boolean }[];
    };
    currency: string;
    filters?: { q?: string; blacklisted?: string };
};

export default function CustomersIndex({
    customers,
    currency,
    filters,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const [search, setSearch] = useState(filters?.q ?? '');
    const [blacklistedOnly, setBlacklistedOnly] = useState(
        filters?.blacklisted === '1' || filters?.blacklisted === 'true',
    );

    const flash = page.props as {
        flash?: { toast?: { type: string; message: string }; success?: string };
        errors?: Record<string, string>;
    };
    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;
    const validationError =
        flash.errors?.blacklist_reason ??
        flash.errors?.blacklisted ??
        flash.errors?.notes;

    const visit = (nextSearch: string, nextBlacklisted: boolean) => {
        router.get(
            `/${slug}/customers`,
            {
                ...(nextSearch ? { q: nextSearch } : {}),
                ...(nextBlacklisted ? { blacklisted: 1 } : {}),
            },
            { preserveState: true },
        );
    };

    const money = (v: string | number) => `${currency} ${Number(v).toFixed(2)}`;

    const toggleBlacklist = (customer: Customer) => {
        if (customer.blacklisted) {
            router.patch(`/${slug}/customers/${customer.id}`, {
                blacklisted: false,
            });
            return;
        }
        const reason = window.prompt(
            `Blacklist ${customer.name ?? customer.phone ?? 'this customer'}? Reason (shown to staff):`,
        );
        if (reason && reason.trim().length >= 3) {
            router.patch(`/${slug}/customers/${customer.id}`, {
                blacklisted: true,
                blacklist_reason: reason.trim(),
            });
        }
    };

    return (
        <>
            <Head title="Customers" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Customers"
                    description="Every customer created at sale time. Blacklisted phone numbers are blocked at POS and on the portal."
                />

                {statusMessage ? (
                    <div
                        role="status"
                        className="rounded-lg border border-green-500/40 bg-green-500/10 p-4 text-sm text-green-700 dark:text-green-300"
                    >
                        <strong>Success:</strong> {statusMessage}
                    </div>
                ) : null}

                {validationError ? (
                    <div
                        role="alert"
                        className="rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive"
                    >
                        <strong>Failed:</strong> {validationError}
                    </div>
                ) : null}

                <div className="flex flex-wrap gap-2">
                    <Input
                        placeholder="Search name, phone or email…"
                        value={search}
                        className="max-w-xs"
                        onChange={(e) => setSearch(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                visit(search, blacklistedOnly);
                            }
                        }}
                    />
                    <Button
                        variant="outline"
                        onClick={() => visit(search, blacklistedOnly)}
                    >
                        Search
                    </Button>
                    <Button
                        variant={blacklistedOnly ? 'default' : 'outline'}
                        onClick={() => {
                            const next = !blacklistedOnly;
                            setBlacklistedOnly(next);
                            visit(search, next);
                        }}
                    >
                        Blacklisted only
                    </Button>
                </div>

                <div className="corner-frame overflow-x-auto rounded-lg border bg-card">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b bg-muted/50 text-left">
                                <th className="px-3 py-2 font-medium">Name</th>
                                <th className="px-3 py-2 font-medium">Phone</th>
                                <th className="px-3 py-2 font-medium">Email</th>
                                <th className="px-3 py-2 font-medium">
                                    Purchases
                                </th>
                                <th className="px-3 py-2 font-medium">Spent</th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Action
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {customers.data.map((customer) => (
                                <tr
                                    key={customer.id}
                                    className="border-b last:border-0"
                                >
                                    <td className="px-3 py-2 font-medium">
                                        <Link
                                            href={`/${slug}/customers/${customer.id}`}
                                            className="underline"
                                        >
                                            {customer.name ?? '—'}
                                        </Link>
                                    </td>
                                    <td className="px-3 py-2">
                                        {customer.phone ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {customer.email ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {customer.purchasesCount}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {money(customer.spent)}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge
                                            variant={
                                                customer.blacklisted
                                                    ? 'destructive'
                                                    : 'secondary'
                                            }
                                        >
                                            {customer.blacklisted
                                                ? 'Blacklisted'
                                                : 'Active'}
                                        </Badge>
                                        {customer.blacklistReason ? (
                                            <span className="ml-2 text-xs text-muted-foreground">
                                                {customer.blacklistReason}
                                            </span>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                toggleBlacklist(customer)
                                            }
                                        >
                                            {customer.blacklisted
                                                ? 'Un-blacklist'
                                                : 'Blacklist'}
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                            {customers.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No customers yet — they are created
                                        automatically at sale time.
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                </div>

                <div className="flex gap-1">
                    {customers.links.map((link, index) =>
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
