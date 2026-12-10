import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type LogEntry = {
    id: number;
    at: string | null;
    action: string;
    user: string;
    subject: string;
    ip: string | null;
    meta: Record<string, unknown> | null;
};

type Props = {
    logs: {
        data: LogEntry[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    filters: {
        q: string;
        action: string;
        user_id: string;
        from: string;
        to: string;
    };
    actions: string[];
    users: { id: number; name: string }[];
    canExport: boolean;
};

const selectClass = 'h-9 rounded-md border bg-background px-3 text-sm';

function actionGroup(action: string): string {
    if (action.startsWith('sale.') || action.startsWith('payment.'))
        return 'Sales & payments';
    if (action.startsWith('voucher.')) return 'Vouchers';
    if (action.startsWith('router.')) return 'Router';
    if (action.startsWith('shift.')) return 'Shifts';
    if (action.startsWith('customer.')) return 'Customers';
    if (action.startsWith('reseller.')) return 'Resellers';
    if (action.startsWith('print_template.') || action.startsWith('printer.'))
        return 'Printing';
    if (action.startsWith('team.')) return 'Team & access';
    return 'Other';
}

export default function AuditLogIndex({
    logs,
    filters,
    actions,
    users,
    canExport,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const [q, setQ] = useState(filters.q);
    const [action, setAction] = useState(filters.action);
    const [userId, setUserId] = useState(filters.user_id);
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);

    const errors = (page.props as { errors?: Record<string, string> }).errors;
    const dateError = errors?.from ?? errors?.to;

    const visit = (overrides: {
        q?: string;
        action?: string;
        user_id?: string;
        from?: string;
        to?: string;
    }) => {
        const next = {
            q: overrides.q ?? q,
            action: overrides.action ?? action,
            user_id: overrides.user_id ?? userId,
            from: overrides.from ?? from,
            to: overrides.to ?? to,
        };
        router.get(
            `/${slug}/audit-log`,
            Object.fromEntries(
                Object.entries(next).filter(([, v]) => v !== ''),
            ),
            { preserveState: true },
        );
    };

    const exportUrl = `/${slug}/audit-log/export?${new URLSearchParams(
        Object.entries({
            q: filters.q,
            action: filters.action,
            user_id: filters.user_id,
            from: filters.from,
            to: filters.to,
        }).filter(([, v]) => v !== ''),
    ).toString()}`;

    const selectClassLocal = selectClass;

    return (
        <>
            <Head title="Audit log" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Audit log"
                    description="Append-only record of sensitive actions across this tenant — sales, voids, router changes, printing and access. Entries cannot be edited from the app."
                />

                {dateError ? (
                    <div
                        role="alert"
                        className="rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive"
                    >
                        <strong>Failed:</strong> {dateError}
                    </div>
                ) : null}

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        visit({});
                    }}
                    className="grid gap-3 rounded-lg border bg-card p-4 md:grid-cols-5"
                >
                    <div className="space-y-1.5 md:col-span-2">
                        <Label htmlFor="audit_q">Search</Label>
                        <Input
                            id="audit_q"
                            placeholder="Action, subject, user name…"
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="audit_action">Action</Label>
                        <select
                            id="audit_action"
                            className={`${selectClassLocal} w-full`}
                            value={action}
                            onChange={(e) => setAction(e.target.value)}
                        >
                            <option value="">All actions</option>
                            {actions.map((a) => (
                                <option key={a} value={a}>
                                    {a}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="audit_user">User</Label>
                        <select
                            id="audit_user"
                            className={`${selectClassLocal} w-full`}
                            value={userId}
                            onChange={(e) => setUserId(e.target.value)}
                        >
                            <option value="">All users</option>
                            {users.map((u) => (
                                <option key={u.id} value={u.id}>
                                    {u.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="flex items-end gap-2">
                        <Button type="submit">Filter</Button>
                        {canExport ? (
                            <Button variant="outline" asChild>
                                <a
                                    href={exportUrl}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    Export CSV
                                </a>
                            </Button>
                        ) : null}
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="audit_from">From</Label>
                        <Input
                            id="audit_from"
                            type="date"
                            value={from}
                            onChange={(e) => setFrom(e.target.value)}
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="audit_to">To</Label>
                        <Input
                            id="audit_to"
                            type="date"
                            value={to}
                            onChange={(e) => setTo(e.target.value)}
                        />
                    </div>
                </form>

                <p className="text-sm text-muted-foreground">
                    {logs.total} entries
                    {filters.action ||
                    filters.q ||
                    filters.user_id ||
                    filters.from ||
                    filters.to
                        ? ' matching the current filters'
                        : ''}
                </p>

                <div className="corner-frame overflow-x-auto rounded-lg border bg-card">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b bg-muted/50 text-left">
                                <th className="px-3 py-2 font-medium">When</th>
                                <th className="px-3 py-2 font-medium">
                                    Action
                                </th>
                                <th className="px-3 py-2 font-medium">User</th>
                                <th className="px-3 py-2 font-medium">
                                    Subject
                                </th>
                                <th className="px-3 py-2 font-medium">IP</th>
                                <th className="px-3 py-2 font-medium">
                                    Details
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {logs.data.map((log) => (
                                <tr
                                    key={log.id}
                                    className="border-b align-top last:border-0"
                                >
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {log.at
                                            ? new Date(log.at).toLocaleString()
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <span className="flex flex-wrap items-center gap-1.5">
                                            <span className="font-mono text-xs">
                                                {log.action}
                                            </span>
                                            <Badge variant="secondary">
                                                {actionGroup(log.action)}
                                            </Badge>
                                        </span>
                                    </td>
                                    <td className="px-3 py-2">{log.user}</td>
                                    <td className="px-3 py-2">{log.subject}</td>
                                    <td className="px-3 py-2 font-mono text-xs">
                                        {log.ip ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <details>
                                            <summary className="cursor-pointer text-primary underline">
                                                View
                                            </summary>
                                            <pre className="mt-1 max-w-md overflow-auto rounded bg-muted p-2 text-xs">
                                                {log.meta
                                                    ? JSON.stringify(
                                                          log.meta,
                                                          null,
                                                          2,
                                                      )
                                                    : '—'}
                                            </pre>
                                        </details>
                                    </td>
                                </tr>
                            ))}
                            {logs.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No audit entries match these filters.
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                </div>

                <div className="flex gap-1">
                    {logs.links.map((link, index) =>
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
