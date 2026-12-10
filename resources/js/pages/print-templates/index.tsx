import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Layout = {
    qr_mode: string;
    per_page: number;
    qr_size: string;
    qr_error_correction: string;
    qr_placement: string;
    font_family: string;
    footer_text: string;
    accent_color: string;
    cut_lines: boolean;
    show_logo: boolean;
    show_tenant_name: boolean;
    show_plan_name: boolean;
    show_price: boolean;
    show_duration: boolean;
    show_data_limit: boolean;
    show_validity: boolean;
    show_rate_limit: boolean;
    show_code: boolean;
    show_password: boolean;
    show_qr: boolean;
    show_ssid: boolean;
    show_support_phone: boolean;
    show_serial: boolean;
    show_expiry: boolean;
};

type PrintTemplate = {
    id: number;
    name: string;
    type: string;
    isDefault: boolean;
    layout: Layout;
};

type Props = {
    templates: PrintTemplate[];
    tenant: {
        name: string;
        currency: string;
        ssid?: string | null;
        supportPhone?: string | null;
        footer?: string | null;
        logoUrl?: string | null;
    };
    types: { value: string; label: string }[];
    qrModes: { value: string; label: string }[];
    printer?: {
        host: string | null;
        port: number;
        paper: number;
        enabled: boolean;
    };
};

type FormState = {
    name: string;
    type: string;
    is_default: boolean;
    qr_mode: string;
    per_page: string;
    qr_size: string;
    qr_error_correction: string;
    qr_placement: string;
    font_family: string;
    footer_text: string;
    accent_color: string;
    cut_lines: boolean;
    show_logo: boolean;
    show_tenant_name: boolean;
    show_plan_name: boolean;
    show_price: boolean;
    show_duration: boolean;
    show_data_limit: boolean;
    show_validity: boolean;
    show_rate_limit: boolean;
    show_code: boolean;
    show_password: boolean;
    show_qr: boolean;
    show_ssid: boolean;
    show_support_phone: boolean;
    show_serial: boolean;
    show_expiry: boolean;
};

const DEFAULT_FORM: FormState = {
    name: '',
    type: 'a4_grid',
    is_default: false,
    qr_mode: 'auto_login',
    per_page: '12',
    qr_size: 'medium',
    qr_error_correction: 'M',
    qr_placement: 'top',
    font_family: 'sans',
    footer_text: '',
    accent_color: '',
    cut_lines: true,
    show_logo: true,
    show_tenant_name: true,
    show_plan_name: true,
    show_price: true,
    show_duration: true,
    show_data_limit: true,
    show_validity: true,
    show_rate_limit: false,
    show_code: true,
    show_password: true,
    show_qr: true,
    show_ssid: false,
    show_support_phone: true,
    show_serial: false,
    show_expiry: false,
};

type ToggleKey = {
    [K in keyof FormState]: FormState[K] extends boolean ? K : never;
}[keyof FormState];

const TOGGLES: { key: ToggleKey; label: string }[] = [
    { key: 'cut_lines', label: 'Cut-line border' },
    { key: 'show_logo', label: 'Tenant logo' },
    { key: 'show_tenant_name', label: 'Tenant name' },
    { key: 'show_plan_name', label: 'Plan name' },
    { key: 'show_price', label: 'Price' },
    { key: 'show_duration', label: 'Duration' },
    { key: 'show_data_limit', label: 'Data cap' },
    { key: 'show_validity', label: 'Validity' },
    { key: 'show_rate_limit', label: 'Speed (rate limit)' },
    { key: 'show_code', label: 'Voucher code' },
    { key: 'show_password', label: 'PIN / password' },
    { key: 'show_qr', label: 'QR code' },
    { key: 'show_ssid', label: 'SSID' },
    { key: 'show_support_phone', label: 'Support phone' },
    { key: 'show_serial', label: 'Batch / serial no.' },
    { key: 'show_expiry', label: 'Expiry date' },
];

const FONT_FAMILIES: Record<string, string> = {
    sans: 'ui-sans-serif, system-ui, sans-serif',
    serif: 'Georgia, "Times New Roman", serif',
    mono: 'ui-monospace, "Courier New", monospace',
};

const QR_PREVIEW_PX: Record<string, number> = {
    small: 96,
    medium: 128,
    large: 160,
};

const TYPE_LABELS: Record<string, string> = {
    a4_grid: 'A4 grid',
    thermal_receipt: 'Thermal 58 mm',
    thermal_voucher: 'Thermal 80 mm',
};

function templateToForm(template: PrintTemplate): FormState {
    return {
        name: template.name,
        type: template.type,
        is_default: template.isDefault,
        qr_mode: template.layout.qr_mode,
        per_page: String(template.layout.per_page),
        qr_size: template.layout.qr_size,
        qr_error_correction: template.layout.qr_error_correction,
        qr_placement: template.layout.qr_placement,
        font_family: template.layout.font_family,
        footer_text: template.layout.footer_text ?? '',
        accent_color: template.layout.accent_color ?? '',
        cut_lines: template.layout.cut_lines,
        show_logo: template.layout.show_logo ?? true,
        show_tenant_name: template.layout.show_tenant_name,
        show_plan_name: template.layout.show_plan_name,
        show_price: template.layout.show_price,
        show_duration: template.layout.show_duration,
        show_data_limit: template.layout.show_data_limit,
        show_validity: template.layout.show_validity,
        show_rate_limit: template.layout.show_rate_limit,
        show_code: template.layout.show_code,
        show_password: template.layout.show_password,
        show_qr: template.layout.show_qr,
        show_ssid: template.layout.show_ssid,
        show_support_phone: template.layout.show_support_phone,
        show_serial: template.layout.show_serial,
        show_expiry: template.layout.show_expiry,
    };
}

export default function PrintTemplatesIndex({
    templates,
    tenant,
    types,
    qrModes,
    printer,
}: Props) {
    const page = usePage();
    const slug = page.props.currentTeam?.slug as string;
    const confirm = useConfirm();
    const [form, setForm] = useState<FormState>(DEFAULT_FORM);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [printerForm, setPrinterForm] = useState({
        enabled: printer?.enabled ?? false,
        host: printer?.host ?? '',
        port: String(printer?.port ?? 9100),
        paper: String(printer?.paper ?? 80),
    });
    const printerError = (
        page.props as { errors?: { printer?: string; host?: string } }
    ).errors?.printer;

    const savePrinter = (e: React.FormEvent) => {
        e.preventDefault();
        router.post(
            `/${slug}/print-templates/printer`,
            {
                enabled: printerForm.enabled,
                host: printerForm.host || null,
                port: Number(printerForm.port),
                paper: Number(printerForm.paper),
            },
            {
                preserveScroll: true,
                onError: (errs: Record<string, string>) => setErrors(errs),
            },
        );
    };

    const flash = page.props as {
        flash?: { toast?: { type: string; message: string }; success?: string };
    };
    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;

    const set = (patch: Partial<FormState>) =>
        setForm((current) => ({ ...current, ...patch }));

    const payload = () => ({
        name: form.name,
        type: form.type,
        is_default: form.is_default,
        layout: {
            qr_mode: form.qr_mode,
            per_page: Number(form.per_page),
            qr_size: form.qr_size,
            qr_error_correction: form.qr_error_correction,
            qr_placement: form.qr_placement,
            font_family: form.font_family,
            footer_text: form.footer_text,
            accent_color: form.accent_color || null,
            cut_lines: form.cut_lines,
            show_logo: form.show_logo,
            show_tenant_name: form.show_tenant_name,
            show_plan_name: form.show_plan_name,
            show_price: form.show_price,
            show_duration: form.show_duration,
            show_data_limit: form.show_data_limit,
            show_validity: form.show_validity,
            show_rate_limit: form.show_rate_limit,
            show_code: form.show_code,
            show_password: form.show_password,
            show_qr: form.show_qr,
            show_ssid: form.show_ssid,
            show_support_phone: form.show_support_phone,
            show_serial: form.show_serial,
            show_expiry: form.show_expiry,
        },
    });

    const startNew = () => {
        setForm(DEFAULT_FORM);
        setEditingId(null);
        setErrors({});
    };

    const startEdit = (template: PrintTemplate) => {
        setForm(templateToForm(template));
        setEditingId(template.id);
        setErrors({});
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onError: (errs: Record<string, string>) => setErrors(errs),
            onSuccess: () => {
                setErrors({});
                if (!editingId) {
                    setForm(DEFAULT_FORM);
                }
            },
        };
        if (editingId) {
            router.patch(
                `/${slug}/print-templates/${editingId}`,
                payload(),
                options,
            );
        } else {
            router.post(`/${slug}/print-templates`, payload(), options);
        }
    };

    const remove = async (template: PrintTemplate) => {
        if (
            !(await confirm({
                title: 'Delete template',
                message: `Delete template “${template.name}”?${template.isDefault ? ' The oldest remaining template becomes the default.' : ''}`,
                confirmLabel: 'Delete template',
                destructive: true,
            }))
        ) {
            return;
        }

        router.delete(`/${slug}/print-templates/${template.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                if (editingId === template.id) startNew();
            },
        });
    };

    const previewQr = form.show_qr ? (
        <div
            className="mx-auto my-2 flex items-center justify-center rounded border bg-background text-xs font-semibold"
            style={{
                width: QR_PREVIEW_PX[form.qr_size] ?? 128,
                height: QR_PREVIEW_PX[form.qr_size] ?? 128,
            }}
        >
            QR
        </div>
    ) : null;

    const previewDetails = [
        form.show_duration ? '60 min' : null,
        form.show_data_limit ? '1024 MB' : null,
        form.show_validity ? 'valid 30d' : null,
        form.show_rate_limit ? '1M/1M' : null,
        form.show_expiry ? 'expires 2027-01-31' : null,
        form.show_serial ? 'Batch #7 · Serial #123' : null,
    ].filter(Boolean);

    const selectClass =
        'w-full rounded-md border bg-background px-3 py-2 text-sm';

    return (
        <>
            <Head title="Print templates" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Print templates"
                    description="Design voucher cards once, preview live, and pick a per-tenant default. The chosen template is used for voucher printing and PDF export."
                />

                {statusMessage ? (
                    <div
                        role="status"
                        className="rounded-lg border border-green-500/40 bg-green-500/10 p-4 text-sm text-green-700 dark:text-green-300"
                    >
                        <strong>Success:</strong> {statusMessage}
                    </div>
                ) : null}

                {Object.keys(errors).length > 0 ? (
                    <div
                        role="alert"
                        className="rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive"
                    >
                        <strong>Failed:</strong>{' '}
                        {Object.values(errors).join(' ')}
                    </div>
                ) : null}

                <div className="grid gap-6 xl:grid-cols-2">
                    <div className="space-y-4">
                        <div className="corner-frame overflow-x-auto rounded-lg border bg-card">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b bg-muted/50 text-left">
                                        <th className="px-3 py-2 font-medium">
                                            Name
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Type
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {templates.map((template) => (
                                        <tr
                                            key={template.id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {template.name}{' '}
                                                {template.isDefault ? (
                                                    <Badge>default</Badge>
                                                ) : null}
                                            </td>
                                            <td className="px-3 py-2">
                                                {TYPE_LABELS[template.type] ??
                                                    template.type}
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="flex flex-wrap gap-1">
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            startEdit(template)
                                                        }
                                                    >
                                                        Edit
                                                    </Button>
                                                    {!template.isDefault ? (
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                router.post(
                                                                    `/${slug}/print-templates/${template.id}/default`,
                                                                    {},
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            Set default
                                                        </Button>
                                                    ) : null}
                                                    <Button
                                                        size="sm"
                                                        variant="ghost"
                                                        className="text-destructive"
                                                        onClick={() =>
                                                            remove(template)
                                                        }
                                                    >
                                                        Delete
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                    {templates.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={3}
                                                className="px-3 py-6 text-center text-muted-foreground"
                                            >
                                                No templates yet — create one
                                                below. Until then, printing uses
                                                the built-in A4 grid.
                                            </td>
                                        </tr>
                                    ) : null}
                                </tbody>
                            </table>
                        </div>

                        <form
                            onSubmit={submit}
                            className="grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-2"
                        >
                            <div className="flex items-center justify-between md:col-span-2">
                                <h2 className="font-medium">
                                    {editingId
                                        ? 'Edit template'
                                        : 'New template'}
                                </h2>
                                {editingId ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={startNew}
                                    >
                                        New template
                                    </Button>
                                ) : null}
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    value={form.name}
                                    onChange={(e) =>
                                        set({ name: e.target.value })
                                    }
                                    placeholder="e.g. A4 shop cards"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="type">Type</Label>
                                <select
                                    id="type"
                                    className={selectClass}
                                    value={form.type}
                                    onChange={(e) =>
                                        set({ type: e.target.value })
                                    }
                                >
                                    {types.map((t) => (
                                        <option key={t.value} value={t.value}>
                                            {t.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="qr_mode">QR content</Label>
                                <select
                                    id="qr_mode"
                                    className={selectClass}
                                    value={form.qr_mode}
                                    onChange={(e) =>
                                        set({ qr_mode: e.target.value })
                                    }
                                >
                                    {qrModes.map((m) => (
                                        <option key={m.value} value={m.value}>
                                            {m.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="per_page">
                                    Cards per A4 page
                                </Label>
                                <select
                                    id="per_page"
                                    className={selectClass}
                                    value={form.per_page}
                                    onChange={(e) =>
                                        set({ per_page: e.target.value })
                                    }
                                >
                                    {[1, 2, 4, 8, 12, 16, 24].map((n) => (
                                        <option key={n} value={n}>
                                            {n} per page
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="qr_size">QR size</Label>
                                <select
                                    id="qr_size"
                                    className={selectClass}
                                    value={form.qr_size}
                                    onChange={(e) =>
                                        set({ qr_size: e.target.value })
                                    }
                                >
                                    <option value="small">Small</option>
                                    <option value="medium">Medium</option>
                                    <option value="large">Large</option>
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="qr_error_correction">
                                    QR error correction
                                </Label>
                                <select
                                    id="qr_error_correction"
                                    className={selectClass}
                                    value={form.qr_error_correction}
                                    onChange={(e) =>
                                        set({
                                            qr_error_correction: e.target.value,
                                        })
                                    }
                                >
                                    <option value="L">L — low</option>
                                    <option value="M">M — medium</option>
                                    <option value="Q">Q — quartile</option>
                                    <option value="H">
                                        H — high (thermal prints)
                                    </option>
                                </select>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="qr_placement">
                                    QR placement
                                </Label>
                                <select
                                    id="qr_placement"
                                    className={selectClass}
                                    value={form.qr_placement}
                                    onChange={(e) =>
                                        set({ qr_placement: e.target.value })
                                    }
                                >
                                    <option value="top">Above code</option>
                                    <option value="bottom">Below code</option>
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="font_family">Font</Label>
                                <select
                                    id="font_family"
                                    className={selectClass}
                                    value={form.font_family}
                                    onChange={(e) =>
                                        set({ font_family: e.target.value })
                                    }
                                >
                                    <option value="sans">Sans serif</option>
                                    <option value="serif">Serif</option>
                                    <option value="mono">Monospace</option>
                                </select>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="accent_color">
                                    Accent color
                                </Label>
                                <div className="flex gap-2">
                                    <input
                                        id="accent_color"
                                        type="color"
                                        className="h-9 w-14 rounded-md border bg-background"
                                        value={form.accent_color || '#111827'}
                                        onChange={(e) =>
                                            set({
                                                accent_color: e.target.value,
                                            })
                                        }
                                    />
                                    {form.accent_color ? (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                set({ accent_color: '' })
                                            }
                                        >
                                            Clear
                                        </Button>
                                    ) : null}
                                </div>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="footer_text">
                                    Custom footer text
                                </Label>
                                <Input
                                    id="footer_text"
                                    value={form.footer_text}
                                    onChange={(e) =>
                                        set({ footer_text: e.target.value })
                                    }
                                    placeholder="Overrides the receipt footer on cards"
                                />
                            </div>

                            <label className="flex items-center gap-2 text-sm md:col-span-2">
                                <input
                                    type="checkbox"
                                    checked={form.is_default}
                                    onChange={(e) =>
                                        set({ is_default: e.target.checked })
                                    }
                                />
                                Use as the default template for printing
                            </label>

                            <div className="grid grid-cols-2 gap-2 md:col-span-2 md:grid-cols-3">
                                {TOGGLES.map((toggle) => (
                                    <label
                                        key={toggle.key}
                                        className="flex items-center gap-2 rounded-md border bg-background px-2 py-1.5 text-sm"
                                    >
                                        <input
                                            type="checkbox"
                                            checked={form[toggle.key]}
                                            onChange={(e) =>
                                                set({
                                                    [toggle.key]:
                                                        e.target.checked,
                                                } as Partial<FormState>)
                                            }
                                        />
                                        {toggle.label}
                                    </label>
                                ))}
                            </div>

                            <div className="md:col-span-2">
                                <Button type="submit">
                                    {editingId
                                        ? 'Save template'
                                        : 'Create template'}
                                </Button>
                            </div>
                        </form>
                    </div>

                    <div className="space-y-3">
                        <h2 className="font-medium">Live preview</h2>
                        <div
                            className={
                                form.type === 'thermal_receipt'
                                    ? 'mx-auto w-[58mm]'
                                    : form.type === 'thermal_voucher'
                                      ? 'mx-auto w-[80mm]'
                                      : 'max-w-md'
                            }
                        >
                            <div
                                className="rounded-lg border bg-card p-3 text-center"
                                style={{
                                    fontFamily: FONT_FAMILIES[form.font_family],
                                    borderStyle: form.cut_lines
                                        ? 'dashed'
                                        : 'solid',
                                }}
                            >
                                {form.show_logo && tenant.logoUrl ? (
                                    <img
                                        src={tenant.logoUrl}
                                        alt=""
                                        className="mx-auto mb-1 max-h-10 object-contain"
                                    />
                                ) : null}
                                {form.show_tenant_name ? (
                                    <p
                                        className="font-semibold"
                                        style={{
                                            color:
                                                form.accent_color || undefined,
                                        }}
                                    >
                                        {tenant.name}
                                    </p>
                                ) : null}
                                {form.show_plan_name ? (
                                    <p className="text-sm">
                                        1GB Plan
                                        {form.show_price
                                            ? ` · ${tenant.currency} 500.00`
                                            : ''}
                                    </p>
                                ) : form.show_price ? (
                                    <p className="text-sm">
                                        {tenant.currency} 500.00
                                    </p>
                                ) : null}
                                {form.show_ssid ? (
                                    <p className="text-xs text-muted-foreground">
                                        Wi-Fi: {tenant.ssid ?? tenant.name}
                                    </p>
                                ) : null}
                                {previewDetails.length > 0 ? (
                                    <p className="text-xs text-muted-foreground">
                                        {previewDetails.join(' · ')}
                                    </p>
                                ) : null}
                                {form.qr_placement !== 'bottom'
                                    ? previewQr
                                    : null}
                                {form.show_code ? (
                                    <p
                                        className="font-mono text-lg font-bold tracking-wider"
                                        style={{
                                            color:
                                                form.accent_color || undefined,
                                        }}
                                    >
                                        SAMPLE1234
                                    </p>
                                ) : null}
                                {form.show_password ? (
                                    <p className="font-mono text-sm">
                                        PIN: 4321
                                    </p>
                                ) : null}
                                {form.qr_placement === 'bottom'
                                    ? previewQr
                                    : null}
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    Scan QR or enter code on the Wi-Fi login
                                    page.
                                    {form.show_support_phone &&
                                    tenant.supportPhone
                                        ? ` Support: ${tenant.supportPhone}`
                                        : ''}
                                </p>
                                {form.footer_text || tenant.footer ? (
                                    <p className="text-[11px] text-muted-foreground">
                                        {form.footer_text || tenant.footer}
                                    </p>
                                ) : null}
                            </div>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Preview uses sample data. The logo itself is managed
                            in Team settings; templates only choose whether it
                            appears (PNG logos also print on ESC/POS thermals).
                        </p>
                    </div>
                </div>

                <form
                    onSubmit={savePrinter}
                    className="corner-frame grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-4"
                >
                    <div className="md:col-span-4">
                        <h2 className="font-medium">
                            Direct thermal printer (ESC/POS)
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            Network thermal printer on the LAN (usually port
                            9100). When enabled, Thermal print buttons send
                            vouchers/receipts straight to it — no browser print
                            dialog.
                        </p>
                        {printerError ? (
                            <p
                                role="alert"
                                className="mt-2 text-sm text-destructive"
                            >
                                <strong>Test print failed:</strong>{' '}
                                {printerError}
                            </p>
                        ) : null}
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={printerForm.enabled}
                            onChange={(e) =>
                                setPrinterForm((f) => ({
                                    ...f,
                                    enabled: e.target.checked,
                                }))
                            }
                        />
                        Enabled
                    </label>
                    <div className="space-y-1.5">
                        <Label htmlFor="printer_host">Printer host / IP</Label>
                        <Input
                            id="printer_host"
                            value={printerForm.host}
                            onChange={(e) =>
                                setPrinterForm((f) => ({
                                    ...f,
                                    host: e.target.value,
                                }))
                            }
                            placeholder="192.168.88.50"
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="printer_port">Port</Label>
                        <Input
                            id="printer_port"
                            type="number"
                            min={1}
                            max={65535}
                            value={printerForm.port}
                            onChange={(e) =>
                                setPrinterForm((f) => ({
                                    ...f,
                                    port: e.target.value,
                                }))
                            }
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="printer_paper">Paper width</Label>
                        <select
                            id="printer_paper"
                            className="w-full rounded-md border bg-background px-3 py-2 text-sm"
                            value={printerForm.paper}
                            onChange={(e) =>
                                setPrinterForm((f) => ({
                                    ...f,
                                    paper: e.target.value,
                                }))
                            }
                        >
                            <option value="58">58 mm</option>
                            <option value="80">80 mm</option>
                        </select>
                    </div>
                    <div className="flex gap-2 md:col-span-4">
                        <Button type="submit">Save printer</Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    `/${slug}/print-templates/printer/test`,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Test print
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}
