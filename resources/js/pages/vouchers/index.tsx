import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Eye, EyeOff } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Voucher = {
    id: number;
    code: string;
    password: string | null;
    status: string;
    mac_address: string | null;
    print_count: number;
    sold_at: string | null;
    source?: string;
    plan?: { id: number; name: string } | null;
};

type Paginator = {
    data: Voucher[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
};

type Props = {
    vouchers: Paginator;
    plans: { id: number; name: string }[];
    inventory: Record<string, number>;
    canGenerate: boolean;
    canPrint: boolean;
    canDisable: boolean;
    canExtend?: boolean;
    escposEnabled?: boolean;
    printTemplates?: {
        id: number;
        name: string;
        type: string;
        isDefault: boolean;
    }[];
    pdfJobs?: {
        id: number;
        label: string;
        status: string;
        processed: number;
        total: number;
        error: string | null;
        createdAt: string | null;
        canDownload: boolean;
        downloadUrl: string | null;
    }[];
    filters?: { q?: string; status?: string; plan_id?: string };
};

export default function VouchersIndex({
    vouchers,
    plans,
    inventory,
    canGenerate,
    canPrint,
    canDisable,
    canExtend = false,
    escposEnabled = false,
    printTemplates = [],
    pdfJobs = [],
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const confirm = useConfirm();
    const [selected, setSelected] = useState<number[]>([]);
    const [search, setSearch] = useState('');
    const [showPasswords, setShowPasswords] = useState(false);
    const [rangeFrom, setRangeFrom] = useState('');
    const [rangeTo, setRangeTo] = useState('');
    const [templateId, setTemplateId] = useState('');

    const allSelected =
        vouchers.data.length > 0 &&
        vouchers.data.every((voucher) => selected.includes(voucher.id));

    const toggleAll = () =>
        setSelected(
            allSelected ? [] : vouchers.data.map((voucher) => voucher.id),
        );

    const form = useForm({
        plan_id: plans[0]?.id?.toString() ?? '',
        quantity: '10',
        prefix: '',
        code_length: '10',
        with_password: false,
    });

    const toggle = (id: number) =>
        setSelected((current) =>
            current.includes(id)
                ? current.filter((item) => item !== id)
                : [...current, id],
        );

    const templateQuery = templateId ? `&template=${templateId}` : '';
    const printUrl =
        selected.length > 0
            ? `/${slug}/vouchers/print?ids=${selected.join(',')}${templateQuery}`
            : `/${slug}/vouchers/print?unprinted=1${templateQuery}`;

    const hasActivePdfJob = pdfJobs.some(
        (job) => job.status === 'pending' || job.status === 'processing',
    );

    useEffect(() => {
        if (!hasActivePdfJob) return;
        const timer = setInterval(() => {
            router.reload({ only: ['pdfJobs'] });
        }, 3000);
        return () => clearInterval(timer);
    }, [hasActivePdfJob]);

    const selectionPayload = () => {
        const rangeFilled = rangeFrom !== '' && rangeTo !== '';
        const payload: {
            ids?: string;
            from?: string;
            to?: string;
            unprinted?: number;
            template?: string;
        } =
            selected.length > 0
                ? { ids: selected.join(',') }
                : rangeFilled
                  ? { from: rangeFrom, to: rangeTo }
                  : { unprinted: 1 };
        if (templateId) payload.template = templateId;
        return payload;
    };

    const queueLargePdf = () => {
        router.post(`/${slug}/vouchers/pdf-jobs`, selectionPayload(), {
            preserveScroll: true,
        });
    };

    const thermalPrint = () => {
        router.post(`/${slug}/vouchers/escpos-print`, selectionPayload(), {
            preserveScroll: true,
        });
    };

    const escposError = (page.props as { errors?: { escpos?: string } }).errors
        ?.escpos;

    return (
        <>
            <Head title="Vouchers" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Vouchers"
                    description="Generate ticket batches, print QR cards, and track voucher inventory."
                />

                {escposError ? (
                    <div
                        role="alert"
                        className="rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive"
                    >
                        <strong>Thermal print failed:</strong> {escposError}
                    </div>
                ) : null}

                <div className="flex flex-wrap gap-2">
                    {Object.entries(inventory).map(([status, count]) => (
                        <Badge key={status} variant="secondary">
                            {status}: {count}
                        </Badge>
                    ))}
                </div>

                {canGenerate ? (
                    <form
                        className="grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(`/${slug}/vouchers`, {
                                onSuccess: () => form.reset('quantity'),
                            });
                        }}
                    >
                        <h2 className="font-medium md:col-span-4">
                            Generate batch
                        </h2>
                        <div>
                            <Label htmlFor="plan_id">Plan</Label>
                            <select
                                id="plan_id"
                                className="flex h-9 w-full rounded-md border bg-card px-3 text-sm"
                                value={form.data.plan_id}
                                onChange={(e) =>
                                    form.setData('plan_id', e.target.value)
                                }
                            >
                                {plans.map((plan) => (
                                    <option key={plan.id} value={plan.id}>
                                        {plan.name}
                                    </option>
                                ))}
                            </select>
                            <InputError message={form.errors.plan_id} />
                        </div>
                        <div>
                            <Label htmlFor="quantity">Quantity</Label>
                            <Input
                                id="quantity"
                                type="number"
                                min={1}
                                max={500}
                                value={form.data.quantity}
                                onChange={(e) =>
                                    form.setData('quantity', e.target.value)
                                }
                            />
                            <InputError message={form.errors.quantity} />
                        </div>
                        <div>
                            <Label htmlFor="prefix">Prefix (optional)</Label>
                            <Input
                                id="prefix"
                                value={form.data.prefix}
                                onChange={(e) =>
                                    form.setData('prefix', e.target.value)
                                }
                            />
                        </div>
                        <div>
                            <Label htmlFor="code_length">Code length</Label>
                            <Input
                                id="code_length"
                                type="number"
                                min={4}
                                max={20}
                                value={form.data.code_length}
                                onChange={(e) =>
                                    form.setData('code_length', e.target.value)
                                }
                            />
                        </div>
                        <label className="flex items-center gap-2 text-sm md:col-span-2">
                            <input
                                type="checkbox"
                                checked={form.data.with_password}
                                onChange={(e) =>
                                    form.setData(
                                        'with_password',
                                        e.target.checked,
                                    )
                                }
                            />
                            Separate password per voucher
                        </label>
                        <Button type="submit" disabled={form.processing}>
                            Generate
                        </Button>
                    </form>
                ) : null}

                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        placeholder="Search code or MAC…"
                        value={search}
                        className="max-w-xs"
                        onChange={(e) => setSearch(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                router.get(
                                    `/${slug}/vouchers`,
                                    { q: search },
                                    { preserveState: true },
                                );
                            }
                        }}
                    />
                    <Button
                        variant="outline"
                        onClick={() =>
                            router.get(
                                `/${slug}/vouchers`,
                                { q: search },
                                { preserveState: true },
                            )
                        }
                    >
                        Search
                    </Button>
                    {canPrint && printTemplates.length > 0 ? (
                        <select
                            aria-label="Print template"
                            className="rounded-md border bg-background px-3 py-2 text-sm"
                            value={templateId}
                            onChange={(e) => setTemplateId(e.target.value)}
                        >
                            <option value="">Default template</option>
                            {printTemplates.map((template) => (
                                <option key={template.id} value={template.id}>
                                    {template.name}
                                    {template.isDefault ? ' (default)' : ''}
                                </option>
                            ))}
                        </select>
                    ) : null}
                    {canPrint ? (
                        <Button asChild>
                            <a href={printUrl} target="_blank" rel="noreferrer">
                                Print {selected.length || 'unprinted'} vouchers
                            </a>
                        </Button>
                    ) : null}
                    {canPrint ? (
                        <Button variant="outline" asChild>
                            <a
                                href={printUrl.replace(
                                    '/vouchers/print?',
                                    '/vouchers/print.pdf?',
                                )}
                                target="_blank"
                                rel="noreferrer"
                            >
                                PDF
                            </a>
                        </Button>
                    ) : null}
                    {canPrint ? (
                        <Button variant="outline" onClick={queueLargePdf}>
                            Large PDF
                        </Button>
                    ) : null}
                    {canPrint && escposEnabled ? (
                        <Button variant="outline" onClick={thermalPrint}>
                            Thermal print
                        </Button>
                    ) : null}
                    {canPrint ? (
                        <>
                            <Input
                                type="number"
                                min={1}
                                placeholder="From ID"
                                className="w-28"
                                value={rangeFrom}
                                onChange={(e) => setRangeFrom(e.target.value)}
                            />
                            <Input
                                type="number"
                                min={1}
                                placeholder="To ID"
                                className="w-28"
                                value={rangeTo}
                                onChange={(e) => setRangeTo(e.target.value)}
                            />
                            <Button variant="outline" asChild>
                                <a
                                    href={`/${slug}/vouchers/print?from=${rangeFrom}&to=${rangeTo}${templateQuery}`}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    Print range
                                </a>
                            </Button>
                            <Button variant="outline" asChild>
                                <a
                                    href={`/${slug}/vouchers/print.pdf?from=${rangeFrom}&to=${rangeTo}${templateQuery}`}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    PDF range
                                </a>
                            </Button>
                        </>
                    ) : null}
                </div>

                {canPrint && selected.length > 500 ? (
                    <p className="text-sm text-muted-foreground">
                        Standard print/PDF is limited to 500 cards — use Large
                        PDF for this selection.
                    </p>
                ) : null}

                {pdfJobs.length > 0 ? (
                    <div className="corner-frame space-y-3 rounded-lg border bg-card p-4">
                        <h2 className="font-medium">Large PDF exports</h2>
                        {pdfJobs.map((job) => {
                            const pct =
                                job.total > 0
                                    ? Math.round(
                                          (job.processed / job.total) * 100,
                                      )
                                    : 0;
                            return (
                                <div key={job.id} className="space-y-1 text-sm">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-medium">
                                            {job.label}
                                        </span>
                                        <Badge
                                            variant={
                                                job.status === 'failed'
                                                    ? 'destructive'
                                                    : job.status === 'ready'
                                                      ? 'default'
                                                      : 'secondary'
                                            }
                                        >
                                            {job.status}
                                        </Badge>
                                        <span className="text-muted-foreground">
                                            {job.processed} / {job.total}{' '}
                                            vouchers
                                        </span>
                                        {job.status === 'ready' &&
                                        job.canDownload &&
                                        job.downloadUrl ? (
                                            <a
                                                href={job.downloadUrl}
                                                className="underline"
                                            >
                                                Download ZIP
                                            </a>
                                        ) : job.status === 'ready' ? (
                                            <span className="text-muted-foreground">
                                                (only the creator or a manager
                                                can download)
                                            </span>
                                        ) : null}
                                    </div>
                                    {job.status === 'pending' ||
                                    job.status === 'processing' ? (
                                        <div className="h-2 w-full overflow-hidden rounded bg-muted">
                                            <div
                                                className="h-full bg-primary transition-all"
                                                style={{ width: `${pct}%` }}
                                            />
                                        </div>
                                    ) : null}
                                    {job.error ? (
                                        <p className="text-destructive">
                                            {job.error}
                                        </p>
                                    ) : null}
                                </div>
                            );
                        })}
                    </div>
                ) : null}

                <div className="overflow-x-auto rounded-lg border bg-card">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b bg-muted/50 text-left">
                                <th className="px-3 py-2">
                                    <input
                                        type="checkbox"
                                        aria-label="Select all vouchers on this page"
                                        checked={allSelected}
                                        onChange={toggleAll}
                                    />
                                </th>
                                <th className="px-3 py-2 font-medium">ID</th>
                                <th className="px-3 py-2 font-medium">Code</th>
                                <th className="px-3 py-2 font-medium">
                                    <span className="inline-flex items-center gap-1">
                                        Password
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setShowPasswords((v) => !v)
                                            }
                                            aria-pressed={showPasswords}
                                            aria-label={
                                                showPasswords
                                                    ? 'Hide passwords'
                                                    : 'Show passwords'
                                            }
                                            title={
                                                showPasswords
                                                    ? 'Hide passwords'
                                                    : 'Show passwords'
                                            }
                                            className="inline-flex items-center rounded p-0.5 text-muted-foreground hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-none"
                                        >
                                            {showPasswords ? (
                                                <EyeOff className="size-4" />
                                            ) : (
                                                <Eye className="size-4" />
                                            )}
                                        </button>
                                    </span>
                                </th>
                                <th className="px-3 py-2 font-medium">Plan</th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Source
                                </th>
                                <th className="px-3 py-2 font-medium">MAC</th>
                                <th className="px-3 py-2 font-medium">
                                    Printed
                                </th>
                                {canDisable || canExtend ? (
                                    <th className="px-3 py-2 font-medium">
                                        Action
                                    </th>
                                ) : null}
                            </tr>
                        </thead>
                        <tbody>
                            {vouchers.data.map((voucher) => (
                                <tr
                                    key={voucher.id}
                                    className="border-b last:border-0"
                                >
                                    <td className="px-3 py-2">
                                        <input
                                            type="checkbox"
                                            aria-label={`Select voucher ${voucher.code}`}
                                            checked={selected.includes(
                                                voucher.id,
                                            )}
                                            onChange={() => toggle(voucher.id)}
                                        />
                                    </td>
                                    <td className="px-3 py-2 text-muted-foreground">
                                        {voucher.id}
                                    </td>
                                    <td className="px-3 py-2 font-mono font-medium">
                                        {voucher.code}
                                    </td>
                                    <td className="px-3 py-2 font-mono">
                                        {voucher.password
                                            ? showPasswords
                                                ? voucher.password
                                                : '******'
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {voucher.plan?.name ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge variant="secondary">
                                            {voucher.status}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2">
                                        {voucher.source &&
                                        voucher.source !== 'app' ? (
                                            <Badge variant="outline">
                                                {voucher.source}
                                            </Badge>
                                        ) : (
                                            'app'
                                        )}
                                    </td>
                                    <td className="px-3 py-2 font-mono text-xs">
                                        {voucher.mac_address ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {voucher.print_count > 0
                                            ? `×${voucher.print_count}`
                                            : '—'}
                                    </td>
                                    {canDisable || canExtend ? (
                                        <td className="px-3 py-2">
                                            <div className="flex gap-1">
                                                {canExtend ? (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => {
                                                            const raw =
                                                                window.prompt(
                                                                    `Extend voucher ${voucher.code} by how many days?`,
                                                                    '7',
                                                                );
                                                            const days =
                                                                Number(raw);
                                                            if (
                                                                Number.isInteger(
                                                                    days,
                                                                ) &&
                                                                days > 0 &&
                                                                days <= 365
                                                            ) {
                                                                router.post(
                                                                    `/${slug}/vouchers/${voucher.id}/extend`,
                                                                    { days },
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        Extend
                                                    </Button>
                                                ) : null}
                                                {canDisable ? (
                                                    <>
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() =>
                                                                router.patch(
                                                                    `/${slug}/vouchers/${voucher.id}/disable`,
                                                                )
                                                            }
                                                        >
                                                            Disable
                                                        </Button>
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={async () => {
                                                                if (
                                                                    await confirm(
                                                                        {
                                                                            title: 'Delete voucher',
                                                                            message: `Delete voucher ${voucher.code}? This removes it from the router too. Its sale record (if any) is kept, with the voucher link cleared.`,
                                                                            confirmLabel:
                                                                                'Delete voucher',
                                                                            destructive: true,
                                                                        },
                                                                    )
                                                                ) {
                                                                    router.delete(
                                                                        `/${slug}/vouchers/${voucher.id}`,
                                                                    );
                                                                }
                                                            }}
                                                        >
                                                            Delete
                                                        </Button>
                                                    </>
                                                ) : null}
                                            </div>
                                        </td>
                                    ) : null}
                                </tr>
                            ))}
                            {vouchers.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={
                                            canDisable || canExtend ? 10 : 9
                                        }
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No vouchers found.
                                    </td>
                                </tr>
                            ) : null}
                        </tbody>
                    </table>
                </div>

                <div className="flex gap-1">
                    {vouchers.links.map((link, index) =>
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
