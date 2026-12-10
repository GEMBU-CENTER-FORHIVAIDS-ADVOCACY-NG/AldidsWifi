import { Head, Link, useForm, usePage } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Props = {
    values: {
        default_currency: string;
        default_timezone: string;
        default_locale: string;
        new_tenant_status: string;
        default_max_staff: number | null;
        default_max_vouchers: number | null;
        default_template_type: string | null;
    };
    timezones: string[];
};

export default function PlatformSettings({ values, timezones }: Props) {
    const page = usePage();
    const flash = page.props as {
        flash?: { toast?: { type: string; message: string }; success?: string };
    };
    const statusMessage = flash.flash?.toast?.message ?? flash.flash?.success;

    const form = useForm({
        default_currency: values.default_currency,
        default_timezone: values.default_timezone,
        default_locale: values.default_locale,
        new_tenant_status: values.new_tenant_status,
        default_max_staff:
            values.default_max_staff !== null
                ? String(values.default_max_staff)
                : '',
        default_max_vouchers:
            values.default_max_vouchers !== null
                ? String(values.default_max_vouchers)
                : '',
        default_template_type: values.default_template_type ?? '',
    });

    const selectClass =
        'h-9 w-full rounded-md border bg-background px-3 text-sm';

    return (
        <>
            <Head title="Platform settings" />
            <div className="flex flex-col space-y-6 p-4">
                <Heading
                    title="Global platform settings"
                    description="Defaults applied when a new tenant is created from the onboarding wizard."
                />

                <Link
                    href="/platform/tenants"
                    className="text-sm text-primary underline"
                >
                    Back to tenants
                </Link>

                {statusMessage ? (
                    <div
                        role="status"
                        className="rounded-lg border border-green-500/40 bg-green-500/10 p-4 text-sm text-green-700 dark:text-green-300"
                    >
                        <strong>Success:</strong> {statusMessage}
                    </div>
                ) : null}

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.patch('/platform/settings');
                    }}
                    className="grid gap-4 rounded-lg border bg-card p-4 md:grid-cols-2"
                >
                    <div className="space-y-1.5">
                        <Label htmlFor="default_currency">
                            Default currency
                        </Label>
                        <Input
                            id="default_currency"
                            maxLength={3}
                            value={form.data.default_currency}
                            onChange={(e) =>
                                form.setData(
                                    'default_currency',
                                    e.target.value.toUpperCase(),
                                )
                            }
                        />
                        <InputError message={form.errors.default_currency} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="default_timezone">
                            Default timezone
                        </Label>
                        <select
                            id="default_timezone"
                            className={selectClass}
                            value={form.data.default_timezone}
                            onChange={(e) =>
                                form.setData('default_timezone', e.target.value)
                            }
                        >
                            {timezones.map((tz) => (
                                <option key={tz} value={tz}>
                                    {tz}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.default_timezone} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="default_locale">Default locale</Label>
                        <Input
                            id="default_locale"
                            maxLength={16}
                            value={form.data.default_locale}
                            onChange={(e) =>
                                form.setData('default_locale', e.target.value)
                            }
                        />
                        <InputError message={form.errors.default_locale} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="new_tenant_status">
                            New tenant status
                        </Label>
                        <select
                            id="new_tenant_status"
                            className={selectClass}
                            value={form.data.new_tenant_status}
                            onChange={(e) =>
                                form.setData(
                                    'new_tenant_status',
                                    e.target.value,
                                )
                            }
                        >
                            <option value="trial">Trial</option>
                            <option value="active">Active</option>
                            <option value="suspended">Suspended</option>
                        </select>
                        <InputError message={form.errors.new_tenant_status} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="default_max_staff">
                            Default max staff (blank = unlimited)
                        </Label>
                        <Input
                            id="default_max_staff"
                            type="number"
                            min={0}
                            value={form.data.default_max_staff}
                            onChange={(e) =>
                                form.setData(
                                    'default_max_staff',
                                    e.target.value,
                                )
                            }
                        />
                        <InputError message={form.errors.default_max_staff} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="default_max_vouchers">
                            Default max vouchers (blank = unlimited)
                        </Label>
                        <Input
                            id="default_max_vouchers"
                            type="number"
                            min={0}
                            value={form.data.default_max_vouchers}
                            onChange={(e) =>
                                form.setData(
                                    'default_max_vouchers',
                                    e.target.value,
                                )
                            }
                        />
                        <InputError
                            message={form.errors.default_max_vouchers}
                        />
                    </div>
                    <div className="space-y-1.5 md:col-span-2">
                        <Label htmlFor="default_template_type">
                            Default print template for new tenants
                        </Label>
                        <select
                            id="default_template_type"
                            className={selectClass}
                            value={form.data.default_template_type}
                            onChange={(e) =>
                                form.setData(
                                    'default_template_type',
                                    e.target.value,
                                )
                            }
                        >
                            <option value="">None (built-in A4 grid)</option>
                            <option value="a4_grid">A4 card grid</option>
                            <option value="thermal_receipt">
                                Thermal receipt (58 mm)
                            </option>
                            <option value="thermal_voucher">
                                Thermal voucher (80 mm)
                            </option>
                        </select>
                        <InputError
                            message={form.errors.default_template_type}
                        />
                    </div>
                    <div className="md:col-span-2">
                        <Button type="submit" disabled={form.processing}>
                            Save global settings
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}
