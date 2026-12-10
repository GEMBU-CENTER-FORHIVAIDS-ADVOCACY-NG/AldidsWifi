import { Head, Link, router as inertiaRouter, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Run = {
    id: number;
    type: string;
    dryRun: boolean;
    result: string | null;
    user: string;
    createdAt: string | null;
    diff: Record<string, unknown> | null;
};

type Props = {
    runs: {
        data: Run[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    type: string;
    router: { host: string; identity: string | null };
};

const TYPE_VARIANTS: Record<string, 'default' | 'secondary' | 'destructive'> = {
    scan: 'secondary',
    apply: 'default',
    repair: 'default',
    rollback: 'destructive',
    sync: 'secondary',
};

export default function RouterRuns({ runs, type, router }: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const [typeFilter, setTypeFilter] = useState(type);

    return (
        <>
            <Head title="Config-run history" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Config-run history"
                    description={`Every scan, apply, repair and rollback recorded for ${router.identity ?? router.host}.`}
                />

                <div className="flex flex-wrap items-end gap-2">
                    <Link
                        href={`/${slug}/router`}
                        className="text-sm text-primary underline"
                    >
                        Back to router
                    </Link>
                    <div className="ml-auto flex items-end gap-2">
                        <select
                            aria-label="Run type"
                            className="h-9 rounded-md border bg-background px-3 text-sm"
                            value={typeFilter}
                            onChange={(e) => {
                                setTypeFilter(e.target.value);
                                inertiaRouter.get(
                                    `/${slug}/router/runs`,
                                    e.target.value
                                        ? { type: e.target.value }
                                        : {},
                                    { preserveState: true },
                                );
                            }}
                        >
                            <option value="">All run types</option>
                            <option value="scan">Scan</option>
                            <option value="apply">Apply</option>
                            <option value="repair">Repair</option>
                            <option value="rollback">Rollback</option>
                            <option value="sync">Sync</option>
                        </select>
                    </div>
                </div>

                <p className="text-sm text-muted-foreground">
                    {runs.total} run(s)
                </p>

                <div className="corner-frame overflow-x-auto rounded-lg border bg-card">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b bg-muted/50 text-left">
                                <th className="px-3 py-2 font-medium">When</th>
                                <th className="px-3 py-2 font-medium">Type</th>
                                <th className="px-3 py-2 font-medium">User</th>
                                <th className="px-3 py-2 font-medium">
                                    Result
                                </th>
                                <th className="px-3 py-2 font-medium">Diff</th>
                            </tr>
                        </thead>
                        <tbody>
                            {runs.data.map((run) => (
                                <tr
                                    key={run.id}
                                    className="border-b align-top last:border-0"
                                >
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {run.createdAt
                                            ? new Date(
                                                  run.createdAt,
                                              ).toLocaleString()
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <span className="flex flex-wrap gap-1.5">
                                            <Badge
                                                variant={
                                                    TYPE_VARIANTS[run.type] ??
                                                    'secondary'
                                                }
                                            >
                                                {run.type}
                                            </Badge>
                                            {run.dryRun ? (
                                                <Badge variant="outline">
                                                    dry-run
                                                </Badge>
                                            ) : null}
                                        </span>
                                    </td>
                                    <td className="px-3 py-2">{run.user}</td>
                                    <td className="max-w-md px-3 py-2">
                                        {run.result ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <details>
                                            <summary className="cursor-pointer text-primary underline">
                                                View
                                            </summary>
                                            <pre className="mt-1 max-w-lg overflow-auto rounded bg-muted p-2 text-xs">
                                                {run.diff
                                                    ? JSON.stringify(
                                                          run.diff,
                                                          null,
                                                          2,
                                                      )
                                                    : '—'}
                                            </pre>
                                        </details>
                                    </td>
                                </tr>
                            ))}
                            {runs.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No config runs recorded yet — run a
                                        scan, apply or repair from the Router
                                        page.
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                </div>

                <div className="flex gap-1">
                    {runs.links.map((link, index) =>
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
