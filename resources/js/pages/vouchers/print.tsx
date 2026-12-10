import { Head } from '@inertiajs/react';

type VoucherCard = {
    id: number;
    batchId: number | null;
    code: string;
    password: string | null;
    isReprint: boolean;
    planName: string | null;
    price: string | null;
    durationMinutes: number | null;
    dataLimitBytes: number | null;
    validityDays: number | null;
    rateLimit: string | null;
    expiresAt: string | null;
    qrSvg: string;
};

type PrintLayout = {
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

type Props = {
    tenant: {
        name: string;
        currency: string;
        supportPhone?: string | null;
        footer?: string | null;
        ssid?: string | null;
        logoUrl?: string | null;
    };
    template?: {
        id: number;
        name: string;
        type: string;
        isDefault: boolean;
    } | null;
    templateType: string;
    layout: PrintLayout;
    vouchers: VoucherCard[];
};

const FONT_FAMILIES: Record<string, string> = {
    sans: 'ui-sans-serif, system-ui, sans-serif',
    serif: 'Georgia, "Times New Roman", serif',
    mono: 'ui-monospace, "Courier New", monospace',
};

const QR_CLASSES: Record<string, string> = {
    small: 'h-20 w-20',
    medium: 'h-28 w-28',
    large: 'h-36 w-36',
};

export default function VoucherPrint({
    tenant,
    template,
    templateType,
    layout,
    vouchers,
}: Props) {
    const thermal = templateType.startsWith('thermal');
    const perPage = Number(layout?.per_page) || 12;
    const columns =
        perPage >= 24 ? 4 : perPage >= 12 ? 3 : perPage >= 8 ? 2 : 1;
    const footerText = layout?.footer_text || tenant.footer;
    const accent = layout?.accent_color || undefined;
    const fontFamily =
        FONT_FAMILIES[layout?.font_family ?? 'sans'] ?? FONT_FAMILIES.sans;
    const qrClass =
        QR_CLASSES[layout?.qr_size ?? 'medium'] ?? QR_CLASSES.medium;

    const renderQr = (voucher: VoucherCard) =>
        layout?.show_qr ? (
            <div
                className={`mx-auto my-2 flex justify-center [&>svg]:h-full [&>svg]:w-full ${qrClass}`}
                dangerouslySetInnerHTML={{ __html: voucher.qrSvg }}
            />
        ) : null;

    return (
        <>
            <Head title="Print vouchers" />
            <style>{`
                @media print {
                    .no-print { display: none !important; }
                    @page { margin: ${thermal ? '0' : '10mm'}; }
                    body { background: white !important; }
                }
            `}</style>
            <div className="mx-auto max-w-5xl p-4 print:p-0">
                <div className="no-print mb-4 flex items-center justify-between">
                    <h1 className="text-lg font-semibold">
                        {vouchers.length} voucher(s) — {tenant.name}
                        {template
                            ? ` · Template: ${template.name}${template.isDefault ? ' (default)' : ''}`
                            : ''}
                    </h1>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground"
                    >
                        Print
                    </button>
                </div>

                <div
                    className={
                        thermal
                            ? `mx-auto space-y-3 ${templateType === 'thermal_receipt' ? 'w-[58mm]' : 'w-[80mm]'}`
                            : `grid gap-3 grid-cols-${columns}`
                    }
                    style={
                        thermal
                            ? { fontFamily }
                            : {
                                  fontFamily,
                                  gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))`,
                              }
                    }
                >
                    {vouchers.map((voucher) => {
                        const detailParts = [
                            layout?.show_duration && voucher.durationMinutes
                                ? `${voucher.durationMinutes} min`
                                : null,
                            layout?.show_data_limit && voucher.dataLimitBytes
                                ? `${Math.round(voucher.dataLimitBytes / 1048576)} MB`
                                : null,
                            layout?.show_validity && voucher.validityDays
                                ? `valid ${voucher.validityDays}d`
                                : null,
                            layout?.show_rate_limit && voucher.rateLimit
                                ? voucher.rateLimit
                                : null,
                            layout?.show_expiry && voucher.expiresAt
                                ? `expires ${new Date(voucher.expiresAt).toLocaleDateString()}`
                                : null,
                            layout?.show_serial
                                ? `Batch #${voucher.batchId ?? '—'} · Serial #${voucher.id}`
                                : null,
                        ].filter(Boolean);

                        return (
                            <div
                                key={voucher.id}
                                className="rounded-lg border p-3 text-center text-black"
                                style={{
                                    borderStyle: layout?.cut_lines
                                        ? 'dashed'
                                        : 'solid',
                                    pageBreakInside: 'avoid',
                                }}
                            >
                                {layout?.show_logo && tenant.logoUrl ? (
                                    <img
                                        src={tenant.logoUrl}
                                        alt=""
                                        className="mx-auto mb-1 max-h-10 object-contain"
                                    />
                                ) : null}
                                {layout?.show_tenant_name ? (
                                    <p
                                        className="font-semibold"
                                        style={{ color: accent }}
                                    >
                                        {tenant.name}
                                    </p>
                                ) : null}
                                {layout?.show_plan_name && voucher.planName ? (
                                    <p className="text-sm">
                                        {voucher.planName}
                                        {layout?.show_price && voucher.price
                                            ? ` · ${tenant.currency} ${voucher.price}`
                                            : ''}
                                    </p>
                                ) : layout?.show_price && voucher.price ? (
                                    <p className="text-sm">
                                        {tenant.currency} {voucher.price}
                                    </p>
                                ) : null}
                                {layout?.show_ssid && tenant.ssid ? (
                                    <p className="text-xs text-neutral-600">
                                        Wi-Fi: {tenant.ssid}
                                    </p>
                                ) : null}
                                {detailParts.length > 0 ? (
                                    <p className="text-xs text-neutral-600">
                                        {detailParts.join(' · ')}
                                    </p>
                                ) : null}

                                {layout?.qr_placement !== 'bottom'
                                    ? renderQr(voucher)
                                    : null}

                                {layout?.show_code ? (
                                    <p
                                        className="font-mono text-lg font-bold tracking-wider"
                                        style={{ color: accent }}
                                    >
                                        {voucher.code}
                                    </p>
                                ) : null}
                                {layout?.show_password && voucher.password ? (
                                    <p className="font-mono text-sm">
                                        PIN: {voucher.password}
                                    </p>
                                ) : null}

                                {layout?.qr_placement === 'bottom'
                                    ? renderQr(voucher)
                                    : null}

                                {voucher.isReprint ? (
                                    <p className="text-xs font-bold text-red-600">
                                        DUPLICATE REPRINT
                                    </p>
                                ) : null}
                                <p className="mt-1 text-[11px] text-neutral-500">
                                    Scan QR or enter code on the Wi-Fi login
                                    page.
                                    {layout?.show_support_phone &&
                                    tenant.supportPhone
                                        ? ` Support: ${tenant.supportPhone}`
                                        : ''}
                                </p>
                                {footerText ? (
                                    <p className="text-[11px] text-neutral-500">
                                        {footerText}
                                    </p>
                                ) : null}
                            </div>
                        );
                    })}
                </div>
            </div>
        </>
    );
}
