import { router, usePage } from '@inertiajs/react';
import { Eye, ShieldAlert } from 'lucide-react';
import { Button } from '@/components/ui/button';

export default function ImpersonationBanner() {
    const page = usePage();
    const impersonation = (
        page.props as {
            impersonation?: {
                adminName: string | null;
                targetName: string;
            } | null;
        }
    ).impersonation;
    const teamName = page.props.currentTeam?.name as string | undefined;

    if (!impersonation) {
        return null;
    }

    return (
        <div
            role="region"
            aria-label="Impersonation in progress"
            className="sticky top-0 z-50 border-b border-amber-700/40 bg-amber-400 text-amber-950 shadow-sm dark:border-amber-300/30 dark:bg-amber-500 dark:text-amber-950"
        >
            <div className="mx-auto flex max-w-none flex-wrap items-center gap-x-4 gap-y-1.5 px-4 py-2.5">
                <span className="flex min-w-0 items-center gap-2.5">
                    <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-amber-950/90 text-amber-300">
                        <Eye className="size-4" />
                    </span>
                    <span className="min-w-0 text-sm leading-snug">
                        <strong className="font-semibold">
                            Impersonating {impersonation.targetName}
                        </strong>
                        {teamName ? (
                            <span className="opacity-80"> in {teamName}</span>
                        ) : null}
                        <span className="hidden opacity-80 sm:inline">
                            {' '}
                            · signed in as platform admin{' '}
                            {impersonation.adminName ?? ''} · actions are
                            audit-logged
                        </span>
                    </span>
                </span>
                <span className="ml-auto flex items-center gap-2">
                    <span className="hidden items-center gap-1 text-xs font-medium opacity-75 lg:flex">
                        <ShieldAlert className="size-3.5" />
                        Read-only caution: changes are attributed to the tenant
                        user
                    </span>
                    <Button
                        size="sm"
                        className="bg-amber-950 text-amber-50 hover:bg-amber-900"
                        onClick={() =>
                            router.post('/platform/impersonation/stop')
                        }
                    >
                        Stop impersonating
                    </Button>
                </span>
            </div>
        </div>
    );
}
