import { Head } from '@inertiajs/react';
import { useEffect } from 'react';

type Layout = {
    per_page: number;
    qr_size: string;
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
    [key: string]: unknown;
};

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

type Props = {
    tenant: {
        name: string;
        currency: string;
        supportPhone?: string | null;
        footer?: string | null;
        ssid?: string | null;
        logoUrl?: string | null;
    };
    format: string;
    templateType: string;
    template?: {
        id: number;
        name: string;
        type: string;
        isDefault: boolean;
    } | null;
    layout: Layout;
    changeDue: string | null;
    sale: {
        id: number;
        receiptNo: string | null;
        status: string;
        channel: string;
        createdAt: string | null;
        cashierName: string | null;
        customerName: string | null;
        customerPhone: string | null;
        customerEmail: string | null;
        reference: string | null;
        notes: string | null;
        subtotal: string;
        discount: string;
        tax: string;
        total: string;
    };
    items: {
        planName: string;
        qty: number;
        unitPrice: string;
        lineTotal: string;
    }[];
    payments: {
        method: string;
        methodLabel: string;
        amount: string;
        status: string;
        reference: string | null;
        bankName: string | null;
        depositorName: string | null;
    }[];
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

export default function SalePrint({
    tenant,
    format,
    template,
    layout,
    changeDue,
    sale,
    items,
    payments,
    vouchers,
}: Props) {
    const thermal = format !== 'a4';
    const money = (v: string | number) =>
        `${tenant.currency} ${Number(v).toFixed(2)}`;
    const footerText = layout?.footer_text || tenant.footer;
    const accent = layout?.accent_color || undefined;
    const fontFamily =
        FONT_FAMILIES[layout?.font_family ?? 'sans'] ?? FONT_FAMILIES.sans;
    const qrClass =
        QR_CLASSES[layout?.qr_size ?? 'medium'] ?? QR_CLASSES.medium;
    const perPage = Number(layout?.per_page) || 12;
    const columns =
        perPage >= 24 ? 4 : perPage >= 12 ? 3 : perPage >= 8 ? 2 : 1;

    useEffect(() => {
        const timer = setTimeout(() => window.print(), 350);
        return () => clearTimeout(timer);
    }, []);

    const renderQr = (voucher: VoucherCard) =>
        layout?.show_qr ? (
            <div
                className={`mx-auto my-2 flex justify-center [&>svg]:h-full [&>svg]:w-full ${qrClass}`}
                dangerouslySetInnerHTML={{ __html: voucher.qrSvg }}
            />
        ) : null;

    const card = (voucher: VoucherCard) => {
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
                    borderStyle: layout?.cut_lines ? 'dashed' : 'solid',
                    pageBreakInside: 'avoid',
                }}
            >
                {layout?.show_logo && tenant.logoUrl ? (
                    <img
                        src={tenant.logoUrl}
                        alt=""
                        className="mx-auto mb-1 max-h-12 object-contain"
                    />
                ) : null}
                {layout?.show_tenant_name ? (
                    <p className="font-semibold" style={{ color: accent }}>
                        {tenant.name}
                    </p>
                ) : null}
                {layout?.show_plan_name && voucher.planName ? (
                    <p className="text-sm">
                        {voucher.planName}
                        {layout?.show_price && voucher.price
                            ? ` · ${money(voucher.price)}`
                            : ''}
                    </p>
                ) : layout?.show_price && voucher.price ? (
                    <p className="text-sm">{money(voucher.price)}</p>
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
                {layout?.qr_placement !== 'bottom' ? renderQr(voucher) : null}
                {layout?.show_code ? (
                    <p
                        className="font-mono text-lg font-bold tracking-wider"
                        style={{ color: accent }}
                    >
                        {voucher.code}
                    </p>
                ) : null}
                {layout?.show_password && voucher.password ? (
                    <p className="font-mono text-sm">PIN: {voucher.password}</p>
                ) : null}
                {layout?.qr_placement === 'bottom' ? renderQr(voucher) : null}
                {voucher.isReprint ? (
                    <p className="text-xs font-bold text-red-600">
                        DUPLICATE REPRINT
                    </p>
                ) : null}
                <p className="mt-1 text-[11px] text-neutral-500">
                    Scan QR or enter code on the Wi-Fi login page.
                    {layout?.show_support_phone && tenant.supportPhone
                        ? ` Support: ${tenant.supportPhone}`
                        : ''}
                </p>
            </div>
        );
    };

    const statusLabel =
        sale.status === 'paid'
            ? 'PAID'
            : sale.status === 'partial'
              ? 'AWAITING TRANSFER CONFIRMATION'
              : sale.status.toUpperCase();

    return (
        <>
            <Head title={`Receipt ${sale.receiptNo ?? ''}`} />
            <style>{`
                @media print {
                    .no-print { display: none !important; }
                    @page { size: ${thermal ? '80mm auto' : 'A4 portrait'}; margin: ${thermal ? '0' : '10mm'}; }
                    body { background: white !important; }
                }
            `}</style>
            <div
                className={
                    thermal
                        ? 'mx-auto w-[80mm] p-2 text-black print:p-0'
                        : 'mx-auto max-w-3xl p-4 text-black print:p-0'
                }
                style={{ fontFamily }}
            >
                <div className="no-print mb-4 flex items-center justify-between">
                    <h1 className="text-lg font-semibold">
                        Receipt {sale.receiptNo ?? `#${sale.id}`}
                        {vouchers.length > 0
                            ? ` + ${vouchers.length} ticket(s)`
                            : ''}
                        {template ? ` · Template: ${template.name}` : ''}
                    </h1>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground"
                    >
                        Print
                    </button>
                </div>

                <div className="text-center">
                    {layout?.show_logo && tenant.logoUrl ? (
                        <img
                            src={tenant.logoUrl}
                            alt=""
                            className="mx-auto mb-1 max-h-12 object-contain"
                        />
                    ) : null}
                    <p className="text-lg font-bold">{tenant.name}</p>
                    {tenant.supportPhone ? (
                        <p className="text-xs text-neutral-600">
                            Support: {tenant.supportPhone}
                        </p>
                    ) : null}
                    <p className="mt-1 text-sm font-semibold">
                        {sale.receiptNo ?? `Sale #${sale.id}`} — {statusLabel}
                    </p>
                    <p className="text-xs text-neutral-600">
                        {sale.createdAt
                            ? new Date(sale.createdAt).toLocaleString()
                            : ''}
                        {sale.cashierName
                            ? ` · Cashier: ${sale.cashierName}`
                            : ''}
                    </p>
                    {sale.customerName || sale.customerPhone ? (
                        <p className="text-xs text-neutral-600">
                            Customer:{' '}
                            {[sale.customerName, sale.customerPhone]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    ) : null}
                </div>

                <hr className="my-3 border-dashed" />

                <div className="space-y-1 text-sm">
                    {items.map((item, i) => (
                        <div key={i} className="flex justify-between gap-2">
                            <span>
                                {item.planName} ×{item.qty}
                                <span className="text-neutral-500">
                                    {' '}
                                    ({money(item.unitPrice)} ea)
                                </span>
                            </span>
                            <span>{money(item.lineTotal)}</span>
                        </div>
                    ))}
                </div>

                <hr className="my-3 border-dashed" />

                <div className="space-y-1 text-sm">
                    <div className="flex justify-between">
                        <span>Subtotal</span>
                        <span>{money(sale.subtotal)}</span>
                    </div>
                    {Number(sale.discount) > 0 ? (
                        <div className="flex justify-between">
                            <span>Discount</span>
                            <span>−{money(sale.discount)}</span>
                        </div>
                    ) : null}
                    {Number(sale.tax) > 0 ? (
                        <div className="flex justify-between">
                            <span>Tax/VAT</span>
                            <span>{money(sale.tax)}</span>
                        </div>
                    ) : null}
                    <div className="flex justify-between font-bold">
                        <span>Total</span>
                        <span>{money(sale.total)}</span>
                    </div>
                </div>

                <div className="mt-2 space-y-1 text-sm">
                    {payments.map((payment, i) => (
                        <div key={i} className="flex justify-between gap-2">
                            <span>
                                {payment.methodLabel}
                                {payment.bankName
                                    ? ` (${payment.bankName})`
                                    : ''}
                                {payment.status !== 'confirmed'
                                    ? ` — ${payment.status.replace('_', ' ')}`
                                    : ''}
                                {payment.reference
                                    ? ` · Ref ${payment.reference}`
                                    : ''}
                            </span>
                            <span>{money(payment.amount)}</span>
                        </div>
                    ))}
                    {changeDue !== null &&
                    changeDue !== undefined &&
                    Number(changeDue) > 0 ? (
                        <div className="flex justify-between font-semibold">
                            <span>Change due</span>
                            <span>{money(changeDue)}</span>
                        </div>
                    ) : null}
                </div>

                {sale.notes ? (
                    <p className="mt-2 text-xs text-neutral-600">
                        {sale.notes}
                    </p>
                ) : null}

                {vouchers.length > 0 ? (
                    <>
                        <hr className="my-3 border-dashed" />
                        <p className="mb-2 text-center text-sm font-semibold">
                            Your ticket(s) — keep safe
                        </p>
                        {thermal ? (
                            <div className="space-y-3">
                                {vouchers.map(card)}
                            </div>
                        ) : (
                            <div
                                className="grid gap-3"
                                style={{
                                    gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))`,
                                }}
                            >
                                {vouchers.map(card)}
                            </div>
                        )}
                    </>
                ) : (
                    <p className="mt-3 text-center text-xs text-neutral-500">
                        {sale.status === 'partial'
                            ? 'Tickets will be released once the bank transfer is confirmed.'
                            : 'No tickets on this sale.'}
                        {items.map((item) => (
                            <span key={item.planName} className="sr-only">
                                {item.planName}
                            </span>
                        ))}
                    </p>
                )}

                {footerText ? (
                    <p className="mt-3 text-center text-[11px] text-neutral-500">
                        {footerText}
                    </p>
                ) : null}
                {tenant.supportPhone ? (
                    <p className="text-center text-[11px] text-neutral-500">
                        Support: {tenant.supportPhone}
                    </p>
                ) : null}
            </div>
        </>
    );
}
